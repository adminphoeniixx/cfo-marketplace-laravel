<?php

namespace App\Actions\Shipping;

use App\Models\Order;
use App\Models\Setting;
use App\Notifications\CourierNotBooked;
use App\Services\Notifier;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Fulfilling a confirmed order without anybody pressing the button.
 *
 * The courier is booked first and the order marked fulfilled only once there
 * is a waybill: an order that reads "shipped" with no parcel behind it is the
 * one nobody goes looking for.
 *
 * Each order gets one automatic try. A refusal needs a person, and a courier
 * that did not answer may have booked the parcel already.
 */
class AutoFulfil
{
    /** When it was switched on; blank is off. Older orders are never touched. */
    public const SINCE = 'auto_fulfil_since';

    /** The shopper can still cancel for this long; a booking closes that. */
    public const WAIT_MINUTES = 30;

    /** Store reviewers and our own testers: nothing they buy is a parcel. */
    private const DEMO_EMAILS = ['demo.shopper@callfororders.in', 'demo.team@callfororders.in'];

    public function __construct(private readonly BookShipment $bookings) {}

    public static function isOn(): bool
    {
        return filled(Setting::read(self::SINCE));
    }

    public static function turn(bool $on): void
    {
        // Saving the card again must not move the date and strand the orders
        // placed in between.
        if ($on !== self::isOn()) {
            Setting::put(self::SINCE, $on ? now()->toDateTimeString() : '', 'shipping');
        }
    }

    /** @return Builder<Order>|null Null while it is off. */
    public function due(): ?Builder
    {
        $since = Setting::read(self::SINCE);

        if (blank($since)) {
            return null;
        }

        $settled = now()->subMinutes(self::WAIT_MINUTES);

        return Order::query()
            ->where('status', 'processing')
            ->where('fulfillment_status', 'unfulfilled')
            ->whereNull('tracking_number')
            ->whereNull('carrier')
            ->where('placed_at', '>=', Carbon::parse($since))
            ->where('placed_at', '<=', $settled)
            ->where(fn (Builder $q) => $q->whereNull('paid_at')->orWhere('paid_at', '<=', $settled))
            // Placed in the app. One raised by hand is sent by whoever raised it.
            ->whereHas('events', fn (Builder $q) => $q->where('meta->source', 'customer-api')->where('type', 'status'))
            // Already tried.
            ->whereDoesntHave('events', fn (Builder $q) => $q->where('type', 'shipment'))
            ->whereDoesntHave('cancellations', fn (Builder $q) => $q->where('status', 'pending'))
            ->where(fn (Builder $q) => $q->whereNull('email')->orWhereNotIn('email', self::DEMO_EMAILS))
            ->orderBy('id');
    }

    /** @return bool Whether a parcel was booked. */
    public function handle(Order $order): bool
    {
        if (! $this->moneyIsSafe($order)) {
            return false;
        }

        $result = $this->bookings->beforePacking(
            $order,
            fn (Order $fresh): bool => $this->due()?->whereKey($fresh->id)->exists() ?? false,
        );

        if ($result === null) {
            return false;
        }

        $order = $order->fresh(['items']) ?? $order;

        if (blank($order->tracking_number)) {
            // Also what stops the next run trying again.
            $order->recordEvent('shipment', 'Not fulfilled automatically', 'No courier booked the parcel. Fulfil this order by hand.', ['source' => 'auto-fulfil']);
            Notifier::send(new CourierNotBooked($order));

            return false;
        }

        $this->markFulfilled($order);

        return true;
    }

    /**
     * "Paid" alone is not enough: with no gateway switched on, checkout marks
     * an online order paid without collecting anything.
     */
    private function moneyIsSafe(Order $order): bool
    {
        if ($order->isPayOnDelivery()) {
            return true;
        }

        return $order->payment_status === 'paid'
            && (filled($order->transaction_id) || (float) $order->wallet_amount >= (float) $order->grand_total);
    }

    private function markFulfilled(Order $order): void
    {
        DB::transaction(function () use ($order): void {
            foreach ($order->items as $item) {
                $item->update([
                    'quantity_fulfilled' => $item->quantity - $item->quantity_cancelled,
                    'fulfillment_status' => 'fulfilled',
                ]);
            }

            $order->update([
                'fulfillment_status' => 'fulfilled',
                'shipped_at' => $order->shipped_at ?? now(),
                'status' => $order->status === 'processing' ? 'shipped' : $order->status,
            ]);

            $order->recordEvent('fulfillment', 'Fulfilled automatically', "Tracking: {$order->tracking_number}", [
                'carrier' => $order->carrier, 'source' => 'auto-fulfil',
            ]);
        });
    }
}
