<?php

use App\Actions\Shipping\BookShipment;
use App\Models\DeliveryPartner;
use App\Models\Order;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Couriers\Couriers;
use Illuminate\Support\Facades\Http;

/*
| Shipway, an aggregator: Basic auth with the login email and License Key,
| booking and waybill in one call, a pickup that is a manifest of order ids,
| and a cancel in two steps, the parcel and then its order.
*/

beforeEach(function () {
    DeliveryPartner::where('name', 'Shipway')->delete();

    $this->partner = DeliveryPartner::create([
        'name' => 'Shipway',
        'code' => 'shipway',
        'driver' => 'shipway',
        'credentials' => [
            'email' => 'ops@example.com',
            'license_key' => 'sw-key',
            'warehouse_id' => '6430',
        ],
        'is_active' => true,
    ]);
});

function shipwayOrder(array $attributes = []): Order
{
    $vendor = Vendor::factory()->create(['status' => 'approved']);

    $order = Order::factory()->create([
        'status' => 'processing',
        'payment_status' => 'paid',
        'grand_total' => 1180,
        'subtotal' => 1000,
        'carrier' => 'Shipway',
        'tracking_number' => null,
        'shipping_address' => [
            'first_name' => 'Priya', 'last_name' => 'Nair',
            'address_line1' => '42 Beach Road', 'city' => 'Chennai',
            'state' => 'Tamil Nadu', 'postcode' => '600090', 'phone' => '+91 98765 43210',
        ],
        ...$attributes,
    ]);

    $order->items()->create([
        'vendor_id' => $vendor->id, 'name' => 'Kanchipuram silk saree',
        'sku' => 'SKU-1', 'unit_price' => 1000, 'quantity' => 2, 'total' => 2000,
    ]);

    return $order->load('items');
}

function shipwayBooked(string $awb = 'SW123'): array
{
    return [
        'success' => true,
        'message' => 'Order has been added successfully.',
        'awb_response' => [
            'success' => true, 'message' => 'AWB No. assigned Successfully',
            'AWB' => $awb, 'carrier_id' => '3411',
            'shipping_url' => 'https://app.shipway.com/shipping_labels/abc_thermal.pdf',
        ],
    ];
}

test('booking pushes the order against the warehouse and returns the waybill', function () {
    Http::fake(['app.shipway.com/api/v2orders' => Http::response(shipwayBooked('SW123'), 201)]);

    $order = shipwayOrder();

    expect(Couriers::forCarrier('Shipway')?->createShipment($order))->toBe('SW123');

    Http::assertSent(function ($request) use ($order) {
        return $request->hasHeader('Authorization', 'Basic '.base64_encode('ops@example.com:sw-key'))
            && $request['order_id'] === $order->number
            && $request['warehouse_id'] === '6430'
            && $request['return_warehouse_id'] === '6430'
            && $request['payment_type'] === 'P'
            && $request['shipping_zipcode'] === '600090'
            && $request['shipping_phone'] === '9876543210'
            && $request['shipping_country'] === 'India'
            && $request['products'][0]['product_quantity'] === '2'
            && ! isset($request['carrier_id']);
    });
});

test('a cash order is pushed as COD, and a chosen courier is named', function () {
    $this->partner->update(['credentials' => [...$this->partner->credentials, 'carrier_id' => '3411']]);

    Http::fake(['app.shipway.com/*' => Http::response(shipwayBooked(), 201)]);

    Couriers::forCarrier('Shipway')?->createShipment(shipwayOrder([
        'payment_method' => 'Cash on Delivery',
        'payment_status' => 'pending',
    ]));

    Http::assertSent(fn ($request) => $request['payment_type'] === 'C' && $request['carrier_id'] === 3411);
});

test('an order added without a waybill is a refusal, with their reason', function () {
    Http::fake([
        'app.shipway.com/api/v2orders' => Http::response([
            'success' => true,
            'message' => 'Order has been added successfully.',
            'awb_response' => ['success' => false, 'message' => 'Insufficient wallet balance'],
        ], 201),
        'app.shipway.com/api/getorders*' => Http::response(['success' => 1, 'message' => []]),
    ]);

    expect(fn () => Couriers::forCarrier('Shipway')?->createShipment(shipwayOrder()))
        ->toThrow(RuntimeException::class, 'Insufficient wallet balance');
});

test('an order Shipway already booked hands back its waybill', function () {
    $order = shipwayOrder();

    Http::fake([
        'app.shipway.com/api/v2orders' => Http::response(['success' => false, 'message' => 'Order already exists'], 400),
        'app.shipway.com/api/getorders*' => Http::response([
            'success' => 1, 'message' => [['order_id' => $order->number, 'tracking_number' => 'SW-EXISTING']],
        ]),
    ]);

    expect(Couriers::forCarrier('Shipway')?->createShipment($order))->toBe('SW-EXISTING');
});

