<?php

namespace App\Services\Payments;

use App\Models\PaymentGateway;

/**
 * Which gateway takes the money, and the client that talks to it.
 *
 * The one place that turns a row in the panel into something that can charge
 * a shopper. Two questions get two different answers on purpose:
 *
 * - `active()` — which gateway opens *new* payments. At most one row is
 *   switched on; none means online payment is off.
 * - `forDriver()` — which client settles a payment *already opened*. That
 *   ignores the switch: a shopper who paid through Razorpay a minute before
 *   somebody switched to Cashfree must still be confirmed, and Razorpay's
 *   webhook for it must still be believed.
 */
class PaymentGateways
{
    /**
     * The gateways this marketplace can speak, and what each needs to be told.
     *
     * Drives the panel's own form: a field appears because a driver asked for
     * it. Adding a gateway is a client class, an entry here, and nothing else
     * — the row for it appears in the panel on its own.
     *
     * `public` marks the one field the app is allowed to see. A secret is
     * never public.
     *
     * @var array<string, array{label: string, has_modes: bool, docs: string, fields: array<string, array{label: string, secret: bool, public: bool, required: bool, help: string}>}>
     */
    public const DRIVERS = [
        'razorpay' => [
            'label' => 'Razorpay',
            // Test or live is decided by the key itself.
            'has_modes' => false,
            'docs' => 'Razorpay Dashboard → Account & Settings → API Keys',
            'fields' => [
                'key_id' => [
                    'label' => 'Key ID',
                    'secret' => false,
                    'public' => true,
                    'required' => true,
                    'help' => 'Starts with rzp_test_ or rzp_live_. This is the one key the app receives.',
                ],
                'key_secret' => [
                    'label' => 'Key secret',
                    'secret' => true,
                    'public' => false,
                    'required' => true,
                    'help' => 'Shown once by Razorpay when the key is generated. Never leaves this server.',
                ],
                'webhook_secret' => [
                    'label' => 'Webhook secret',
                    'secret' => true,
                    'public' => false,
                    'required' => false,
                    'help' => 'The secret you type when adding the webhook in Razorpay. Without it webhooks are refused, and an order is saved only when the app reports back.',
                ],
            ],
        ],
        'cashfree' => [
            'label' => 'Cashfree',
            // Separate hosts for sandbox and production.
            'has_modes' => true,
            'docs' => 'Cashfree Merchant Dashboard → Developers → API Keys',
            'fields' => [
                'app_id' => [
                    'label' => 'App ID (client ID)',
                    'secret' => false,
                    'public' => false,
                    'required' => true,
                    'help' => 'The x-client-id. Use the sandbox one in Test mode and the production one in Live.',
                ],
                'secret_key' => [
                    'label' => 'Secret key',
                    'secret' => true,
                    'public' => false,
                    'required' => true,
                    'help' => 'The x-client-secret. Also signs Cashfree\'s webhooks, so there is no separate webhook secret.',
                ],
            ],
        ],
    ];

    /**
     * The gateway new payments go through, or null when online payment is off
     * — none switched on, or the one switched on has no keys to use.
     */
    public static function active(): ?PaymentGatewayClient
    {
        $gateway = PaymentGateway::active()->orderBy('position')->first();

        return $gateway ? self::client($gateway) : null;
    }

    /**
     * What the app is told about taking money, before any order exists.
     *
     * Enough to load the right SDK and nothing more: which gateway, which
     * environment, and the publishable key where the gateway has one. With
     * `enabled: false` online orders are settled on placement and the app
     * opens no SDK at all.
     *
     * @return array{enabled: bool, gateway: string|null, name: string|null, mode: string|null, config: object|null}
     */
    public static function forApp(): array
    {
        $gateway = PaymentGateway::active()->orderBy('position')->first();
        $client = $gateway ? self::client($gateway) : null;

        if ($gateway === null || $client === null) {
            return ['enabled' => false, 'gateway' => null, 'name' => null, 'mode' => null, 'config' => null];
        }

        return [
            'enabled' => true,
            'gateway' => $client->driver(),
            'name' => $gateway->name,
            'mode' => $client->mode(),
            'config' => (object) $client->publicConfig(),
        ];
    }

    /**
     * A client for a gateway by name, switched on or not — for settling a
     * payment that was opened through it.
     */
    public static function forDriver(?string $driver): ?PaymentGatewayClient
    {
        if ($driver === null || ! isset(self::DRIVERS[$driver])) {
            return null;
        }

        $gateway = PaymentGateway::where('driver', $driver)->first();

        return $gateway
            ? self::client($gateway)
            // No row at all: only Razorpay has an environment to fall back to.
            : ($driver === 'razorpay' ? self::razorpay([]) : null);
    }

    /**
     * A client for this row, or null where its keys are incomplete.
     */
    public static function client(PaymentGateway $gateway): ?PaymentGatewayClient
    {
        $credentials = $gateway->credentials ?? [];

        return match ($gateway->driver) {
            'razorpay' => self::razorpay($credentials),
            'cashfree' => self::cashfree($credentials, $gateway->mode),
            default => null,
        };
    }

    /**
     * Whether every required field for this driver holds something — in the
     * row, or (for Razorpay) in the environment.
     */
    public static function isComplete(PaymentGateway $gateway): bool
    {
        return self::client($gateway) !== null;
    }

    /**
     * Make sure every driver the code knows has a row to configure, so a
     * gateway added to `DRIVERS` shows up in the panel without a migration.
     */
    public static function ensureRows(): void
    {
        $existing = PaymentGateway::pluck('driver')->all();
        $position = count($existing);

        foreach (self::DRIVERS as $driver => $definition) {
            if (! in_array($driver, $existing, true)) {
                PaymentGateway::create([
                    'driver' => $driver,
                    'name' => $definition['label'],
                    'mode' => 'test',
                    'is_active' => false,
                    'position' => $position++,
                ]);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    private static function razorpay(array $credentials): ?RazorpayClient
    {
        /*
        | The environment is the fallback, not the other way round: keys typed
        | into the panel are the more recent decision. A marketplace that set
        | RAZORPAY_* before the panel could hold keys keeps working untouched.
        */
        $key = self::value($credentials, 'key_id') ?? self::config('razorpay', 'key');
        $secret = self::value($credentials, 'key_secret') ?? self::config('razorpay', 'secret');

        if ($key === null || $secret === null) {
            return null;
        }

        return new RazorpayClient(
            keyId: $key,
            keySecret: $secret,
            webhookSecret: self::value($credentials, 'webhook_secret') ?? self::config('razorpay', 'webhook_secret'),
            currency: self::config('razorpay', 'currency') ?? 'INR',
            connectTimeout: (int) (self::config('razorpay', 'connect_timeout') ?? 5),
            timeout: (int) (self::config('razorpay', 'timeout') ?? 20),
        );
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    private static function cashfree(array $credentials, string $mode): ?CashfreeClient
    {
        $appId = self::value($credentials, 'app_id');
        $secret = self::value($credentials, 'secret_key');

        if ($appId === null || $secret === null) {
            return null;
        }

        return new CashfreeClient(appId: $appId, secretKey: $secret, mode: $mode);
    }

    /**
     * @param  array<string, mixed>  $credentials
     */
    private static function value(array $credentials, string $key): ?string
    {
        $value = $credentials[$key] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function config(string $driver, string $key): ?string
    {
        $value = config("services.{$driver}.{$key}");

        return is_scalar($value) && trim((string) $value) !== '' ? (string) $value : null;
    }
}
