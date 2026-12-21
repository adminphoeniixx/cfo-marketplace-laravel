<?php

use App\Actions\Shipping\AutoCouriers;
use App\Models\DeliveryPartner;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

/*
| "Packed" is enough: the default courier books the parcel, and the backup
| takes it when the default says no. Every booking is a real van and real
| money, so most of what follows is about when *not* to make one.
*/

beforeEach(function () {
    Http::preventStrayRequests();
    DeliveryPartner::whereIn('name', ['Shipway', 'Shadowfax'])->delete();

    $this->shipway = DeliveryPartner::create([
        'name' => 'Shipway', 'code' => 'shipway', 'driver' => 'shipway', 'is_active' => true,
        'credentials' => ['email' => 'ops@example.com', 'license_key' => 'k', 'warehouse_id' => '6430'],
    ]);
    $this->shadowfax = DeliveryPartner::create([
        'name' => 'Shadowfax', 'code' => 'shadowfax', 'driver' => 'shadowfax', 'is_active' => true,
        'credentials' => [
            'token' => 't', 'pickup_name' => 'Hub', 'pickup_phone' => '9876543210',
            'pickup_address' => 'Shed 7', 'pickup_city' => 'Surat', 'pickup_pincode' => '395006',
        ],
    ]);
    Setting::put(AutoCouriers::DEFAULT, (string) $this->shipway->id);
    Setting::put(AutoCouriers::BACKUP, (string) $this->shadowfax->id);

    $this->store = Vendor::factory()->create(['status' => 'approved']);
    $this->seller = User::factory()->create([
        'role' => 'vendor', 'vendor_id' => $this->store->id, 'is_active' => true, 'email_verified_at' => now(),
    ]);
    $this->order = Order::factory()->create([
        'status' => 'processing', 'payment_status' => 'paid', 'fulfillment_status' => 'unfulfilled',
        'carrier' => null, 'tracking_number' => null,
        'shipping_address' => [
            'first_name' => 'Priya', 'address_line1' => '42 Beach Road', 'city' => 'Chennai',
            'state' => 'Tamil Nadu', 'postcode' => '600090', 'phone' => '9876543210',
        ],
    ]);
    $this->line = fn (Vendor $store) => $this->order->items()->create([
        'vendor_id' => $store->id, 'name' => 'Silk saree', 'sku' => 'SKU-'.$store->id,
        'unit_price' => 1000, 'quantity' => 1, 'total' => 1000,
    ]);
    $this->item = ($this->line)($this->store);

    $this->pack = fn (array $data = []) => $this->actingAs($this->seller)
        ->post("/seller/orders/{$this->order->id}/fulfill", [
            'items' => [['id' => $this->item->id, 'quantity' => 1]], ...$data,
        ])->assertSessionHasNoErrors()->assertRedirect();
});

/** @param array<string, mixed> $overrides */
function couriersAnswer(array $overrides = []): void
{
    Http::fake([
        'app.shipway.com/api/pincodeserviceable*' => Http::response(['success' => 1, 'message' => [['carrier_id' => 1]]]),
        'app.shipway.com/api/v2orders' => Http::response([
            'success' => true, 'awb_response' => ['success' => true, 'AWB' => 'SW1'],
        ], 201),
        'app.shipway.com/api/getorders*' => Http::response(['success' => 0, 'message' => []]),
        'dale.shadowfax.in/api/v1/clients/serviceability*' => Http::response([['code' => 600090, 'services' => ['Regular']]]),
        'dale.shadowfax.in/api/v3/clients/orders/' => Http::response(['message' => 'Success', 'data' => ['awb_number' => 'SF1']]),
        ...$overrides,
    ]);
}

function booked(string $host): int
{
    return Http::recorded(fn ($request) => $request->method() === 'POST' && str_contains($request->url(), $host))->count();
}

test('packing an order books the default courier', function () {
    couriersAnswer();

    ($this->pack)();

    expect($this->order->fresh())->carrier->toBe('Shipway')->tracking_number->toBe('SW1')->status->toBe('shipped');
    expect(booked('shadowfax'))->toBe(0);
});

test('packing it again does not book a second parcel', function () {
    couriersAnswer();

    ($this->pack)();
    ($this->pack)();

    expect(booked('shipway'))->toBe(1);
});

