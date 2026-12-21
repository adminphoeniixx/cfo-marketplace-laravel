<?php

namespace App\Actions\Shipping;

use App\Models\DeliveryPartner;
use App\Models\Setting;
use App\Services\Couriers\Couriers;
use Illuminate\Support\Collection;

/**
 * Who carries a parcel when nobody picked a courier: the default, then the
 * backup, as set on the admin's delivery partners card.
 *
 * Stored as ids, so renaming a partner does not quietly switch this off. One
 * that has been hidden, deleted or lost its credentials is left out.
 */
class AutoCouriers
{
    public const DEFAULT = 'default_courier';

    public const BACKUP = 'backup_courier';

    /** @return Collection<int, DeliveryPartner> */
    public static function get(): Collection
    {
        $ids = array_values(array_unique(array_filter([
            (int) Setting::read(self::DEFAULT, 0),
            (int) Setting::read(self::BACKUP, 0),
        ])));

        return DeliveryPartner::query()
            ->whereIn('id', $ids)
            ->get()
            ->filter(fn (DeliveryPartner $partner) => Couriers::for($partner) !== null)
            ->sortBy(fn (DeliveryPartner $partner) => array_search($partner->id, $ids, true))
            ->values();
    }

    /** @return list<string> */
    public static function names(): array
    {
        return array_values(self::get()->map(fn (DeliveryPartner $partner) => $partner->name)->all());
    }
}
