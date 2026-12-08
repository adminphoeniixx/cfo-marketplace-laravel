<?php

use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentGateway;
use App\Models\PaymentMethod;
use App\Models\WalletTransaction;
use Illuminate\Support\Facades\Http;

/*
| Taking money through whichever gateway the panel has switched on, with the
| keys typed into the panel rather than the environment.
*/

beforeEach(function () {
    $this->customer = actingAsCustomer();

    $this->address = $this->customer->addresses()->create([
        'label' => 'Home',
        'first_name' => 'Priya',
        'last_name' => 'Nair',
        'address_line1' => '42 Beach Road',
        'city' => 'Chennai',
        'state' => 'Tamil Nadu',
        'postcode' => '600090',
        'country' => 'IN',
        'phone' => '+91 98765 43210',
        'is_default_shipping' => true,
    ]);

    PaymentMethod::query()->whereNotIn('code', ['upi', 'cash-on-delivery'])->update(['is_active' => false]);

    // Nothing from the environment: every key here comes off a row.
    config(['services.razorpay.key' => null, 'services.razorpay.secret' => null, 'services.razorpay.webhook_secret' => null]);

    $this->razorpay = PaymentGateway::where('driver', 'razorpay')->firstOrFail();
    $this->cashfree = PaymentGateway::where('driver', 'cashfree')->firstOrFail();

    $this->razorpay->update(['credentials' => [
        'key_id' => 'rzp_live_PANEL', 'key_secret' => 'panel_secret', 'webhook_secret' => 'panel_whsec',
    ]]);
    $this->cashfree->update(['mode' => 'test', 'credentials' => ['app_id' => 'CF_APP', 'secret_key' => 'cf_secret']]);

    Http::fake([
        'api.razorpay.com/v1/orders' => Http::response(['id' => 'order_PANEL1', 'receipt' => '#1']),
        'api.razorpay.com/v1/payments/*' => Http::response(['id' => 'pay_PANEL1', 'method' => 'upi']),
        'sandbox.cashfree.com/pg/orders' => Http::response([
            'cf_order_id' => 555,
            'payment_session_id' => 'session_CF1',
            'order_status' => 'ACTIVE',
        ]),
    ]);
});

function switchOn(PaymentGateway $gateway): void
{
    PaymentGateway::query()->update(['is_active' => false]);
    $gateway->update(['is_active' => true]);
}

/** Place an order for one ₹1,000 product and hand it back. */
function onlineOrder(array $extra = []): Order
{
    test()->postJson(route('api.customer.cart.items.store'), [
        'product_id' => sellableProduct(['price' => 1000])->id,
    ])->assertOk();

    test()->postJson(route('api.customer.orders.store'), [
        'address_id' => test()->address->id,
        'payment_method' => 'upi',
        ...$extra,
    ])->assertCreated();

    return Order::latest('id')->firstOrFail();
}

test('with every gateway off, the app is told online payment is off', function () {
    $response = $this->getJson(route('api.customer.payments.config'))
        ->assertOk()
        ->assertJsonPath('data.enabled', false)
        ->assertJsonPath('data.gateway', null)
        ->assertJsonPath('data.config', null);

    // Each method says what placing an order with it leads to.
    $flows = collect($response->json('data.methods'))->mapWithKeys(fn ($m) => [$m['code'] => [$m['flow'], $m['gateway']]]);
    expect($flows->all())->toBe([
        'upi' => ['none', null],
        'cash-on-delivery' => ['cod', null],
    ]);

    // And an online order is settled on placement, as before.
    expect(onlineOrder()->payment_status)->toBe('paid');
});

test('the app is told the gateway and its publishable key, never a secret', function () {
    switchOn($this->razorpay);

    $response = $this->getJson(route('api.customer.payments.config'))
        ->assertOk()
        ->assertJsonPath('data.enabled', true)
        ->assertJsonPath('data.gateway', 'razorpay')
        ->assertJsonPath('data.mode', 'live')
        ->assertJsonPath('data.config.key', 'rzp_live_PANEL');

    expect($response->getContent())->not->toContain('panel_secret')
        ->not->toContain('panel_whsec');

    $this->getJson(route('api.customer.checkout'))
        ->assertJsonPath('payment_gateway.gateway', 'razorpay');
});

