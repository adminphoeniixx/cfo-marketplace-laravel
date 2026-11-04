<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A payment gateway the marketplace can take money through.
 *
 * One row per gateway the code knows how to speak (`driver`), holding that
 * gateway's own keys. At most one is `is_active` at a time — the app opens a
 * single checkout SDK, so which gateway takes the money must have one answer.
 *
 * @property string $driver
 * @property string $mode
 * @property array<string, mixed>|null $credentials
 * @property bool $is_active
 * @property Carbon|null $connected_at
 */
class PaymentGateway extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return [
            // Ciphertext in Postgres: a database dump gives up nothing, and
            // rotating a key is a form field rather than a release.
            'credentials' => 'encrypted:array',
            'is_active' => 'boolean',
            'connected_at' => 'datetime',
        ];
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
     * The names of the credential fields that hold something — never their
     * values. This is all a screen is ever told about a secret.
     *
     * @return list<string>
     */
    public function credentialsSet(): array
    {
        return array_keys(array_filter(
            $this->credentials ?? [],
            fn ($value) => is_string($value) && trim($value) !== '',
        ));
    }
}
