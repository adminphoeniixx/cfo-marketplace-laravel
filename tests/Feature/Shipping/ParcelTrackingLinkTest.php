<?php

use App\Actions\Shipping\BookShipment;
use App\Models\DeliveryPartner;
use App\Models\Order;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;

/*
| Shipway hands each parcel to a courier of its own, so the tracking link is
| the parcel's: changing the courier must not break the links already sent.
*/

beforeEach(function () {
    Http::preventStrayRequests();
    DeliveryPartner::where('name', 'Shipway')->delete();

    $this->book = function (string $id, bool $namesFail = false): Order {
        DeliveryPartner::updateOrCreate(['name' => 'Shipway'], [
            'code' => 'shipway', 'driver' => 'shipway', 'is_active' => true, 'tracking_url' => null,
            'credentials' => ['email' => 'ops@example.com', 'license_key' => 'k', 'warehouse_id' => '6430', 'carrier_id' => $id],
        ]);
        Http::swap(new Factory);
        Http::fake([
            'app.shipway.com/api/v2orders' => Http::response([
                'success' => true, 'awb_response' => ['success' => true, 'AWB' => "AWB-{$id}", 'carrier_id' => $id],
            ], 201),
            'app.shipway.com/api/getcarrier' => $namesFail ? Http::failedConnection() : Http::response(['success' => 1, 'message' => [
                ['id' => '1', 'name' => 'Delhivery Surface (0.250 kg)'], ['id' => '2', 'name' => 'Amazon Surface'],
                ['id' => '3', 'name' => 'Bluedart Air'], ['id' => '4', 'name' => 'Someone New'],
            ]]),
        ]);
        $order = Order::factory()->create(['status' => 'processing', 'carrier' => 'Shipway', 'tracking_number' => null]);
        app(BookShipment::class)->handle($order);

        return $order->fresh();
    };
});

test('the link is the one of the courier carrying the parcel', function (string $id, ?string $link) {
    expect(($this->book)($id)->trackingUrl())->toBe($link);
})->with([
    'a partner here' => ['1', 'https://www.delhivery.com/track/package/AWB-1'],
    'not a partner here' => ['2', 'https://track.amazon.in/tracking/AWB-2'],
    'spelt differently' => ['3', 'https://www.bluedart.com/tracking?trackFor=0&trackNo=AWB-3'],
    'unknown: no link beats a wrong one' => ['4', null],
]);

test('changing the courier leaves earlier parcels their own link', function () {
    $first = ($this->book)('1');
    $second = ($this->book)('2');

    expect($first->fresh()->trackingUrl())->toContain('delhivery.com');
    expect($second->trackingUrl())->toContain('track.amazon.in');
});

test('a booking stands when the courier names cannot be read', function () {
    $order = ($this->book)('1', true);

    expect($order->tracking_number)->toBe('AWB-1');
    expect($order->trackingUrl())->toBeNull();
});

test('a waybill changed by hand drops the old parcel link', function () {
    $order = ($this->book)('1');
    $order->update(['carrier' => 'DTDC', 'tracking_number' => 'D-9']);

    expect($order->fresh()->trackingUrl())->toBe('https://www.dtdc.in/tracking.asp?strCnno=D-9');
});

test('an order holding the courier code still finds its link', function () {
    $order = Order::factory()->create(['carrier' => 'delhivery', 'tracking_number' => 'D-1']);

    expect($order->trackingUrl())->toBe('https://www.delhivery.com/track/package/D-1');
});
