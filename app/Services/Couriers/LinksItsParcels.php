<?php

namespace App\Services\Couriers;

/**
 * An aggregator: the parcel travels with some other courier, so the tracking
 * page depends on the parcel rather than on the partner it was booked with.
 */
interface LinksItsParcels
{
    /**
     * The page that tracks this parcel, or null when its courier is not known.
     *
     * Asked right after booking, on the client that booked it. Never throws:
     * a missing link must not undo a booking.
     */
    public function trackingUrl(string $waybill): ?string;
}