test('the backup takes a pincode the default does not serve', function () {
    couriersAnswer(['app.shipway.com/api/pincodeserviceable*' => Http::response(['success' => 0, 'message' => []])]);

    ($this->pack)();

    expect($this->order->fresh())->carrier->toBe('Shadowfax')->tracking_number->toBe('SF1');
    expect(booked('shipway'))->toBe(0);
});

test('the backup takes a parcel the default refuses', function () {
    couriersAnswer(['app.shipway.com/api/v2orders' => Http::response(['success' => false, 'message' => 'No balance'])]);

    ($this->pack)();

    expect($this->order->fresh())->carrier->toBe('Shadowfax')->tracking_number->toBe('SF1');
    expect($this->order->events()->pluck('title'))->toContain('Could not book with Shipway');
});

test('a courier that does not answer is never followed by the backup', function (Closure $answer) {
    couriersAnswer(['app.shipway.com/api/v2orders' => $answer()]);

    ($this->pack)();

    expect($this->order->fresh())->carrier->toBe('Shipway')->tracking_number->toBeNull();
    expect(booked('shadowfax'))->toBe(0);
    expect(session()->all())->toHaveKey('error');
})->with([
    'timeout' => [fn () => fn () => Http::failedConnection()],
    'server error' => [fn () => fn () => Http::response('oops', 502)],
]);

test('when both refuse the order keeps no courier, so a retry starts over', function () {
    couriersAnswer([
        'app.shipway.com/api/pincodeserviceable*' => Http::response(['success' => 0, 'message' => []]),
        'dale.shadowfax.in/api/v1/clients/serviceability*' => Http::response([]),
    ]);

    ($this->pack)();

    expect($this->order->fresh())->carrier->toBeNull()->tracking_number->toBeNull()->fulfillment_status->toBe('fulfilled');
    expect(session()->all())->toHaveKey('error');
});

test('nothing is booked when it should not be', function (Closure $given, array $data) {
    couriersAnswer();
    $given->call($this);

    ($this->pack)($data);

    expect(booked('shipway') + booked('shadowfax'))->toBe(0);
})->with([
    'sending it myself' => [fn () => null, ['book_courier' => false]],
    'sending it myself, courier named' => [fn () => null, ['book_courier' => false, 'carrier' => 'Shipway']],
    'a typed waybill' => [fn () => null, ['tracking_number' => 'HAND-1']],
    'pending order' => [fn () => $this->order->update(['status' => 'pending']), []],
    'automatic booking off' => [fn () => Setting::put(AutoCouriers::DEFAULT, '') ?? Setting::put(AutoCouriers::BACKUP, ''), []],
    'already being booked' => [fn () => Cache::lock("book-shipment:{$this->order->id}", 60)->get(), []],
]);

test('a shared basket is booked once, when the last seller has packed', function () {
    couriersAnswer();
    $other = Vendor::factory()->create(['status' => 'approved']);
    $theirs = ($this->line)($other);

    ($this->pack)();
    expect(booked('shipway'))->toBe(0);

    $theirs->update(['quantity_fulfilled' => 1, 'fulfillment_status' => 'fulfilled']);
    ($this->pack)();
    expect(booked('shipway'))->toBe(1);
});

test('the seller API says what happened to the booking', function () {
    couriersAnswer();
    Sanctum::actingAs($this->seller, ['*']);

    $this->postJson("/api/seller/orders/{$this->order->id}/fulfill", ['items' => [['id' => $this->item->id, 'quantity' => 1]]])
        ->assertOk()
        ->assertJsonPath('data.tracking_number', 'SW1')
        ->assertJsonPath('booking.level', 'success');
});

test('admin sets the couriers, and only ones that can book', function () {
    $this->actingAs(User::factory()->create(['role' => 'admin']));
    $url = '/admin/settings/automatic-couriers';

    $this->put($url, ['default' => $this->shadowfax->id, 'backup' => $this->shipway->id])->assertSessionHasNoErrors();
    expect(AutoCouriers::names())->toBe(['Shadowfax', 'Shipway']);

    $this->put($url, ['default' => DeliveryPartner::where('name', 'DTDC')->value('id')])->assertSessionHasErrors('default');
    $this->put($url, ['default' => $this->shipway->id, 'backup' => $this->shipway->id])->assertSessionHasErrors('backup');
    $this->put($url, ['default' => '', 'backup' => ''])->assertSessionHasNoErrors();
    expect(AutoCouriers::names())->toBe([]);
});
