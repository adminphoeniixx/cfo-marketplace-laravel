<?php

use App\Actions\Shipping\BookShipment;
use App\Models\DeliveryPartner;
use App\Models\Order;
use App\Models\Vendor;
use App\Services\Couriers\Couriers;
use App\Services\Couriers\ShadowfaxClient;
use Illuminate\Support\Facades\Http;

/*
| Shadowfax, whose Forward Logistics API differs from the other two in the
| ways tested here: the pickup address travels with every booking, a refusal
| is an HTTP 200 that says "Failure", and there is no pickup to request.
*/

beforeEach(function () {
    DeliveryPartner::where('name', 'Shadowfax')->delete();

    $this->partner = DeliveryPartner::create([
        'name' => 'Shadowfax',
        'code' => 'shadowfax',
        'driver' => 'shadowfax',
        'credentials' => [
            'token' => 'sfx-token',
            'pickup_name' => 'CFO Warehouse',
            'pickup_phone' => '+91 98765 43211',
            'pickup_address' => '15 100ft Road, HAL 2nd Stage',
            'pickup_city' => 'Bangalore',
            'pickup_pincode' => '560008',
        ],
        'is_active' => true,
    ]);
});

function shadowfaxOrder(array $attributes = []): Order
{
    $vendor = Vendor::factory()->create(['status' => 'approved']);

    $order = Order::factory()->create([
        'status' => 'processing',
        'payment_status' => 'paid',
        'grand_total' => 1180,
        'subtotal' => 1000,
        'carrier' => 'Shadowfax',
        'tracking_number' => null,
        'shipping_address' => [
            'first_name' => 'Priya', 'last_name' => 'Nair',
            'address_line1' => '42 Beach Road', 'city' => 'Chennai',
            'state' => 'Tamil Nadu', 'postcode' => '600090', 'phone' => '9876543210',
        ],
        ...$attributes,
    ]);

    $order->items()->create([
        'vendor_id' => $vendor->id, 'name' => 'Kanchipuram silk saree',
        'sku' => 'SKU-1', 'unit_price' => 1000, 'quantity' => 2, 'total' => 2000,
    ]);

    return $order->load('items');
}

test('booking sends the pickup address with the order and returns the waybill', function () {
    Http::fake([
        'dale.shadowfax.in/api/v3/clients/orders/' => Http::response([
            'message' => 'Success', 'data' => ['awb_number' => 'SF123456789'], 'errors' => null,
        ]),
    ]);

    $order = shadowfaxOrder();

    expect(Couriers::forCarrier('Shadowfax')?->createShipment($order))->toBe('SF123456789');

    Http::assertSent(function ($request) use ($order) {
        return $request->hasHeader('Authorization', 'Token sfx-token')
            && $request['order_details']['client_order_id'] === $order->number
            && $request['order_details']['payment_mode'] === 'prepaid'
            && $request['order_details']['cod_amount'] === 0
            && $request['order_details']['actual_weight'] == 0.5
            && $request['customer_details']['pincode'] === 600090
            && $request['pickup_details']['pickup_type'] === 'seller'
            && $request['pickup_details']['contact'] === '9876543211'
            && $request['pickup_details']['pincode'] === 560008
            && $request['return_details']['return_type'] === 'seller'
            && $request['product_details'][0]['additional_details']['quantity'] === 2;
    });
});

test('a cash order is booked as COD for the full amount', function () {
    Http::fake(['dale.shadowfax.in/*' => Http::response(['message' => 'Success', 'data' => ['awb_number' => 'SF1']])]);

    Couriers::forCarrier('Shadowfax')?->createShipment(shadowfaxOrder([
        'payment_method' => 'Cash on Delivery',
        'payment_status' => 'pending',
    ]));

    Http::assertSent(fn ($request) => $request['order_details']['payment_mode'] === 'cod'
        && (float) $request['order_details']['cod_amount'] === 1180.0);
});