test('each payment method names the flow and gateway it leads to', function () {
    switchOn($this->cashfree);

    $byCode = fn ($methods) => collect($methods)->keyBy('code');

    $config = $byCode($this->getJson(route('api.customer.payments.config'))->assertOk()->json('data.methods'));
    expect($config['upi']['flow'])->toBe('gateway')
        ->and($config['upi']['gateway'])->toBe('cashfree')
        ->and($config['cash-on-delivery']['flow'])->toBe('cod')
        ->and($config['cash-on-delivery']['gateway'])->toBeNull();

    // The checkout screen carries the same fields.
    $checkout = $byCode($this->getJson(route('api.customer.checkout'))->assertOk()->json('payment_methods'));
    expect($checkout['upi']['flow'])->toBe('gateway')
        ->and($checkout['upi']['gateway'])->toBe('cashfree');

    // And the order placed with it really does wait for that gateway.
    expect(onlineOrder()->payment_status)->toBe('pending');
});

test('a gateway switched on with no keys counts as off', function () {
    $this->cashfree->update(['credentials' => null, 'is_active' => true]);

    $this->getJson(route('api.customer.payments.config'))->assertJsonPath('data.enabled', false);
});

test('razorpay works off keys typed into the panel', function () {
    switchOn($this->razorpay);

    $order = onlineOrder();

    expect($order->payment_status)->toBe('pending');

    $this->postJson(route('api.customer.payments.intent'), ['order_number' => $order->number])
        ->assertCreated()
        ->assertJsonPath('data.gateway', 'razorpay')
        ->assertJsonPath('data.key', 'rzp_live_PANEL')
        ->assertJsonPath('data.checkout.key', 'rzp_live_PANEL')
        ->assertJsonPath('data.checkout.order_id', 'order_PANEL1')
        ->assertJsonPath('data.checkout.amount', 100000);

    $this->postJson(route('api.customer.payments.verify'), [
        'razorpay_order_id' => 'order_PANEL1',
        'razorpay_payment_id' => 'pay_PANEL1',
        'razorpay_signature' => hash_hmac('sha256', 'order_PANEL1|pay_PANEL1', 'panel_secret'),
    ])->assertOk()->assertJsonPath('data.payment_status', 'paid');
});

test('cashfree opens a session the app can hand its SDK', function () {
    switchOn($this->cashfree);

    $order = onlineOrder();

    $this->postJson(route('api.customer.payments.intent'), ['order_number' => $order->number])
        ->assertCreated()
        ->assertJsonPath('data.gateway', 'cashfree')
        ->assertJsonPath('data.mode', 'test')
        ->assertJsonPath('data.key', null)
        ->assertJsonPath('data.checkout.payment_session_id', 'session_CF1')
        ->assertJsonPath('data.checkout.environment', 'SANDBOX');

    Http::assertSent(fn ($request) => $request->url() === 'https://sandbox.cashfree.com/pg/orders'
        && $request->hasHeader('x-client-id', 'CF_APP')
        && $request['order_amount'] == 1000
        // Ten digits, whatever the address was saved as.
        && $request['customer_details']['customer_phone'] === '9876543210');

    // Tapping Pay again reopens the same session.
    $this->postJson(route('api.customer.payments.intent'), ['order_number' => $order->number])
        ->assertJsonPath('data.checkout.payment_session_id', 'session_CF1');

    expect(Payment::where('order_id', $order->id)->count())->toBe(1);
});

test('cashfree is confirmed by asking cashfree, not by believing the app', function () {
    switchOn($this->cashfree);

    $order = onlineOrder();
    $this->postJson(route('api.customer.payments.intent'), ['order_number' => $order->number]);
    $reference = Payment::firstOrFail()->gateway_order_id;

    // Not paid yet: the shopper is still in their UPI app.
    Http::fake([
        "sandbox.cashfree.com/pg/orders/{$reference}" => Http::sequence()
            ->push(['order_status' => 'ACTIVE'])
            ->push(['order_status' => 'PAID', 'cf_order_id' => 555]),
        "sandbox.cashfree.com/pg/orders/{$reference}/payments" => Http::response([
            ['cf_payment_id' => 98765, 'payment_status' => 'SUCCESS', 'payment_group' => 'upi'],
        ]),
    ]);

    $this->postJson(route('api.customer.payments.verify'), ['order_number' => $order->number])
        ->assertStatus(422)
        ->assertJsonValidationErrors('order_number');

    expect($order->fresh()->payment_status)->toBe('pending');

    $this->postJson(route('api.customer.payments.verify'), ['order_number' => $order->number])
        ->assertOk()
        ->assertJsonPath('data.payment_status', 'paid')
        ->assertJsonPath('data.transaction_id', '98765');
});

