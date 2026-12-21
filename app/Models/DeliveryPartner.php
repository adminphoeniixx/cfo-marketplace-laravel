<?php

namespace App\Models;

use Database\Factories\DeliveryPartnerFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * @property array<string, mixed>|null $credentials
 * @property Carbon|null $connected_at
 */
class DeliveryPartner extends Model
{
    /** @use HasFactory<DeliveryPartnerFactory> */
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            // Ciphertext in Postgres: a database dump gives up nothing, and
            // rotating a key is a form field rather than a release.
            'credentials' => 'encrypted:array',
            'connected_at' => 'datetime', 'is_active' => 'boolean'];
    }

    /**
     * Orders record the courier's name at fulfilment time, not a foreign key.
     *
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'carrier', 'name');
    }

    /**
     * @param  Builder<$this>  $query
     * @return Builder<$this>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * The tracking link for an order, looked up by the courier name the order
     * recorded at fulfilment time.
     *
     * Orders carry the name rather than a foreign key, so this has to match on
     * it.
     */
    public static function trackingUrlFrom(?string $carrier, ?string $trackingNumber): ?string
    {
        if (empty($carrier) || empty($trackingNumber)) {
            return null;
        }

        return self::byName()->get(mb_strtolower($carrier))?->trackingUrlFor($trackingNumber);
    }

    /**
     * Every partner keyed by the name orders record, lower-cased, and by its
     * code: older orders and some imports hold "delhivery", not "Delhivery".
     *
     * Memoised per request, not per process: an order list resolves one of
     * these per row, but the workers are long-lived under Octane and a partner
     * added in the admin panel has to show up on the very next request.
     *
     * @return Collection<string, self>
     */
    private static function byName(): Collection
    {
        return once(function () {
            // A plain collection: an Eloquent one merges by model id and
            // throws these keys away.
            $partners = self::query()->get(['id', 'name', 'code', 'tracking_url'])->toBase();

            return $partners->keyBy(fn (self $partner) => mb_strtolower($partner->code))
                ->merge($partners->keyBy(fn (self $partner) => mb_strtolower($partner->name)));
        });
    }

    /**
     * Public tracking link for a consignment, or null when this partner has no
     * tracking URL configured.
     */
    public function trackingUrlFor(?string $trackingNumber): ?string
    {
        if (empty($this->tracking_url) || empty($trackingNumber)) {
            return null;
        }

        return str_replace('{tracking}', rawurlencode($trackingNumber), $this->tracking_url);
    }
}
