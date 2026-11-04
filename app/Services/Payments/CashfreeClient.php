<?php

namespace App\Services\Payments;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Cashfree Payments (PG API, version 2023-08-01), spoken over HTTP.
 *
 * Unlike Razorpay, Cashfree has a separate host for test and live, and its
 * checkout hands the app nothing signed: the SDK only says "done". So
 * `confirm()` never believes the app — it asks Cashfree's own server whether
 * the order is PAID.
 *
 * Amounts are in rupees here, not paise.
 */
class CashfreeClient implements PaymentGatewayClient
{
    private const API_VERSION = '2023-08-01';

    public function __construct(
        private readonly string $appId,
        private readonly string $secretKey,
        private readonly string $mode = 'test',
        private readonly string $currency = 'INR',
        private readonly int $connectTimeout = 5,
        private readonly int $timeout = 20,
    ) {}

    public function driver(): string
    {
        return 'cashfree';
    }

    public function mode(): string
    {
        return $this->mode === 'live' ? 'live' : 'test';
    }

    /**
     * Looks up an order id nobody has used. A 404 means the keys were
     * accepted and the order simply does not exist; a 401 means the keys are
     * wrong. Nothing is created.
     */
    public function ping(): bool
    {
        try {
            $status = $this->request()->get($this->base().'/orders/ping_'.bin2hex(random_bytes(6)))->status();
        } catch (ConnectionException) {
            return false;
        }

        return in_array($status, [200, 404], true);
    }

    public function publicConfig(): array
    {
        // Cashfree's SDK needs no key on the phone — only which environment
        // to open, and the session id `create-intent` hands back.
        return ['environment' => $this->sdkEnvironment()];
    }

    public function createOrder(Order $order, float $amount, Customer $customer, string $reference): array
    {
        $phone = preg_replace('/\D+/', '', (string) ($order->phone ?? $customer->phone));

        try {
            $response = $this->request()->post($this->base().'/orders', [
                'order_id' => $reference,
                'order_amount' => round($amount, 2),
                'order_currency' => $order->currency ?: $this->currency,
                'customer_details' => array_filter([
                    'customer_id' => 'customer_'.$customer->id,
                    // Cashfree insists on a phone; the last ten digits drop
                    // any +91 the address was saved with.
                    'customer_phone' => $phone !== '' ? substr((string) $phone, -10) : null,
                    'customer_email' => $customer->email,
                    'customer_name' => $customer->name,
                ]),
                'order_meta' => [
                    'notify_url' => route('api.customer.payments.webhook', 'cashfree'),
                ],
                'order_note' => "Order {$order->number}",
            ]);
        } catch (ConnectionException $e) {
            throw new RuntimeException('Cashfree could not be reached: '.$e->getMessage(), previous: $e);
        }

        if (! $response->successful()) {
            $this->fail('create order', $response->json('message'), $response->status());
        }

        $sessionId = (string) $response->json('payment_session_id');

        return [
            'gateway_order_id' => $reference,
            // What Cashfree's mobile SDK wants to open its checkout.
            'checkout' => [
                'payment_session_id' => $sessionId,
                'order_id' => $reference,
                'environment' => $this->sdkEnvironment(),
            ],
            'meta' => ['cf_order_id' => $response->json('cf_order_id')],
        ];
    }

    /**
     * Reopened from the session id kept when the attempt was made. Cashfree
     * cannot hand that id out again, so an attempt without one is not
     * resumable and a fresh one is opened instead.
     */
    public function resume(Payment $payment, Order $order, Customer $customer): ?array
    {
        $checkout = $payment->meta['checkout'] ?? null;

        if (! is_array($checkout) || empty($checkout['payment_session_id'])) {
            return null;
        }

        return [...$checkout, 'environment' => $this->sdkEnvironment()];
    }

