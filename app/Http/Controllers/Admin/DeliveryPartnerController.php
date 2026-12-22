<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Shipping\AutoCouriers;
use App\Actions\Shipping\AutoFulfil;
use App\Actions\Shipping\SchedulePickup;
use App\Http\Controllers\Controller;
use App\Models\DeliveryPartner;
use App\Models\Order;
use App\Models\Setting;
use App\Services\Couriers\Couriers;
use App\Services\Couriers\ExplainsPing;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Delivery partners are managed from the store settings screen, so there is no
 * index here — SettingController renders the list.
 */
class DeliveryPartnerController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $data = $this->validated($request);

        $partner = DeliveryPartner::create([
            ...$data,
            'code' => Str::slug($data['name']),
            'credentials' => $this->credentials($data, null) ?: null,
        ]);

        return back()->with('success', "Delivery partner \"{$partner->name}\" added.");
    }

    public function update(Request $request, DeliveryPartner $partner): RedirectResponse
    {
        $data = $this->validated($request, $partner);
        $previousName = $partner->name;

        $credentials = $this->credentials($data, $partner);

        $partner->update([
            ...$data,
            'code' => Str::slug($data['name']),
            'credentials' => $credentials ?: null,
            // Changed keys are unproven keys until somebody presses Test.
            'connected_at' => $credentials === ($partner->credentials ?? []) ? $partner->connected_at : null,
            'connection_error' => null,
        ]);

        // Fulfilled orders store the courier's name, so a rename must follow.
        if ($previousName !== $partner->name) {
            Order::where('carrier', $previousName)->update(['carrier' => $partner->name]);
        }

        return back()->with('success', 'Delivery partner updated.');
    }

    /**
     * Who carries a parcel when the seller only says "packed".
     *
     * Only a courier that can book itself will do: naming one that cannot
     * would turn every fulfilment into a parcel nobody booked.
     */
    public function automatic(Request $request): RedirectResponse
    {
        $bookable = function (string $attribute, mixed $value, Closure $fail): void {
            if (Couriers::for(DeliveryPartner::find((int) $value)) === null) {
                $fail('Pick a courier that is active and connected.');
            }
        };

        $data = $request->validate([
            'default' => ['nullable', 'required_with:backup', 'integer', $bookable],
            'backup' => ['nullable', 'integer', 'different:default', $bookable],
            'fulfil' => ['boolean'],
        ]);

        Setting::put(AutoCouriers::DEFAULT, (string) ($data['default'] ?? ''), 'shipping');
        Setting::put(AutoCouriers::BACKUP, (string) ($data['backup'] ?? ''), 'shipping');

        // Left alone when not sent, and off whenever there is nobody to book.
        AutoFulfil::turn(! empty($data['default']) && $request->boolean('fulfil', AutoFulfil::isOn()));

        return back()->with('success', empty($data['default'])
            ? 'Automatic booking is off. A courier is picked on each order.'
            : (AutoFulfil::isOn()
                ? 'New orders will be fulfilled and booked automatically.'
                : 'Packed orders will be booked automatically.'));
    }

    /**
     * Ask the courier whether these credentials are real.
     *
     * A courier that accepts a booking and delivers nothing is a failure this
     * marketplace has already met once. Pressing this before a parcel depends
     * on it is the whole point — and it ships nothing, so it is safe to press
     * as often as you like.
     */
    public function test(DeliveryPartner $partner): RedirectResponse
    {
        $client = Couriers::for($partner);

        if ($client === null) {
            $partner->forceFill([
                'connected_at' => null,
                'connection_error' => 'No courier selected, or its credentials are incomplete.',
            ])->save();

            return back()->with('error', "\"{$partner->name}\" has nothing to connect with yet.");
        }

        $ok = $client->ping();

        // The courier's own reason where the client kept one: "refused" alone
        // sends somebody to copy the same wrong token again.
        $why = $ok ? null : (($client instanceof ExplainsPing ? $client->pingFailure() : null)
            ?? 'The courier refused these credentials.');

        $partner->forceFill([
            'connected_at' => $ok ? now() : null,
            'connection_error' => $why === null ? null : mb_substr($why, 0, 255),
        ])->save();

        return back()->with(
            $ok ? 'success' : 'error',
            $ok
                ? "\"{$partner->name}\" answered. Bookings will go through it."
                : "\"{$partner->name}\" did not connect: {$why} Nothing was shipped."
        );
    }

    /**
     * Ask this courier to come and collect what is waiting for it.
     *
     * `shipments:pickup` does this every morning; this is the button for the
     * afternoon somebody packs twenty more parcels and does not want them
     * sitting until tomorrow. Same action, same one-request-per-courier shape,
     * so pressing it twice books one collection and reports the second refusal
     * from the courier rather than inventing one.
     */
    public function pickup(Request $request, DeliveryPartner $partner, SchedulePickup $schedule): RedirectResponse
    {
        $orders = Order::query()->awaitingPickup($partner->name)->get();

        if ($orders->isEmpty()) {
            return back()->with('error', "Nothing is waiting for \"{$partner->name}\".");
        }

        $result = $schedule->handle($partner->name, $orders, $request->input('date'));

        return back()->with(
            $result['scheduled'] ? 'success' : 'error',
            $result['scheduled']
                ? "\"{$partner->name}\" is collecting {$result['orders']} parcel(s)."
                    .($result['reference'] ? " Reference {$result['reference']}." : '')
                : "\"{$partner->name}\" would not book a collection: ".($result['message'] ?: 'no reason given.')
        );
    }

    public function toggle(DeliveryPartner $partner): RedirectResponse
    {
        $partner->update(['is_active' => ! $partner->is_active]);

        return back()->with('success', $partner->is_active
            ? "\"{$partner->name}\" is now available."
            : "\"{$partner->name}\" is hidden from new fulfilments.");
    }

    public function destroy(DeliveryPartner $partner): RedirectResponse
    {
        if (Order::where('carrier', $partner->name)->exists()) {
            return back()->with('error', 'Orders were shipped with this partner — deactivate it instead.');
        }

        $partner->delete();

        return back()->with('success', 'Delivery partner deleted.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?DeliveryPartner $partner = null): array
    {
        return $request->validate([
            'name' => [
                'required', 'string', 'max:80',
                Rule::unique('delivery_partners', 'name')->ignore($partner?->id),
            ],
            // A real tracking URL carries the {tracking} placeholder, which is
            // not a legal URL character — so validate the filled-in form.
            'tracking_url' => ['nullable', 'string', 'max:255', function (string $attribute, mixed $value, Closure $fail) {
                if (! filter_var(str_replace('{tracking}', 'TRACK123', (string) $value), FILTER_VALIDATE_URL)) {
                    $fail('The tracking URL must be a valid link, optionally containing {tracking}.');
                }
            }],
            'support_phone' => ['nullable', 'string', 'max:25'],
            'notes' => ['nullable', 'string', 'max:255'],
            'is_active' => ['boolean'],
            'position' => ['integer', 'min:0', 'max:999'],
            // Null keeps a partner what every partner used to be: a label, a
            // link and a phone number.
            'driver' => ['nullable', Rule::in(array_keys(Couriers::DRIVERS))],
            'credentials' => ['nullable', 'array'],
            'credentials.*' => ['nullable', 'string', 'max:500'],
        ]);
    }

    /**
     * Merge what was typed over what is stored.
     *
     * A secret is written once and shown back as a row of dots, so the form
     * posts a blank for it whenever nobody retyped it. Taking that blank
     * literally would wipe a working token every time somebody corrected a
     * pickup name. Every other field opens filled in, so a blank there is
     * somebody clearing it — which is also how "Production" is chosen.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    private function credentials(array $data, ?DeliveryPartner $partner): array
    {
        // `$partner` is null when adding, which is the only reason for the
        // check — the column itself is nullable and handled below.
        $existing = $partner instanceof DeliveryPartner ? ($partner->credentials ?? []) : [];
        $fields = Couriers::DRIVERS[$data['driver'] ?? '']['fields'] ?? [];
        $merged = $existing;

        foreach ((array) ($data['credentials'] ?? []) as $key => $value) {
            $value = is_string($value) ? trim($value) : '';

            if ($value !== '') {
                $merged[$key] = $value;
            } elseif (isset($fields[$key]) && ! $fields[$key]['secret']) {
                unset($merged[$key]);
            }
        }

        return $merged;
    }
}
