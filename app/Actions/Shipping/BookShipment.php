<?php

namespace App\Actions\Shipping;

use App\Models\DeliveryPartner;
use App\Models\Order;
use App\Services\Couriers\CourierClient;
use App\Services\Couriers\Couriers;
use App\Services\Couriers\CourierUnreachable;
use App\Services\Couriers\LinksItsParcels;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Getting a waybill without anybody typing one.
 *
 * Called after a seller marks items fulfilled. Which courier — and whether it
 * can be spoken to at all — comes from the partner row the order's carrier
 * name resolves to; a partner that is only a name and a tracking link books
 * nothing, and that is not a failure.
 *
 * Everything about it is deliberately quiet: a courier refusing a booking must
 * not undo a fulfilment the seller has already done, so a failure is recorded
 * on the order and the seller can still type a waybill in by hand.
 */
class BookShipment
{
    /**
     * Book with the carrier if this order wants it, and say what happened.
     *
     * @return string|null The waybill, where one was booked.
     */
    public function handle(Order $order): ?string
    {
        if (! $this->shouldBook($order)) {
            return null;
        }

        $courier = Couriers::forCarrier($order->carrier);

        if ($courier === null) {
            // A courier with no client, or none configured: the seller types a
            // waybill in by hand, exactly as before any of this existed.
            return null;
        }

        try {
            return $this->attempt($courier, $order);
        } catch (RuntimeException) {
            // Recorded rather than raised: the parcel still exists, the seller
            // can still hand it over, and an exception here would roll back a
            // fulfilment that has nothing wrong with it.
            return null;
        }
    }

