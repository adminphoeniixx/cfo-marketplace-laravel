<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PaymentGateway;
use App\Services\Payments\PaymentGateways;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Payment gateways are managed from the payment methods screen, so there is no
 * index here — PaymentMethodController renders the list. Nor is there a store
 * or destroy: a gateway exists because the code can speak it.
 */
class PaymentGatewayController extends Controller
{
    public function update(Request $request, PaymentGateway $gateway): RedirectResponse
    {
        $definition = PaymentGateways::DRIVERS[$gateway->driver] ?? null;

        abort_if($definition === null, 404);

        $data = $request->validate([
            'mode' => [$definition['has_modes'] ? 'required' : 'nullable', Rule::in(['test', 'live'])],
            'credentials' => ['nullable', 'array'],
            'credentials.*' => ['nullable', 'string', 'max:500'],
        ]);

        // Only the fields this gateway asks for: anything else posted is
        // dropped rather than stored encrypted and forgotten.
        $submitted = array_intersect_key((array) ($data['credentials'] ?? []), $definition['fields']);
        $credentials = $this->merge($submitted, $gateway);
        $mode = $definition['has_modes'] ? $data['mode'] : $gateway->mode;

        $unchanged = $credentials === ($gateway->credentials ?? []) && $mode === $gateway->mode;

        $gateway->update([
            'credentials' => $credentials ?: null,
            'mode' => $mode,
            // Changed keys are unproven keys until somebody presses Test.
            'connected_at' => $unchanged ? $gateway->connected_at : null,
            'connection_error' => $unchanged ? $gateway->connection_error : null,
        ]);

        return back()->with('success', "{$gateway->name} keys saved.".($gateway->is_active ? '' : ' Press Test, then switch it on.'));
    }

    /**
     * Switch this gateway on — and every other one off — or switch it off.
     *
     * At most one is on because the app opens one checkout SDK. Switching on
     * refuses a gateway with missing keys: "on" with nothing behind it would
     * quietly leave online payment off while the screen said otherwise.
     */
    public function toggle(PaymentGateway $gateway): RedirectResponse
    {
        if ($gateway->is_active) {
            $gateway->update(['is_active' => false]);

            return back()->with(
                'success',
                "{$gateway->name} is off. No gateway is taking online payments now — online orders are marked paid without collecting money until one is switched on.",
            );
        }

        if (! PaymentGateways::isComplete($gateway)) {
            return back()->with('error', "{$gateway->name} is missing keys. Fill them in before switching it on.");
        }

        DB::transaction(function () use ($gateway) {
            PaymentGateway::where('id', '!=', $gateway->id)->update(['is_active' => false]);
            $gateway->update(['is_active' => true]);
        });

        return back()->with('success', "{$gateway->name} is now taking online payments ({$gateway->mode} mode).");
    }

    /**
     * Ask the gateway whether these keys are real. Charges nobody, so it is
     * safe to press as often as you like.
     */
    public function test(PaymentGateway $gateway): RedirectResponse
    {
        $client = PaymentGateways::client($gateway);

        if ($client === null) {
            $gateway->forceFill([
                'connected_at' => null,
                'connection_error' => 'Keys are incomplete.',
            ])->save();

            return back()->with('error', "{$gateway->name} has no keys to test yet.");
        }

        $ok = $client->ping();

        $gateway->forceFill([
            'connected_at' => $ok ? now() : null,
            'connection_error' => $ok ? null : "{$gateway->name} refused these keys, or could not be reached.",
        ])->save();

        return back()->with(
            $ok ? 'success' : 'error',
            $ok
                ? "{$gateway->name} accepted these keys ({$client->mode()} mode)."
                : "{$gateway->name} refused these keys. Nothing was charged.",
        );
    }

    /**
     * Merge what was typed over what is stored.
     *
     * A secret is written once and shown back as a row of dots, so the form
     * posts a blank for it whenever nobody retyped it. Taking that blank
     * literally would wipe a working key every time somebody changed the mode.
     *
     * @param  array<string, mixed>  $submitted
     * @return array<string, string>
     */
    private function merge(array $submitted, PaymentGateway $gateway): array
    {
        $typed = array_map(
            fn ($value) => trim((string) $value),
            array_filter($submitted, fn ($value) => is_string($value) && trim($value) !== ''),
        );

        return [...($gateway->credentials ?? []), ...$typed];
    }
}