    /**
     * The SDK says only "done", so Cashfree's server is asked instead. The
     * app's word is never the proof.
     */
    public function confirm(Payment $payment, array $input): array
    {
        $orderId = (string) $payment->gateway_order_id;

        try {
            $order = $this->request()->get($this->base().'/orders/'.rawurlencode($orderId));
        } catch (ConnectionException $e) {
            Log::warning('Cashfree order lookup failed.', ['order_id' => $orderId, 'error' => $e->getMessage()]);

            return ['status' => 'pending', 'payment_id' => null, 'method' => null, 'reason' => 'Cashfree could not be reached.'];
        }

        if (! $order->successful()) {
            return ['status' => 'pending', 'payment_id' => null, 'method' => null, 'reason' => 'Cashfree did not recognise this payment.'];
        }

        $status = (string) $order->json('order_status');

        if ($status !== 'PAID') {
            return [
                // ACTIVE is "not paid yet" — the shopper may still be on the
                // UPI app. Only a closed order is a failure.
                'status' => in_array($status, ['EXPIRED', 'TERMINATED'], true) ? 'failed' : 'pending',
                'payment_id' => null,
                'method' => null,
                'reason' => $status === 'ACTIVE' ? 'The payment has not been received yet.' : "Cashfree says the order is {$status}.",
            ];
        }

        $success = $this->successfulPayment($orderId);

        return [
            'status' => 'paid',
            'payment_id' => $success['cf_payment_id'] ?? (string) ($order->json('cf_order_id') ?? $orderId),
            'method' => $success['payment_group'] ?? null,
            'reason' => null,
        ];
    }

    /**
     * Signed as base64(HMAC-SHA256(timestamp . raw body)) under the secret
     * key, sent in `x-webhook-signature` with the timestamp beside it.
     */
    public function parseWebhook(Request $request): ?array
    {
        $signature = (string) $request->header('x-webhook-signature', '');
        $timestamp = (string) $request->header('x-webhook-timestamp', '');

        if ($signature === '' || $timestamp === '') {
            return null;
        }

        $expected = base64_encode(hash_hmac('sha256', $timestamp.$request->getContent(), $this->secretKey, true));

        if (! hash_equals($expected, $signature)) {
            return null;
        }

        $type = (string) $request->input('type');
        $payment = (array) $request->input('data.payment', []);

        return [
            'event' => $type,
            'gateway_order_id' => $request->input('data.order.order_id'),
            'status' => match ($type) {
                'PAYMENT_SUCCESS_WEBHOOK' => 'paid',
                'PAYMENT_FAILED_WEBHOOK' => 'failed',
                // A shopper who closed the sheet can still tap Pay again.
                default => 'ignored',
            },
            'payment_id' => isset($payment['cf_payment_id']) ? (string) $payment['cf_payment_id'] : null,
            'method' => is_string($payment['payment_group'] ?? null) ? $payment['payment_group'] : null,
            'reason' => is_string($payment['payment_message'] ?? null) ? $payment['payment_message'] : null,
        ];
    }

    /**
     * @return array{cf_payment_id?: string, payment_group?: string|null}
     */
    private function successfulPayment(string $orderId): array
    {
        try {
            $response = $this->request()->get($this->base().'/orders/'.rawurlencode($orderId).'/payments');
        } catch (ConnectionException) {
            return [];
        }

        $paid = collect((array) $response->json())
            ->first(fn ($row) => is_array($row) && ($row['payment_status'] ?? null) === 'SUCCESS');

        if (! is_array($paid)) {
            return [];
        }

        return [
            'cf_payment_id' => (string) ($paid['cf_payment_id'] ?? ''),
            'payment_group' => is_string($paid['payment_group'] ?? null) ? $paid['payment_group'] : null,
        ];
    }

    private function sdkEnvironment(): string
    {
        return $this->mode() === 'live' ? 'PRODUCTION' : 'SANDBOX';
    }

    private function base(): string
    {
        return $this->mode() === 'live'
            ? 'https://api.cashfree.com/pg'
            : 'https://sandbox.cashfree.com/pg';
    }

    private function request(): PendingRequest
    {
        return Http::withHeaders([
            'x-client-id' => $this->appId,
            'x-client-secret' => $this->secretKey,
            'x-api-version' => self::API_VERSION,
        ])
            ->acceptJson()
            ->connectTimeout($this->connectTimeout)
            ->timeout($this->timeout);
    }

    private function fail(string $what, mixed $description, int $status): never
    {
        $description = is_string($description) ? $description : null;

        Log::error("Cashfree could not {$what}.", ['status' => $status, 'description' => $description]);

        throw new RuntimeException($description ?: "Cashfree could not {$what}.");
    }
}
