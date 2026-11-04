<?php

use App\Models\PaymentGateway;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

/*
| Payment gateways in the panel: keys as a form, one switch, and nothing that
| reads a secret back out.
*/

beforeEach(function () {
    actingAsAdmin();

    $this->razorpay = PaymentGateway::where('driver', 'razorpay')->firstOrFail();
    $this->cashfree = PaymentGateway::where('driver', 'cashfree')->firstOrFail();
});

test('every gateway the code speaks ships with a row, switched off', function () {
    expect(PaymentGateway::pluck('driver')->all())->toContain('razorpay', 'cashfree')
        ->and(PaymentGateway::active()->count())->toBe(0);
});

test('keys are stored encrypted and the screen is told only which are set', function () {
    $this->put(route('admin.payment-gateways.update', $this->razorpay), [
        'credentials' => ['key_id' => 'rzp_live_ABC', 'key_secret' => 'very-secret', 'webhook_secret' => 'whsec_1'],
    ])->assertRedirect();

    $this->razorpay->refresh();

    expect($this->razorpay->credentials['key_secret'])->toBe('very-secret')
        ->and(DB::table('payment_gateways')->where('id', $this->razorpay->id)->value('credentials'))
        ->not->toContain('very-secret');

    $this->get(route('admin.payments.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/payments/Index')
            ->where('gateways.0.driver', 'razorpay')
            ->where('gateways.0.credentials_set', ['key_id', 'key_secret', 'webhook_secret'])
            ->where('gateways.0.is_complete', true)
            ->where('gateways.0.webhook_url', route('api.customer.payments.webhook', 'razorpay'))
            ->has('gatewayDrivers.cashfree.fields.secret_key'))
        ->assertDontSee('very-secret')
        ->assertDontSee('whsec_1');
});

test('a blank secret keeps the one already stored', function () {
    $this->cashfree->update(['credentials' => ['app_id' => 'CF_APP', 'secret_key' => 'cf-secret']]);

    // Switching to live, leaving the secret blank because it was shown as dots.
    $this->put(route('admin.payment-gateways.update', $this->cashfree), [
        'mode' => 'live',
        'credentials' => ['app_id' => 'CF_APP_LIVE', 'secret_key' => ''],
    ])->assertRedirect();

    expect($this->cashfree->fresh()->credentials)->toBe(['app_id' => 'CF_APP_LIVE', 'secret_key' => 'cf-secret'])
        ->and($this->cashfree->fresh()->mode)->toBe('live');
});

test('fields a gateway does not ask for are not stored', function () {
    $this->put(route('admin.payment-gateways.update', $this->cashfree), [
        'mode' => 'test',
        'credentials' => ['app_id' => 'CF_APP', 'secret_key' => 'cf-secret', 'stray' => 'x'],
    ])->assertRedirect();

    expect($this->cashfree->fresh()->credentials)->not->toHaveKey('stray');
});

test('a gateway with missing keys cannot be switched on', function () {
    $this->patch(route('admin.payment-gateways.toggle', $this->cashfree))
        ->assertRedirect()
        ->assertSessionHas('error');

    expect($this->cashfree->fresh()->is_active)->toBeFalse();
});

test('switching one gateway on switches the other off', function () {
    $this->razorpay->update(['credentials' => ['key_id' => 'rzp_test_A', 'key_secret' => 's'], 'is_active' => true]);
    $this->cashfree->update(['credentials' => ['app_id' => 'CF', 'secret_key' => 's']]);

    $this->patch(route('admin.payment-gateways.toggle', $this->cashfree))->assertSessionHas('success');

    expect($this->cashfree->fresh()->is_active)->toBeTrue()
        ->and($this->razorpay->fresh()->is_active)->toBeFalse()
        ->and(PaymentGateway::active()->count())->toBe(1);

    // And off again leaves none on.
    $this->patch(route('admin.payment-gateways.toggle', $this->cashfree));

    expect(PaymentGateway::active()->count())->toBe(0);
});

test('testing keys charges nothing and records the answer', function () {
    Http::fake([
        'api.razorpay.com/v1/orders*' => Http::response(['items' => []]),
    ]);

    $this->razorpay->update(['credentials' => ['key_id' => 'rzp_test_A', 'key_secret' => 's']]);

    $this->post(route('admin.payment-gateways.test', $this->razorpay))->assertSessionHas('success');

    expect($this->razorpay->fresh()->connected_at)->not->toBeNull();

    Http::assertSent(fn ($request) => $request->method() === 'GET');
    Http::assertNotSent(fn ($request) => $request->method() === 'POST');
});

test('refused keys are recorded as refused', function () {
    Http::fake([
        'sandbox.cashfree.com/*' => Http::response(['message' => 'authentication Failed'], 401),
    ]);

    $this->cashfree->update(['credentials' => ['app_id' => 'CF', 'secret_key' => 'wrong']]);

    $this->post(route('admin.payment-gateways.test', $this->cashfree))->assertSessionHas('error');

    expect($this->cashfree->fresh()->connected_at)->toBeNull()
        ->and($this->cashfree->fresh()->connection_error)->not->toBeNull();
});

test('changed keys are untested again', function () {
    $this->razorpay->update([
        'credentials' => ['key_id' => 'rzp_test_A', 'key_secret' => 's'],
        'connected_at' => now(),
    ]);

    $this->put(route('admin.payment-gateways.update', $this->razorpay), [
        'credentials' => ['key_secret' => 'rotated'],
    ]);

    expect($this->razorpay->fresh()->connected_at)->toBeNull();
});
