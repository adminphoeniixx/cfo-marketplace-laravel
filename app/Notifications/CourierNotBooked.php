<?php

namespace App\Notifications;

use App\Models\Order;

/** An automatic fulfilment that ended without a parcel. */
class CourierNotBooked extends AdminNotification
{
    public function __construct(private readonly Order $order) {}

    public static function section(): string
    {
        return 'orders';
    }

    public function title(): string
    {
        return "No courier booked for order {$this->order->number}";
    }

    public function body(): string
    {
        return 'It could not be fulfilled automatically. The reason is on the order timeline.';
    }

    public function url(): string
    {
        return "/admin/orders/{$this->order->id}";
    }

    public function tone(): string
    {
        return 'warning';
    }
}
