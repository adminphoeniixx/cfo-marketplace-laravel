<?php

namespace App\Services\Payments;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Setting;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Razorpay, spoken over HTTP rather than through their SDK.
 *
 * Amounts cross the wire in paise. That conversion lives here, once: a rupee
 * figure escaping into the request body is a hundredfold error nobody notices
 * until a shopper is charged ₹9,345 for a ₹93.45 basket.
 *
 * Razorpay has one host for test and live; which one a request lands in is
 * decided by the key itself (`rzp_test_…` / `rzp_live_…`).
 */
class RazorpayClient implements PaymentGatewayClient
{
    private const BASE = 'https://api.razorpay.com/v1';

    public function __construct(
        private readonly string $keyId,
        private readonly string $keySecret,
        private readonly ?string $webhookSecret = null,
        private readonly string $currency = 'INR',
        private readonly int $connectTimeout = 5,
        private readonly int $timeout = 20,
    ) {}

    public function driver(): string
    {
        return 'razorpay';
    }

    public function mode(): string
    {
        return str_starts_with($this->keyId, 'rzp_live_') ? 'live' : 'test';
    }

    public function keyId(): string
    {
        return $this->keyId;
    }

    /**
     * Lists one order. 200 means the key pair is real; 401 means it is not.
     * Nothing is created.
     */
    public function ping(): bool
    {
        try {
            return $this->request()->get(self::BASE.'/orders', ['count' => 1])->successful();
        } catch (ConnectionException) {
            return false;
        }
    }

    public function publicConfig(): array
    {
        // The publishable key. The secret never leaves this server.
        return ['key' => $this->keyId];
    }

    public function createOrder(Order $order, float $amount, Customer $customer, string $reference): array
    {
        $currency = $order->currency ?: $this->currency;

        try {
            $response = $this->request()->post(self::BASE.'/orders', [
                'amount' => self::toPaise($amount),
                'currency' => $currency,
                // Razorpay makes its own order id, so the receipt can be the
                // number people actually search the dashboard for. Capped at
                // 40 characters, which an order number is nowhere near.
                'receipt' => mb_substr((string) $order->number, 0, 40),
                'notes' => [
                    'order_number' => (string) $order->number,
                    'customer_id' => (string) $order->customer_id,
                ],
            ]);
        } catch (ConnectionException $e) {
            throw new RuntimeException('Razorpay could not be reached: '.$e->getMessage(), previous: $e);
        }

        if (! $response->successful()) {
            $this->fail('create order', $response->json('error.description'), $response->status());
        }

        $gatewayOrderId = (string) $response->json('id');

        return [
            'gateway_order_id' => $gatewayOrderId,
            'checkout' => $this->checkout($gatewayOrderId, $amount, $currency, $order, $customer),
            'meta' => ['receipt' => $response->json('receipt')],
        ];
    }

    /**
     * A Razorpay order stays payable until it is paid, and everything the
     * widget needs is on the attempt — so any open one can be reopened.
     */
    public function resume(Payment $payment, Order $order, Customer $customer): ?array
    {
        return $this->checkout(
            (string) $payment->gateway_order_id,
            (float) $payment->amount,
            $payment->currency ?: $this->currency,
            $order,
            $customer,
        );
    }

    /**
     * The checkout widget hands the app three strings; the signature is an
     * HMAC of the other two under the key secret. Anyone can post the first
     * two, so this is the only thing standing between `verify` and a free
     * order.
     */
    public function confirm(Payment $payment, array $input): array
    {
        $paymentId = (string) ($input['razorpay_payment_id'] ?? '');
        $signature = (string) ($input['razorpay_signature'] ?? '');

        if ($paymentId === '' || ! $this->matches("{$payment->gateway_order_id}|{$paymentId}", $signature, $this->keySecret)) {
            return ['status' => 'failed', 'payment_id' => $paymentId ?: null, 'method' => null, 'reason' => 'Signature did not match.'];
        }

        // Enrichment, not proof: the signature has already decided.
        $details = $this->fetchPayment($paymentId);

        return [
            'status' => 'paid',
            'payment_id' => $paymentId,
            'method' => is_string($details['method'] ?? null) ? $details['method'] : null,
            'reason' => null,
        ];
    }

    /**
     * The body is signed whole, under the webhook secret — a different secret
     * from the key's, set when the webhook is added in Razorpay's dashboard.
     */
    public function parseWebhook(Request $request): ?array
    {
        $signature = (string) $request->header('X-Razorpay-Signature', '');

        if (! $this->matches($request->getContent(), $signature, $this->webhookSecret)) {
            return null;
        }

        $event = (string) $request->input('event');
        $entity = (array) $request->input('payload.payment.entity', []);

        return [
            'event' => $event,
            'gateway_order_id' => $entity['order_id'] ?? $request->input('payload.order.entity.id'),
            'status' => match ($event) {
                'payment.captured', 'order.paid' => 'paid',
                'payment.failed' => 'failed',
                default => 'ignored',
            },
            'payment_id' => isset($entity['id']) ? (string) $entity['id'] : null,
            'method' => is_string($entity['method'] ?? null) ? $entity['method'] : null,
            'reason' => is_string($entity['error_description'] ?? null) ? $entity['error_description'] : null,
        ];
    }

    /**
     * Exactly what Razorpay Checkout's `options` wants, so the app passes it
     * through instead of assembling it.
     *
     * @return array<string, mixed>
     */
    private function checkout(string $gatewayOrderId, float $amount, string $currency, Order $order, Customer $customer): array
    {
        return [
            'key' => $this->keyId,
            'order_id' => $gatewayOrderId,
            'amount' => self::toPaise($amount),
            'currency' => $currency,
            'name' => Setting::cached('store_name', config('app.name')),
            'description' => "Order {$order->number}",
            'prefill' => [
                'name' => $customer->name,
                'email' => $customer->email,
                'contact' => $order->phone ?? $customer->phone,
            ],
        ];
    }

    /**
     * Rupees to paise, the way Razorpay counts.
     *
     * Rounded before the cast: `(int) (93.45 * 100)` is 9344 on a binary float
     * and the shopper is short-changed by a paisa.
     */
    public static function toPaise(float $amount): int
    {
        return (int) round($amount * 100);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fetchPayment(string $paymentId): ?array
    {
        try {
            $response = $this->request()->get(self::BASE.'/payments/'.$paymentId);
        } catch (ConnectionException $e) {
            Log::warning('Razorpay payment lookup failed.', ['payment_id' => $paymentId, 'error' => $e->getMessage()]);

            return null;
        }

        /** @var array<string, mixed>|null $body */
        $body = $response->successful() ? $response->json() : null;

        return $body;
    }

    private function matches(string $payload, string $signature, ?string $secret): bool
    {
        if ($secret === null || $secret === '' || $signature === '') {
            return false;
        }

        // `hash_equals` rather than `===`: the comparison is against a secret
        // and a timing side channel is the whole point of the function.
        return hash_equals(hash_hmac('sha256', $payload, $secret), $signature);
    }

    private function request(): PendingRequest
    {
        return Http::withBasicAuth($this->keyId, $this->keySecret)
            ->acceptJson()
            ->connectTimeout($this->connectTimeout)
            ->timeout($this->timeout);
    }

    private function fail(string $what, mixed $description, int $status): never
    {
        $description = is_string($description) ? $description : null;

        Log::error("Razorpay could not {$what}.", ['status' => $status, 'description' => $description]);

        throw new RuntimeException($description ?: "Razorpay could not {$what}.");
    }
}