test('a signed cashfree webhook settles the order and an unsigned one is refused', function () {
    switchOn($this->cashfree);

    $order = onlineOrder();
    $this->postJson(route('api.customer.payments.intent'), ['order_number' => $order->number]);
    $reference = Payment::firstOrFail()->gateway_order_id;

    $body = json_encode([
        'type' => 'PAYMENT_SUCCESS_WEBHOOK',
        'data' => [
            'order' => ['order_id' => $reference],
            'payment' => ['cf_payment_id' => 4242, 'payment_status' => 'SUCCESS', 'payment_group' => 'upi'],
        ],
    ], JSON_THROW_ON_ERROR);

    $url = route('api.customer.payments.webhook', 'cashfree');

    $this->call('POST', $url, server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_WEBHOOK_TIMESTAMP' => '1700000000',
        'HTTP_X_WEBHOOK_SIGNATURE' => 'forged',
    ], content: $body)->assertStatus(401);

    expect($order->fresh()->payment_status)->toBe('pending');

    $signature = base64_encode(hash_hmac('sha256', '1700000000'.$body, 'cf_secret', true));

    $this->call('POST', $url, server: [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_WEBHOOK_TIMESTAMP' => '1700000000',
        'HTTP_X_WEBHOOK_SIGNATURE' => $signature,
    ], content: $body)->assertOk();

    expect($order->fresh()->payment_status)->toBe('paid')
        ->and($order->fresh()->transaction_id)->toBe('4242');
});

test('a payment opened before a switch still settles through its own gateway', function () {
    switchOn($this->razorpay);

    $order = onlineOrder();
    $this->postJson(route('api.customer.payments.intent'), ['order_number' => $order->number]);

    // Somebody switches to Cashfree while the shopper is paying on Razorpay.
    switchOn($this->cashfree);

    $this->postJson(route('api.customer.payments.verify'), [
        'razorpay_order_id' => 'order_PANEL1',
        'razorpay_payment_id' => 'pay_PANEL1',
        'razorpay_signature' => hash_hmac('sha256', 'order_PANEL1|pay_PANEL1', 'panel_secret'),
    ])->assertOk()->assertJsonPath('data.payment_status', 'paid');
});

test('after a switch, paying again opens the new gateway', function () {
    switchOn($this->razorpay);

    $order = onlineOrder();
    $this->postJson(route('api.customer.payments.intent'), ['order_number' => $order->number])
        ->assertJsonPath('data.gateway', 'razorpay');

    switchOn($this->cashfree);

    $this->postJson(route('api.customer.payments.intent'), ['order_number' => $order->number])
        ->assertJsonPath('data.gateway', 'cashfree');
});

test('the gateway is asked only for what store credit did not cover', function () {
    switchOn($this->razorpay);

    WalletTransaction::create([
        'customer_id' => $this->customer->id,
        'amount' => 300,
        'kind' => 'refund',
        'description' => 'Earlier refund',
        'expires_at' => now()->addYear(),
    ]);

    $order = onlineOrder(['use_wallet' => true]);
    $due = round((float) $order->grand_total - 300, 2);

    expect((float) $order->wallet_amount)->toBe(300.0);

    $this->postJson(route('api.customer.payments.intent'), ['order_number' => $order->number])
        ->assertCreated()
        ->assertJsonPath('data.amount', fn ($amount) => (float) $amount === $due)
        ->assertJsonPath('data.amount_in_paise', (int) round($due * 100));

    Http::assertSent(fn ($request) => $request->url() === 'https://api.razorpay.com/v1/orders'
        && $request['amount'] === (int) round($due * 100));
});
