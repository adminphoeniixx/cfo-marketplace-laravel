<?php

use App\Models\DeliveryPartner;
use App\Models\Order;
use App\Models\User;
use App\Models\Vendor;
use App\Services\Couriers\Couriers;
use Illuminate\Support\Facades\Http;

/*
| Fulfilling from the admin panel books the courier, exactly as it does when
| the seller fulfils. It used to mark the order shipped and book nothing.
*/

beforeEach(function () {
    Http::preventStrayRequests();
    DeliveryPartner::where('name', 'Shipway')->delete();

    DeliveryPartner::create([
        'name' => 'Shipway',
        'code' => 'shipway',
        'driver' => 'shipway',
        'credentials' => ['email' => 'ops@example.com', 'license_key' => 'sw-key', 'warehouse_id' => '6430'],
        'is_active' => true,
    ]);

    $this->order = Order::factory()->create([
        'status' => 'processing', 'payment_status' => 'paid',
        'fulfillment_status' => 'unfulfilled', 'carrier' => null, 'tracking_number' => null,
        'shipping_address' => [
            'first_name' => 'Priya', 'address_line1' => '42 Beach Road', 'city' => 'Chennai',
            'state' => 'Tamil Nadu', 'postcode' => '600090', 'phone' => '9876543210',
        ],
    ]);
    $this->item = $this->order->items()->create([
        'vendor_id' => Vendor::factory()->create(['status' => 'approved'])->id,
        'name' => 'Silk saree', 'sku' => 'SKU-1', 'unit_price' => 1000, 'quantity' => 1, 'total' => 1000,
    ]);

    $this->fulfil = fn (array $data = [], int $quantity = 1) => $this
        ->actingAs(User::factory()->create(['role' => 'admin']))
        ->post("/admin/orders/{$this->order->id}/fulfill", [
            'items' => [['id' => $this->item->id, 'quantity' => $quantity]],
            'carrier' => 'Shipway',
            ...$data,
        ])
        ->assertSessionHasNoErrors()
        ->assertRedirect();
});

test('fulfilling from the admin panel books the courier once', function () {
    Http::fake(['app.shipway.com/api/v2orders' => Http::response([
        'success' => true, 'awb_response' => ['success' => true, 'AWB' => 'SW123'],
    ], 201)]);

    ($this->fulfil)();
    ($this->fulfil)();

    expect($this->order->fresh())->tracking_number->toBe('SW123')->status->toBe('shipped');
    Http::assertSentCount(1);
});

test('a refusal keeps the fulfilment and tells the admin', function () {
    Http::fake(['app.shipway.com/*' => Http::response(['success' => false, 'message' => 'No balance'])]);

    ($this->fulfil)();

    expect($this->order->fresh())->tracking_number->toBeNull()->fulfillment_status->toBe('fulfilled');
    expect(session()->all())->toHaveKey('error');
    expect($this->order->events()->where('type', 'shipment')->exists())->toBeTrue();
});

test('a typed waybill or nothing packed books nothing', function (array $data, int $quantity) {
    Http::fake();

    ($this->fulfil)($data, $quantity);

    Http::assertNothingSent();
})->with([
    'typed waybill' => [['tracking_number' => 'HAND-1'], 1],
    'nothing packed' => [[], 0],
]);

test('a partner that cannot book warns that no parcel was booked', function () {
    Http::fake();
    DeliveryPartner::where('name', 'Shipway')->update(['driver' => null]);

    ($this->fulfil)();

    expect(session()->all())->toHaveKey('warning');
    Http::assertNothingSent();
});

test('a parcel fulfilled here is in the next pickup, and only once', function () {
    Http::fake([
        'app.shipway.com/api/v2orders' => Http::response([
            'success' => true, 'awb_response' => ['success' => true, 'AWB' => 'SW123'],
        ], 201),
        'app.shipway.com/api/Createmanifest/' => Http::response(['status' => true, 'manifest ids' => 'M-1']),
    ]);

    ($this->fulfil)();
    expect($this->order->fresh()->shipped_at)->not->toBeNull();

    $this->artisan('shipments:pickup')->assertSuccessful();
    $this->artisan('shipments:pickup')->assertSuccessful();

    expect($this->order->fresh()->pickup_scheduled_at)->not->toBeNull();
    Http::assertSentCount(2);
});

test('a shipped order whose waybill was typed by hand is not collected', function () {
    Http::fake();
    $this->order->update(['carrier' => 'Shipway', 'tracking_number' => 'HAND-1', 'status' => 'shipped', 'shipped_at' => now()]);

    $this->artisan('shipments:pickup')->assertSuccessful();

    Http::assertNothingSent();
});

test('an unscanned parcel stays booked however Shipway words it', function (string $code, array $history, string $expected) {
    Http::fake(['app.shipway.com/api/tracking*' => Http::response([[
        'awb' => 'SW123',
        'tracking_details' => ['shipment_status' => $code, 'tracking_history' => $history],
    ]])]);

    $courier = Couriers::forCarrier('Shipway');

    expect($courier->track('SW123')['status'])->toBe($expected);
})->with([
    'INT, no scans' => ['INT', [], 'booked'],
    'unknown, no scans' => ['XYZ', [], 'booked'],
    'picked up' => ['PKP', [], 'in_transit'],
    'INT with a scan' => ['INT', [['status' => 'In Transit', 'timestamp' => '2026-12-21 10:00:00']], 'in_transit'],
]);
