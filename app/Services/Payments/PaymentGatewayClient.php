<?php

namespace App\Services\Payments;

use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use Illuminate\Http\Request;
use RuntimeException;

/**
 * What every payment gateway has to be able to do before this marketplace can
 * take money through it.
 *
 * Five things. Open an attempt, confirm one the app says succeeded, believe or
 * refuse a webhook, prove the keys work, and say what the app is allowed to
 * know. Everything about what follows a capture — flipping the order, the
 * receipt — belongs to `Payment`, so no client writes to the database.
 *
 * Adding a gateway is a class implementing this and an entry in
 * `PaymentGateways::DRIVERS`. Nothing else in the checkout has to change.
 */
interface PaymentGatewayClient
{
    /** The registry key: `razorpay`, `cashfree`, … */
    public function driver(): string;

    /** `test` or `live`. */
    public function mode(): string;

    /**
     * Prove the keys work without charging anybody. This is what the panel's
     * Test button calls.
     */
    public function ping(): bool;

    /**
     * What the app may be told before any order exists: a publishable key and
     * nothing else. A secret never appears here.
     *
     * @return array<string, mixed>
     */
    public function publicConfig(): array;

    /**
     * Open an attempt on the gateway for this much of this order.
     *
     * `$reference` is unique per attempt — some gateways refuse a second order
     * under an id they have already seen.
     *
     * @return array{gateway_order_id: string, checkout: array<string, mixed>, meta: array<string, mixed>}
     *
     * @throws RuntimeException When the gateway refuses or cannot be reached.
     */
    public function createOrder(Order $order, float $amount, Customer $customer, string $reference): array;

    /**
     * The checkout for an attempt already open, so tapping Pay again reopens
     * it instead of starting a second one. Null when it cannot be reopened —
     * the caller then opens a fresh attempt.
     *
     * @return array<string, mixed>|null
     */
    public function resume(Payment $payment, Order $order, Customer $customer): ?array;

    /**
     * Ask whether the money for this attempt really arrived.
     *
     * `$input` is whatever the app posted back from the checkout SDK. A
     * gateway that signs that hand-back (Razorpay) checks the signature, and
     * asks its own server when the signature is missing or wrong; one that
     * does not sign (Cashfree) always asks its own server. Neither believes
     * the app's word alone.
     *
     * @param  array<string, mixed>  $input
     * @return array{status: 'paid'|'failed'|'pending', payment_id: string|null, method: string|null, reason: string|null}
     */
    public function confirm(Payment $payment, array $input): array;

    /**
     * Read a webhook. Null when its signature does not hold — the caller
     * answers 401 and believes nothing in it.
     *
     * @return array{event: string, gateway_order_id: string|null, status: 'paid'|'failed'|'ignored', payment_id: string|null, method: string|null, reason: string|null}|null
     */
    public function parseWebhook(Request $request): ?array;
}
