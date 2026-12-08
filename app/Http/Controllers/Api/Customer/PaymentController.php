<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Http\Resources\Customer\OrderResource;
use App\Models\Order;
use App\Models\Payment;
use App\Services\Payments\PaymentGatewayClient;
use App\Services\Payments\PaymentGateways;
use App\Services\Payments\RazorpayClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Taking money, through whichever gateway the panel has switched on.
 *
 * One rule throughout: an order becomes `paid` only when the gateway says so,
 * in a way this server checks — a signature for Razorpay, a lookup on
 * Cashfree's own server. `create-intent` opens the attempt, `verify` settles
 * it from the app's hands, and the webhook settles it from the gateway's. The
 * two race each other on a healthy checkout, and `Payment::markPaid()` is
 * idempotent precisely because they do.
 *
 * Nothing here trusts a client-sent amount, status or order id: the figure
 * comes off the order, and the gateway decides whether the rest is true.
 */
class PaymentController extends Controller
{
    use ScopesToCustomer;

    /**
     * Which gateway is on, for the app to load the right SDK, and every way to
     * pay with the flow each one leads to. Open to anybody: it carries a
     * publishable key at most, never a secret.
     *
     * `methods` is not checked against a basket. Whether this basket and this
     * pincode take cash is answered by `GET /checkout`.
     */
    public function config(): JsonResponse
    {
        return response()->json(['data' => [
            ...PaymentGateways::forApp(),
            'methods' => CheckoutController::paymentMethods(),
        ]]);
    }

    /**
     * Open a payment for an order that is waiting for one.
     *
     * Repeating the call on the same unpaid order returns the attempt already
     * open rather than a second one — a shopper who backs out of the gateway
     * sheet and taps Pay again is the ordinary case, not a new order.
     */
    public function createIntent(Request $request): JsonResponse
    {
        $data = $request->validate([
            'order_number' => ['required_without:order_id', 'nullable', 'string', 'max:20'],
            'order_id' => ['required_without:order_number', 'nullable', 'integer'],
        ], [
            'order_number.required_without' => 'Send order_number (the order\'s number, such as 1043) or order_id.',
            'order_id.required_without' => 'Send order_number (the order\'s number, such as 1043) or order_id.',
        ]);

        $order = $this->orderFrom($request, $data);
        $client = PaymentGateways::active();

        $this->assertPayable($order, $client);

        /** @var PaymentGatewayClient $client */
        $due = $this->amountDue($order);

        $customer = $this->customer($request);

        /*
        | Reused only when it is the same gateway, the same environment and
        | the same amount. Switching gateway in the panel, or test keys for
        | live ones, leaves an old attempt pointing at an account that will
        | never see this money. An attempt from before modes were recorded is
        | taken to be in the current one.
        */
        $payment = $order->payments()
            ->where('status', 'created')
            ->where('gateway', $client->driver())
            ->where('amount', $due)
            ->latest('id')
            ->first();

        $checkout = $payment && ($payment->meta['mode'] ?? $client->mode()) === $client->mode()
            ? $client->resume($payment, $order, $customer)
            : null;

        if ($checkout === null) {
            $payment = $this->open($order, $client, $due);
            /** @var array<string, mixed> $checkout */
            $checkout = $payment->meta['checkout'];
        }

        return response()->json([
            'data' => [
                'gateway' => $payment->gateway,
                'mode' => $client->mode(),
                // Razorpay's publishable key, kept at the top level where the
                // first app build reads it. Null for a gateway with none.
                'key' => $client instanceof RazorpayClient ? $client->keyId() : null,
                'gateway_order_id' => $payment->gateway_order_id,
                'order_number' => $order->number,
                'amount' => (float) $payment->amount,
                // Paise, for the gateways that count in it — so the app is
                // not the third place in this system doing the ×100.
                'amount_in_paise' => RazorpayClient::toPaise((float) $payment->amount),
                'currency' => $payment->currency,
                'name' => $checkout['name'] ?? null,
                'description' => "Order {$order->number}",
                'prefill' => [
                    'name' => $customer->name,
                    'email' => $customer->email,
                    'contact' => $order->phone ?? $customer->phone,
                ],
                // Exactly what this gateway's SDK wants to open, passed
                // straight through. Its shape depends on `gateway`.
                'checkout' => $checkout,
            ],
        ], 201);
    }