test('a refusal answered with HTTP 200 is still a refusal, with their reason', function () {
    Http::fake(['dale.shadowfax.in/*' => Http::response([
        'message' => 'Failure',
        'errors' => 'Invalid Pickup Pincode. Pickup pincode 560008 is not serviceable',
    ])]);

    expect(fn () => Couriers::forCarrier('Shadowfax')?->createShipment(shadowfaxOrder()))
        ->toThrow(RuntimeException::class, 'not serviceable');
});

test('a duplicate inside their window hands back the waybill already made', function () {
    Http::fake(['dale.shadowfax.in/*' => Http::response([
        'message' => 'Failure', 'errors' => 'Duplicate client_order_id', 'COID' => '#1001', 'AWB' => 'SF-EXISTING',
    ])]);

    expect(Couriers::forCarrier('Shadowfax')?->createShipment(shadowfaxOrder()))->toBe('SF-EXISTING');
});

test('BookShipment records the waybill on the order', function () {
    Http::fake(['dale.shadowfax.in/*' => Http::response(['message' => 'Success', 'data' => ['awb_number' => 'SF777']])]);

    $order = shadowfaxOrder();

    expect(app(BookShipment::class)->handle($order))->toBe('SF777')
        ->and($order->fresh()->tracking_number)->toBe('SF777');
});

test('staging credentials talk to the staging host', function () {
    $this->partner->update(['credentials' => [...$this->partner->credentials, 'environment' => 'Staging']]);

    Http::fake(['dale.staging.shadowfax.in/*' => Http::response([['code' => 110001, 'services' => ['Marketplace']]])]);

    expect(Couriers::forCarrier('Shadowfax')?->ping())->toBeTrue();

    Http::assertSent(fn ($request) => str_starts_with($request->url(), ShadowfaxClient::STAGING_URL));
});

test('a token without a pickup address is not a usable connection', function () {
    $this->partner->update(['credentials' => ['token' => 'sfx-token']]);

    expect(Couriers::forCarrier('Shadowfax'))->toBeNull();
});

test('serviceability needs the pincode listed with at least one tier', function () {
    Http::fake(['dale.shadowfax.in/*' => Http::sequence()
        ->push([['code' => 600090, 'services' => ['Marketplace']]])
        ->push([]),
    ]);

    $client = Couriers::forCarrier('Shadowfax');

    expect($client?->serviceability('600090')['serviceable'])->toBeTrue()
        ->and($client?->serviceability('999999')['serviceable'])->toBeFalse();
});

test('tracking turns their timeline into ours', function () {
    Http::fake(['dale.shadowfax.in/api/v4/clients/orders/SF1/track/' => Http::response([
        'message' => 'Success',
        'order_details' => ['awb_number' => 'SF1', 'status' => 'ofd', 'status_display' => 'Out For Delivery'],
        'tracking_details' => [
            ['created' => '2026-12-14T10:00:00Z', 'location' => 'BLR HUB', 'status_id' => 'picked', 'status' => 'Picked Up', 'remarks' => ''],
            ['created' => '2026-12-15T09:00:00Z', 'location' => 'CHENNAI', 'status_id' => 'ofd', 'status' => 'Out For Delivery', 'remarks' => 'Rider en route'],
        ],
    ])]);

    $tracking = Couriers::forCarrier('Shadowfax')?->track('SF1');

    expect($tracking['status'])->toBe('out_for_delivery')
        ->and($tracking['location'])->toBe('CHENNAI')
        ->and($tracking['scans'])->toHaveCount(2);
});

test('their return codes read as returns, not deliveries', function () {
    expect(ShadowfaxClient::normalise('rts_d'))->toBe('returned')
        ->and(ShadowfaxClient::normalise('rto'))->toBe('returning')
        ->and(ShadowfaxClient::normalise('nc'))->toBe('undelivered')
        ->and(ShadowfaxClient::normalise('delivered'))->toBe('delivered')
        ->and(ShadowfaxClient::normalise('cancelled_by_seller'))->toBe('cancelled');
});

