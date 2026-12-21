<?php

namespace App\Models;

use App\Observers\OrderObserver;
use App\Services\Eta;
use Database\Factories\OrderFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property array<string, mixed>|null $billing_address
 * @property array<string, mixed>|null $shipping_address
 * @property Carbon|null $placed_at
 * @property Carbon|null $paid_at
 * @property Carbon|null $shipped_at
 * @property Carbon|null $delivered_at
 * @property Carbon|null $cancelled_at
 * @property Carbon|null $returned_at
 * @property Carbon|null $pickup_scheduled_at
 * @property string|null $shipment_status
 * @property int $delivery_attempts
 * @property Carbon|null $eta_min_at
 * @property Carbon|null $eta_max_at
 */
#[ObservedBy(OrderObserver::class)]
class Order extends Model
{
    /** @use HasFactory<OrderFactory> */
    use HasFactory;

    public const STATUSES = ['pending', 'processing', 'on_hold', 'shipped', 'completed', 'cancelled', 'refunded'];

    public const PAYMENT_STATUSES = ['pending', 'paid', 'partially_refunded', 'refunded', 'failed'];

    public const FULFILLMENT_STATUSES = ['unfulfilled', 'partially_fulfilled', 'fulfilled'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'subtotal' => 'decimal:2',
            'discount_total' => 'decimal:2',
            'tax_total' => 'decimal:2',
            'shipping_total' => 'decimal:2',
            'grand_total' => 'decimal:2',
            'refunded_total' => 'decimal:2',
            'commission_total' => 'decimal:2',
            'billing_address' => 'array',
            'shipping_address' => 'array',
            'placed_at' => 'datetime',
            'paid_at' => 'datetime',
            'shipped_at' => 'datetime',
            'delivered_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'returned_at' => 'datetime',
            'pickup_scheduled_at' => 'datetime',
            'eta_min_at' => 'date',
            'eta_max_at' => 'date',
        ];
    }

    /**
     * A parcel's own link belongs to its waybill. When either half is changed
     * by hand the link would open somebody else's parcel, so it goes.
     */
    protected static function booted(): void
    {
        static::updating(function (Order $order): void {
            if ($order->isDirty(['tracking_number', 'carrier']) && ! $order->isDirty('shipment_tracking_url')) {
                $order->shipment_tracking_url = null;
            }
        });
    }

    /** The parcel's own tracking page, else the one its courier's link builds. */
    public function trackingUrl(): ?string
    {
        if (blank($this->tracking_number)) {
            return null;
        }

        return $this->shipment_tracking_url
            ?? DeliveryPartner::trackingUrlFrom($this->carrier, $this->tracking_number);
    }

    public static function nextNumber(): string
    {
        $last = static::orderByDesc('id')->value('id') ?? 0;

        return '#'.str_pad((string) (1000 + $last + 1), 4, '0', STR_PAD_LEFT);
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return HasMany<OrderItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    /**
     * Parcels this courier has booked and has not been asked to collect.
     *
     * `shipped_at` cannot say a parcel has left: fulfilling sets it at the
     * packing table, moments before the booking. So an order fulfilled here
     * counts when its waybill is one we booked ourselves, and recently — a
     * waybill typed in by hand was arranged by whoever typed it, and an old
     * one is not still sitting on the table.
     *
     * @param  Builder<Order>  $query
     */
    public function scopeAwaitingPickup(Builder $query, string $carrier): void
    {
        $query->whereRaw('lower(carrier) = ?', [mb_strtolower($carrier)])
            ->whereNotNull('tracking_number')
            // Not yet asked for. A parcel whose pickup was booked and then
            // missed is the courier's problem to re-attempt, not a reason to
            // book — and pay for — a second collection.
            ->whereNull('pickup_scheduled_at')
            // `booked` is manifested and not collected; null is one the sync
            // has had nothing to say about yet.
            ->where(fn (Builder $q) => $q->whereNull('shipment_status')->orWhere('shipment_status', 'booked'))
            ->whereNotIn('status', ['cancelled', 'refunded', 'completed'])
            ->where(fn (Builder $q) => $q
                ->whereNull('shipped_at')
                ->orWhereHas('events', fn (Builder $events) => $events
                    ->where('type', 'shipment')
                    ->where('order_events.created_at', '>=', now()->subDays(14))
                    ->whereColumn('order_events.meta->waybill', 'orders.tracking_number')));
    }

    /**
     * @return HasMany<OrderEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(OrderEvent::class)->latest();
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * @return HasMany<Cancellation, $this>
     */
    public function cancellations(): HasMany
    {
        return $this->hasMany(Cancellation::class);
    }

    /**
     * Units on each line already named in a cancellation nobody has answered
     * yet, keyed by order item id.
     *
     * A unit asked for once is not available to ask for again. Without this a
     * shopper tapping Cancel twice opened two requests for the same goods.
     *
     * @return array<int, int>
     */
    public function pendingCancellationQuantities(): array
    {
        return CancellationItem::query()
            ->whereHas('cancellation', fn ($query) => $query
                ->where('order_id', $this->id)
                ->where('status', 'pending'))
            ->selectRaw('order_item_id, sum(quantity) as total')
            ->groupBy('order_item_id')
            ->pluck('total', 'order_item_id')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    /**
     * Units on each line a shopper could still ask to cancel: what is live on
     * the line less what a pending cancellation already covers.
     *
     * @param  array<int, int>|null  $pending  From `pendingCancellationQuantities()`,
     *                                         when the caller already has it.
     * @return array<int, int>
     */
    public function quantitiesLeftToCancel(?array $pending = null): array
    {
        $pending ??= $this->pendingCancellationQuantities();

        return $this->items
            ->mapWithKeys(fn (OrderItem $item) => [
                $item->id => max(0, (int) $item->quantity_available - ($pending[$item->id] ?? 0)),
            ])
            ->all();
    }

    /**
     * @return HasMany<Refund, $this>
     */
    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }

    /**
     * How long after delivery a shopper may still send something back.
     *
     * One window for the whole marketplace rather than a per-product one: the
     * shopper app quotes it on the product page before there is an order, and
     * two different windows on one basket would be unexplainable.
     */
    public const RETURN_WINDOW_DAYS = 7;

    /**
     * A shopper may call off an order the seller has not handed to a courier.
     * Once any of it has shipped, the way back is a return.
     */
    public function canBeCancelledByCustomer(): bool
    {
        return in_array($this->status, ['pending', 'processing', 'on_hold'], true)
            && $this->fulfillment_status === 'unfulfilled';
    }

    /**
     * Returns open on delivery and close after the window — and only for an
     * order that still has something on it that has not already gone back.
     */
    public function canBeReturnedByCustomer(): bool
    {
        if ($this->status !== 'completed' || ! $this->delivered_at) {
            return false;
        }

        return $this->delivered_at->diffInDays(now()) <= self::RETURN_WINDOW_DAYS;
    }

    public function getRefundableAmountAttribute(): float
    {
        return round((float) $this->grand_total - (float) $this->refunded_total, 2);
    }

    /**
     * When the parcel is due, in the words the app puts on the screen.
     *
     * Display-ready on purpose. The app was stitching this together out of
     * `delivery_days_min`/`max` and falling back to a hardcoded string when
     * those were absent, which meant two clients could promise two different
     * dates for one order.
     */
    public function etaLabel(): ?string
    {
        if (in_array($this->status, ['cancelled', 'refunded'], true)) {
            return null;
        }

        if ($this->delivered_at) {
            return 'Delivered '.$this->delivered_at->format('j M');
        }

        $from = $this->eta_min_at;
        $to = $this->eta_max_at;

        // Orders placed before checkout started recording a window — and any
        // raised by hand in the seller panel — still owe the shopper a date.
        if (! $from && ! $to) {
            $base = $this->shipped_at ?? $this->placed_at ?? $this->created_at;

            if (! $base) {
                return null;
            }

            $from = $base->copy()->addDays($this->shipped_at ? 1 : 3)->startOfDay();
            $to = $base->copy()->addDays($this->shipped_at ? 3 : 7)->startOfDay();
        }

        return Eta::label($from, $to, 'Arriving');
    }

    /**
     * The status in the shopper's words, which is what both the app and the
     * order's own tracking screen put on the screen.
     */
    public function statusLabel(): string
    {
        return match ($this->status) {
            'pending' => 'Payment pending',
            'processing' => 'Being packed',
            'on_hold' => 'On hold',
            'shipped' => 'On the way',
            'completed' => 'Delivered',
            'cancelled' => 'Cancelled',
            'refunded' => 'Refunded',
            default => ucfirst($this->status),
        };
    }

    /**
     * Is this order still waiting for the shopper to pay?
     *
     * True only where a gateway is actually going to be opened: cash on
     * delivery owes nothing up front, and an order already captured owes
     * nothing at all.
     */
    public function awaitsPayment(): bool
    {
        return $this->payment_status === 'pending'
            && ! in_array($this->status, ['cancelled', 'refunded'], true)
            && ! $this->isPayOnDelivery();
    }

    /**
     * Orders record the label the shopper saw, not a foreign key, so this
     * resolves the label back to the admin's own code before judging it.
     */
    public function isPayOnDelivery(): bool
    {
        return PaymentMethod::isPayOnDelivery(PaymentMethod::codeForName($this->payment_method));
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    public function recordEvent(string $type, string $title, ?string $body = null, array $meta = []): OrderEvent
    {
        $actor = auth()->user();

        return $this->events()->create([
            // `user_id` points at staff and sellers. A shopper is a `Customer`
            // — a different table with its own ids — so an event they caused
            // is recorded with no actor rather than with an id that would land
            // on whichever unrelated staff login shares that number.
            'user_id' => $actor instanceof User ? $actor->getKey() : null,
            'type' => $type,
            'title' => $title,
            'body' => $body,
            'meta' => $meta ?: null,
        ]);
    }
}