    /**
     * Settle a payment the app has just been handed by the gateway's SDK.
     *
     * Razorpay hands back three signed strings, which are checked here.
     * Cashfree hands back nothing signed, so the app sends only the order
     * number and this server asks Cashfree whether it was paid.
     */
    public function verify(Request $request): JsonResponse
    {
        $data = $request->validate([
            'order_number' => ['required_without_all:razorpay_order_id,order_id', 'nullable', 'string', 'max:20'],
            'order_id' => ['nullable', 'integer'],
            'razorpay_order_id' => ['required_without_all:order_number,order_id', 'nullable', 'string', 'max:80'],
            'razorpay_payment_id' => ['required_with:razorpay_order_id', 'nullable', 'string', 'max:80'],
            'razorpay_signature' => ['required_with:razorpay_order_id', 'nullable', 'string', 'max:255'],
        ]);

        $customerId = $this->customer($request)->id;
        $signed = filled($data['razorpay_order_id'] ?? null);

        // Scoped to this shopper's own orders, so one customer cannot settle
        // — or read the state of — another's payment.
        $payment = $signed
            ? Payment::query()
                ->where('gateway', 'razorpay')
                ->where('gateway_order_id', $data['razorpay_order_id'])
                ->whereHas('order', fn ($query) => $query->where('customer_id', $customerId))
                ->firstOrFail()
            : $this->latestAttempt($this->orderFrom($request, $data));

        $field = $signed ? 'razorpay_signature' : 'order_number';

        // The gateway the payment was opened through — switched on or not.
        $client = PaymentGateways::forDriver($payment->gateway);

        if (! $client) {
            throw ValidationException::withMessages([
                $field => 'Online payment is not available right now.',
            ]);
        }

        if (! $payment->isPaid()) {
            $result = $client->confirm($payment, $data);

            if ($result['status'] === 'failed') {
                $payment->markFailed($result['reason'], array_filter(['payment_id' => $result['payment_id']]));

                throw ValidationException::withMessages([
                    $field => $signed ? 'That payment could not be verified.' : ($result['reason'] ?? 'The payment failed.'),
                ]);
            }

            if ($result['status'] === 'pending') {
                throw ValidationException::withMessages([
                    $field => $result['reason'] ?? 'The payment has not been received yet.',
                ]);
            }

            $payment->markPaid((string) $result['payment_id'], $result['method'], ['verified_by' => 'app']);
        }

        return response()->json([
            'data' => new OrderResource($payment->order->fresh()->load(['items', 'events'])),
        ]);
    }

    /**
     * A gateway's own account of what happened.
     *
     * Public by necessity — a gateway carries no token — and trusted only
     * because the body is signed. It is also the path that saves an order when
     * the app dies between paying and telling us, which is exactly when a
     * shopper is angriest.
     */
    public function webhook(Request $request, string $gateway): JsonResponse
    {
        $client = PaymentGateways::forDriver($gateway);
        $event = $client?->parseWebhook($request);

        if ($event === null) {
            Log::warning('Payment webhook rejected: bad signature or no keys.', ['gateway' => $gateway]);

            return response()->json(['received' => false], 401);
        }

        $payment = $event['gateway_order_id']
            ? Payment::where('gateway', $gateway)->where('gateway_order_id', $event['gateway_order_id'])->first()
            : null;

        if (! $payment) {
            // Answered 200 on purpose: an event for something this marketplace
            // has no record of is not a failure the gateway should retry for
            // days.
            Log::info('Payment webhook for an unknown order.', [
                'gateway' => $gateway,
                'event' => $event['event'],
                'order_id' => $event['gateway_order_id'],
            ]);

            return response()->json(['received' => true]);
        }

        match ($event['status']) {
            'paid' => $payment->markPaid(
                $event['payment_id'] ?? $payment->gateway_payment_id ?? 'unknown',
                $event['method'],
                ['settled_by' => 'webhook', 'event' => $event['event']],
            ),
            'failed' => $payment->markFailed(
                $event['reason'] ?? 'Payment failed.',
                ['settled_by' => 'webhook', 'event' => $event['event']],
            ),
            default => null,
        };

        return response()->json(['received' => true]);
    }