test('cancel reads their own responseCode', function () {
    Http::fake(['dale.shadowfax.in/api/v3/clients/orders/cancel/' => Http::sequence()
        ->push(['responseCode' => 200, 'responseMsg' => 'Order cancelled'])
        ->push(['responseCode' => 400, 'responseMsg' => 'Already picked']),
    ]);

    $client = Couriers::forCarrier('Shadowfax');

    expect($client?->cancel('SF1'))->toBeTrue()
        ->and($client?->cancel('SF2'))->toBeFalse();
});

test('a label is the PDF link they host', function () {
    Http::fake(['dale.shadowfax.in/api/client/generate_label/' => Http::response([
        'message' => 'Success', 'data' => ['label_url' => 'https://storage.example/SF1.pdf'],
    ])]);

    expect(Couriers::forCarrier('Shadowfax')?->label('SF1'))->toBe('https://storage.example/SF1.pdf');
});

test('pickup asks Shadowfax nothing, because it assigns a rider by itself', function () {
    Http::fake();

    expect(Couriers::forCarrier('Shadowfax')?->schedulePickup(['SF1'])['scheduled'])->toBeTrue();

    Http::assertNothingSent();
});

test('a Shadowfax push with the header secret moves the parcel', function () {
    config(['services.shadowfax.webhook_token' => 'sfx-hook-secret']);

    $order = shadowfaxOrder(['status' => 'shipped', 'tracking_number' => 'SF-PUSH', 'shipped_at' => now()->subDay()]);

    $this->withHeaders(['Authorization' => 'sfx-hook-secret'])
        ->postJson(route('api.webhooks.couriers.shadowfax'), [
            'awb_number' => 'SF-PUSH',
            'order_id' => $order->number,
            'event' => 'ofd',
            'status' => 'Out For Delivery',
            'current_location' => 'CHENNAI',
            'event_timestamp' => '2026-12-15T09:00:00+05:30',
            'type' => 'FWD',
        ])
        ->assertOk();

    expect($order->fresh()->shipment_status)->toBe('out_for_delivery');
});

test('a Shadowfax push without the secret is refused', function () {
    config(['services.shadowfax.webhook_token' => 'sfx-hook-secret']);

    $order = shadowfaxOrder(['status' => 'shipped', 'tracking_number' => 'SF-PUSH']);

    $this->withHeaders(['Authorization' => 'wrong'])
        ->postJson(route('api.webhooks.couriers.shadowfax'), ['awb_number' => 'SF-PUSH', 'event' => 'delivered'])
        ->assertUnauthorized();

    expect($order->fresh()->shipment_status)->toBeNull();
});

test('a staging token in the production slot is named as such', function () {
    Http::fake([
        'dale.shadowfax.in/*' => Http::response(['detail' => 'Invalid token.'], 401),
        'dale.staging.shadowfax.in/*' => Http::response([['code' => 110001, 'services' => ['Marketplace']]]),
    ]);

    $client = Couriers::for($this->partner);

    expect($client->ping())->toBeFalse()
        ->and($client->pingFailure())->toContain('staging token')
        ->and($client->pingFailure())->toContain('Set Environment to Staging');
});

test('a token nobody knows carries their reason, not just "refused"', function () {
    Http::fake(['*' => Http::response(['detail' => 'Invalid token.'], 401)]);

    $client = Couriers::for($this->partner);

    expect($client->ping())->toBeFalse()
        ->and($client->pingFailure())->toContain('HTTP 401')
        ->and($client->pingFailure())->toContain('Invalid token.');
});

test('the word "Token" pasted along with the token is dropped', function () {
    $this->partner->update(['credentials' => [...$this->partner->credentials, 'token' => '  Token sfx-token ']]);

    Http::fake(['dale.shadowfax.in/*' => Http::response([['code' => 110001, 'services' => ['Marketplace']]])]);

    expect(Couriers::forCarrier('Shadowfax')?->ping())->toBeTrue();

    Http::assertSent(fn ($request) => $request->header('Authorization')[0] === 'Token sfx-token');
});