test('BookShipment records the waybill, and the label comes from the booking', function () {
    Http::fake(['app.shipway.com/*' => Http::response(shipwayBooked('SW777'), 201)]);

    $order = shipwayOrder();

    expect(app(BookShipment::class)->handle($order))->toBe('SW777')
        ->and($order->fresh()->tracking_number)->toBe('SW777')
        ->and(Couriers::forCarrier('Shipway')?->label('SW777'))->toBe('https://app.shipway.com/shipping_labels/abc_thermal.pdf');
});

test('a login without a warehouse is not a usable connection', function () {
    $this->partner->update(['credentials' => ['email' => 'ops@example.com', 'license_key' => 'sw-key']]);

    expect(Couriers::forCarrier('Shipway'))->toBeNull();
});

function shipwayAccount(): void
{
    Http::fake([
        'app.shipway.com/api/getwarehouses' => Http::response([
            'success' => 1, 'error' => '',
            'message' => ['6430' => ['warehouse_id' => '6430', 'title' => 'Main']],
        ]),
        'app.shipway.com/api/getcarrier' => Http::response([
            'success' => 1, 'error' => '',
            'message' => [['id' => '79862', 'name' => 'Delhivery Surface (0.250 kg)'], ['id' => '83251', 'name' => 'Shadowfax Surface (0.25kg)']],
        ]),
    ]);
}

test('ping checks the login, the warehouse and the courier are theirs', function () {
    shipwayAccount();
    $this->partner->update(['credentials' => [...$this->partner->credentials, 'carrier_id' => '79862']]);

    expect(Couriers::forCarrier('Shipway')?->ping())->toBeTrue();
});

test('without a courier, Test says Shipway needs one and lists the account\'s', function () {
    shipwayAccount();

    $client = Couriers::forCarrier('Shipway');

    expect($client?->ping())->toBeFalse()
        ->and($client?->pingFailure())->toContain('Courier ID')->toContain('79862 (Delhivery Surface');
});

test('a courier not on the account is refused by Test', function () {
    shipwayAccount();
    $this->partner->update(['credentials' => [...$this->partner->credentials, 'carrier_id' => '3411']]);

    $client = Couriers::forCarrier('Shipway');

    expect($client?->ping())->toBeFalse()
        ->and($client?->pingFailure())->toContain('Courier 3411 is not on this Shipway account');
});

test('a wrong warehouse id is named, with the ones that exist', function () {
    Http::fake(['app.shipway.com/api/getwarehouses' => Http::response([
        'success' => 1, 'message' => ['9001' => ['title' => 'Mathura WH']],
    ])]);

    $client = Couriers::forCarrier('Shipway');

    expect($client?->ping())->toBeFalse()
        ->and($client?->pingFailure())->toContain('warehouse 6430')->toContain('9001 (Mathura WH)');
});

test('a refused login says where the License Key is', function () {
    Http::fake(['app.shipway.com/*' => Http::response(['success' => 0, 'error' => 'Unauthorized'], 401)]);

    $client = Couriers::forCarrier('Shipway');

    expect($client?->ping())->toBeFalse()
        ->and($client?->pingFailure())->toContain('License Key');
});

test('serviceability asks once for prepaid and once for cash', function () {
    Http::fake(function ($request) {
        return $request['payment_type'] === 'P'
            ? Http::response(['success' => 1, 'message' => [['carrier_id' => '345', 'name' => 'Xpressbees']]])
            : Http::response(['success' => 1, 'message' => []]);
    });

    expect(Couriers::forCarrier('Shipway')?->serviceability('600090'))
        ->toBe(['serviceable' => true, 'cod' => false, 'prepaid' => true, 'pickup' => true]);
});

test('tracking turns their codes and history into ours', function () {
    Http::fake(['app.shipway.com/api/tracking*' => Http::response([[
        'awb' => 'SW1',
        'tracking_details' => [
            'shipment_status' => 'OOD',
            'shipment_details' => [['current_status' => 'Out for Delivery']],
            'tracking_history' => [
                ['status' => 'Picked up', 'location' => 'Mathura', 'timestamp' => '2026-12-17 10:00:00', 'remarks' => ''],
                ['status' => 'Out for Delivery', 'location' => 'Chennai', 'timestamp' => '2026-12-18 09:00:00', 'remarks' => ''],
            ],
        ],
    ]])]);

    $tracked = Couriers::forCarrier('Shipway')?->track('SW1');

    expect($tracked['status'])->toBe('out_for_delivery')
        ->and($tracked['raw_status'])->toBe('Out for Delivery')
        ->and($tracked['location'])->toBe('Chennai')
        ->and($tracked['scans'])->toHaveCount(2);
});