    /**
     * What is left to collect once store credit has paid its share. Charging
     * `grand_total` here would take the credit's part twice.
     */
    protected function amountDue(Order $order): float
    {
        return round(max((float) $order->grand_total - (float) $order->wallet_amount, 0), 2);
    }

    /**
     * The shopper's own order, by `order_number` (with or without the `#`)
     * or, failing that, by `order_id`. The number wins when both are sent.
     *
     * @param  array<string, mixed>  $data
     */
    protected function orderFrom(Request $request, array $data): Order
    {
        if (filled($data['order_number'] ?? null)) {
            return $this->findOwnedOrder($request, (string) $data['order_number']);
        }

        return $this->customerOrders($request)
            ->with(['items', 'events'])
            ->whereKey((int) $data['order_id'])
            ->firstOrFail();
    }

    /**
     * The attempt an order-number `verify` is about: the newest one not yet
     * failed, or the paid one if a webhook got there first.
     *
     * @throws ValidationException
     */
    protected function latestAttempt(Order $order): Payment
    {
        $payment = $order->payments()
            ->whereIn('status', ['created', 'paid'])
            ->orderByRaw("case when status = 'paid' then 0 else 1 end")
            ->latest('id')
            ->first();

        if (! $payment) {
            throw ValidationException::withMessages([
                'order_number' => 'No payment has been opened for this order. Call create-intent first.',
            ]);
        }

        return $payment;
    }

    /**
     * @throws ValidationException
     */
    protected function assertPayable(Order $order, ?PaymentGatewayClient $client): void
    {
        if ($client === null) {
            // A configuration fact, not the shopper's mistake — but it has to
            // reach them as something the app can show rather than a 500.
            throw ValidationException::withMessages([
                'order_number' => 'Online payment is not available right now.',
            ]);
        }

        if ($order->payment_status === 'paid') {
            throw ValidationException::withMessages(['order_number' => 'This order is already paid.']);
        }

        if ($order->isPayOnDelivery()) {
            throw ValidationException::withMessages([
                'order_number' => 'This order is being paid on delivery.',
            ]);
        }

        if (in_array($order->status, ['cancelled', 'refunded'], true)) {
            throw ValidationException::withMessages(['order_number' => 'This order has been cancelled.']);
        }

        if ($this->amountDue($order) <= 0) {
            throw ValidationException::withMessages(['order_number' => 'Nothing is left to pay on this order.']);
        }
    }

    /**
     * @throws ValidationException
     */
    protected function open(Order $order, PaymentGatewayClient $client, float $amount): Payment
    {
        $customer = $order->customer;
        // Unique per attempt: Cashfree refuses a second order under an id it
        // has already seen, and a retry after a failure is a new attempt.
        $reference = 'order_'.$order->id.'_'.Str::lower(Str::random(8));

        try {
            $opened = $client->createOrder($order, $amount, $customer, $reference);
        } catch (RuntimeException $e) {
            Log::error('Payment could not be opened.', [
                'gateway' => $client->driver(),
                'order' => $order->number,
                'error' => $e->getMessage(),
            ]);

            throw ValidationException::withMessages([
                'order_number' => 'The payment provider could not be reached. Try again in a moment.',
            ]);
        }

        return $order->payments()->create([
            'customer_id' => $order->customer_id,
            'gateway' => $client->driver(),
            'gateway_order_id' => $opened['gateway_order_id'],
            'status' => 'created',
            'amount' => $amount,
            'currency' => $order->currency ?: 'INR',
            'meta' => [
                ...$opened['meta'],
                'mode' => $client->mode(),
                'checkout' => $opened['checkout'],
            ],
        ]);
    }
}