    /**
     * One booking with one courier, written on the timeline either way.
     *
     * @throws RuntimeException When the courier refuses or cannot be reached.
     */
    protected function attempt(CourierClient $courier, Order $order): string
    {
        try {
            $waybill = $courier->createShipment($order->loadMissing('items'));
        } catch (RuntimeException $e) {
            $order->recordEvent(
                'shipment',
                'Could not book with '.$order->carrier,
                $e->getMessage(),
                ['carrier' => $order->carrier, 'source' => 'courier-api'],
            );

            Log::warning('Courier booking failed.', [
                'order' => $order->number,
                'carrier' => $order->carrier,
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }

        // The waybill first: once booked it must not be lost to a slow lookup.
        $order->forceFill(['tracking_number' => $waybill])->save();

        if ($courier instanceof LinksItsParcels && ($link = $courier->trackingUrl($waybill)) !== null) {
            $order->forceFill(['shipment_tracking_url' => $link])->save();
        }

        $order->recordEvent(
            'shipment',
            'Booked with '.$order->carrier,
            "Waybill {$waybill}",
            ['carrier' => $order->carrier, 'waybill' => $waybill, 'source' => 'courier-api'],
        );

        return $waybill;
    }

    /**
     * Book after a fulfilment, and put what happened into words for whoever
     * pressed the button — a parcel that was not booked must never look like
     * one that was.
     *
     * With no carrier named, the marketplace's default courier takes it, then
     * its backup.
     *
     * @param  bool  $book  False when the seller is sending it themselves.
     * @return array{level: 'success'|'warning'|'error', message: string}
     */
    public function afterFulfilment(Order $order, bool $book = true): array
    {
        $done = ['level' => 'success', 'message' => 'Fulfilment updated.'];

        // One booking at a time per order: a double tap, or two sellers on a
        // shared basket finishing together, must not make two parcels.
        $lock = Cache::lock("book-shipment:{$order->id}", 180);

        if (! $lock->get()) {
            return ['level' => 'warning', 'message' => 'Fulfilment updated. This parcel is already being booked; refresh in a minute.'];
        }

        try {
            $order = $order->fresh(['items']) ?? $order;

            // Nothing packed is nothing to collect, and a parcel somebody is
            // sending themselves is not ours to book, courier named or not.
            if (! $book || $order->fulfillment_status === 'unfulfilled') {
                return $done;
            }

            if (filled($order->carrier)) {
                return $this->shouldBook($order) ? $this->bookNamed($order) : $done;
            }

            return $this->isOpen($order) ? $this->bookAutomatically($order) : $done;
        } finally {
            $lock->release();
        }
    }

    /**
     * @return array{level: 'success'|'warning'|'error', message: string}
     */
    protected function bookNamed(Order $order): array
    {
        if (Couriers::forCarrier($order->carrier) === null) {
            return ['level' => 'warning', 'message' => "Fulfilment updated, but {$order->carrier} is not connected, so no parcel was booked. Book it with them and add the tracking number."];
        }

        $waybill = $this->handle($order);

        return $waybill === null
            ? ['level' => 'error', 'message' => "Fulfilment updated, but {$order->carrier} did not book the parcel. The reason is on the order timeline."]
            : $this->booked($order, $waybill);
    }

    /**
     * Offer the parcel to the default courier, then to the backup.
     *
     * Moves on only from a clear no. A courier that did not answer may have
     * booked it, so the order keeps that courier's name and a retry goes back
     * to the same one.
     *
     * @return array{level: 'success'|'warning'|'error', message: string}
     */
    protected function bookAutomatically(Order $order): array
    {
        $partners = AutoCouriers::get();

        if ($partners->isEmpty()) {
            return ['level' => 'success', 'message' => 'Fulfilment updated.'];
        }

        // One order is one parcel, so it waits for every line — including the
        // other seller's on a shared basket.
        if ($order->fulfillment_status !== 'fulfilled') {
            return ['level' => 'success', 'message' => 'Fulfilment updated. The courier is booked once every item in the order is packed.'];
        }

        if ($order->status === 'pending') {
            return ['level' => 'warning', 'message' => 'Fulfilment updated, but no courier was booked: this order is still pending. Confirm it first.'];
        }

        return $this->offer($order, $partners);
    }

    /**
     * Book a parcel nobody has packed yet, for automatic fulfilment.
     *
     * @param  Closure(Order): bool  $stillDue  Asked again under the lock: the
     *                                          order may have been packed or cancelled since it was listed.
     * @return array{level: 'success'|'warning'|'error', message: string}|null Null when nothing was tried.
     */
    public function beforePacking(Order $order, Closure $stillDue): ?array
    {
        $lock = Cache::lock("book-shipment:{$order->id}", 180);

        if (! $lock->get()) {
            return null;
        }

        try {
            $order = $order->fresh(['items']) ?? $order;
            $partners = AutoCouriers::get();

            return $partners->isEmpty() || ! $this->isOpen($order) || ! $stillDue($order)
                ? null
                : $this->offer($order, $partners);
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  Collection<int, DeliveryPartner>  $partners
     * @return array{level: 'success'|'warning'|'error', message: string}
     */
    protected function offer(Order $order, Collection $partners): array
    {
        $pincode = trim((string) (((array) $order->shipping_address)['postcode'] ?? ''));
        $terms = $order->isPayOnDelivery() && $order->payment_status !== 'paid' ? 'cod' : 'prepaid';

        foreach ($partners as $partner) {
            $courier = Couriers::for($partner);

            if ($courier === null) {
                continue;
            }

            // Null is "could not ask", which is no reason to skip: the booking
            // itself will say.
            $answer = $courier->serviceability($pincode);

            if ($answer !== null && ! $answer[$terms]) {
                $order->recordEvent(
                    'shipment',
                    $partner->name.' does not deliver here',
                    "Pincode {$pincode}, ".($terms === 'cod' ? 'cash on delivery' : 'prepaid').'.',
                    ['carrier' => $partner->name, 'source' => 'courier-api'],
                );

                continue;
            }

            $order->carrier = $partner->name;

            try {
                $waybill = $this->attempt($courier, $order);
            } catch (CourierUnreachable) {
                $order->save();

                return ['level' => 'error', 'message' => "Fulfilment updated, but {$partner->name} did not answer. It may have booked the parcel, so no other courier was tried. Save again in a few minutes."];
            } catch (RuntimeException) {
                $order->carrier = null;

                continue;
            }

            return $this->booked($order, $waybill);
        }

        return ['level' => 'error', 'message' => 'Fulfilment updated, but no courier booked the parcel ('.$partners->pluck('name')->implode(', ').'). The reasons are on the order timeline.'];
    }

    /**
     * @return array{level: 'success', message: string}
     */
    protected function booked(Order $order, string $waybill): array
    {
        return ['level' => 'success', 'message' => "Fulfilment updated and booked with {$order->carrier}. Tracking number: {$waybill}"];
    }

    /**
     * Only where there is something to book and nothing booked already.
     *
     * A waybill the seller typed in is left alone: they know something we do
     * not — a parcel handed over at a counter, say — and booking a second one
     * would put two labels on one box.
     */
    protected function shouldBook(Order $order): bool
    {
        return filled($order->carrier) && $this->isOpen($order);
    }

    protected function isOpen(Order $order): bool
    {
        return blank($order->tracking_number)
            && ! in_array($order->status, ['cancelled', 'refunded'], true);
    }
}