test('pickup manifests the orders behind the waybills', function () {
    $order = shipwayOrder(['tracking_number' => 'SW-M1']);

    Http::fake(['app.shipway.com/api/Createmanifest/' => Http::response([
        'status' => true, 'message' => 'Manifest created successfully.', 'manifest ids' => '685798', 'error_response' => [],
    ])]);

    $result = Couriers::forCarrier('Shipway')?->schedulePickup(['SW-M1']);

    expect($result['scheduled'])->toBeTrue()->and($result['reference'])->toBe('685798');

    Http::assertSent(fn ($request) => $request['order_ids'] === [$order->number]);
});

test('cancel calls off the parcel, then the order behind it', function () {
    Http::fake([
        'app.shipway.com/api/Cancel/' => Http::response(['error' => false, 'success' => true, 'shipment_success_tracking_numbers' => 'SW1', 'shipment_failed_tracking_numbers' => '', 'invalid_tracking_numbers' => '']),
        'app.shipway.com/api/Cancelorders/' => Http::response([['order_id' => 'x', 'error' => false, 'success' => true]]),
    ]);
    $order = Order::factory()->create(['carrier' => 'Shipway', 'tracking_number' => 'SW1']);

    expect(Couriers::forCarrier('Shipway')?->cancel('SW1'))->toBeTrue();
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/Cancel/') && $r['awb_number'] === ['SW1']);
    Http::assertSent(fn ($r) => str_ends_with($r->url(), '/Cancelorders/') && $r['order_ids'] === [$order->number]);
});

test('a parcel Shipway will not cancel is not called cancelled', function (array $answer) {
    Http::fake(['app.shipway.com/api/Cancel/' => Http::response($answer)]);

    expect(Couriers::forCarrier('Shipway')?->cancel('SW1'))->toBeFalse();
    Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/Cancelorders/'));
})->with([
    'refused outright' => [['error' => true, 'success' => false, 'message' => 'In transit']],
    'named among the failures' => [['error' => false, 'success' => true, 'shipment_failed_tracking_numbers' => 'SW0, SW1']],
    'not known to them' => [['error' => false, 'success' => true, 'invalid_tracking_numbers' => 'SW1']],
]);

test('saving Cancelled again retries a courier that refused, and only then', function () {
    Http::fake([
        'app.shipway.com/api/Cancel/' => Http::sequence()->push(['success' => false])->push(['success' => true, 'shipment_success_tracking_numbers' => 'SW1']),
        'app.shipway.com/api/Cancelorders/' => Http::response([['success' => true]]),
    ]);
    $order = Order::factory()->create(['status' => 'shipped', 'carrier' => 'Shipway', 'tracking_number' => 'SW1', 'shipment_status' => 'booked']);
    $this->actingAs(User::factory()->create(['role' => 'admin']));
    $save = fn () => $this->patch("/admin/orders/{$order->id}/status", ['status' => 'cancelled'])->assertSessionHasNoErrors();

    $save();
    expect($order->fresh()->shipment_status)->toBe('booked');
    $save();
    expect($order->fresh()->shipment_status)->toBe('cancelled');
    $save();
    Http::assertSentCount(3);
});

test('a Shipway push with the URL secret moves the parcel', function () {
    config(['services.shipway.webhook_token' => 'sw-hook-secret']);

    $order = shipwayOrder(['status' => 'shipped', 'tracking_number' => 'SW-PUSH', 'shipped_at' => now()->subDay()]);

    $this->postJson(route('api.webhooks.couriers.shipway', ['token' => 'sw-hook-secret']), [
        'awbno' => 'SW-PUSH',
        'current_status' => 'DEL',
        'scans_current_status' => 'Delivered to consignee',
        'status_time' => '2026-12-18 15:00:00',
        'api_input' => [
            'awbno' => 'SW-PUSH',
            'scans' => [
                '0' => ['location' => 'Chennai', 'time' => '2026-12-18 15:00:00', 'status' => 'Delivered to consignee'],
                '1' => ['location' => 'Chennai', 'time' => '2026-12-18 09:00:00', 'status' => 'Out for delivery'],
            ],
        ],
    ])->assertOk();

    expect($order->fresh()->shipment_status)->toBe('delivered');
});

test('a Shipway push without the secret is refused', function () {
    config(['services.shipway.webhook_token' => 'sw-hook-secret']);

    $order = shipwayOrder(['status' => 'shipped', 'tracking_number' => 'SW-PUSH']);

    $this->postJson(route('api.webhooks.couriers.shipway', ['token' => 'wrong']), ['awbno' => 'SW-PUSH', 'current_status' => 'DEL'])
        ->assertUnauthorized();

    expect($order->fresh()->shipment_status)->toBeNull();
});
