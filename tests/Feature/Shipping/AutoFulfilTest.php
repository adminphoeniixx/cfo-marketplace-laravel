<?php

use App\Actions\Shipping\AutoCouriers;
use App\Actions\Shipping\AutoFulfil;
use App\Models\DeliveryPartner;
use App\Models\Order;
use App\Models\Setting;
use App\Models\User;
use App\Models\Vendor;
use App\Notifications\CourierNotBooked;
use Illuminate\Support\Facades\Http;

/*
| Nobody presses anything here and every booking is a real parcel, so most of
| this is about the orders that must be left alone.
*/

beforeEach(function () {
    Http::preventStrayRequests();
    DeliveryPartner::where('name', 'Shipway')->delete();
    $this->shipway = DeliveryPartner::create([
        'name' => 'Shipway', 'code' => 'shipway', 'driver' => 'shipway', 'is_active' => true,
        'credentials' => ['email' => 'ops@example.com', 'license_key' => 'k', 'warehouse_id' => '6430'],
    ]);
    Setting::put(AutoCouriers::DEFAULT, (string) $this->shipway->id);
    Setting::put(AutoFulfil::SINCE, now()->subDay()->toDateTimeString());

    $this->order = Order::factory()->create([
        'status' => 'processing', 'payment_status' => 'paid', 'fulfillment_status' => 'unfulfilled',
        'payment_method' => 'UPI', 'transaction_id' => 'pay_1', 'wallet_amount' => 0,
        'carrier' => null, 'tracking_number' => null, 'shipped_at' => null,
        'placed_at' => now()->subHour(), 'paid_at' => now()->subHour(),
        'shipping_address' => [
            'first_name' => 'Priya', 'address_line1' => '42 Beach Road', 'city' => 'Chennai',
            'state' => 'Tamil Nadu', 'postcode' => '600090', 'phone' => '9876543210',
        ],
    ]);
    $this->order->items()->create([
        'vendor_id' => Vendor::factory()->create(['status' => 'approved'])->id, 'name' => 'Silk saree',
        'sku' => 'SKU-1', 'unit_price' => 1000, 'quantity' => 2, 'total' => 2000,
    ]);
    $this->order->recordEvent('status', 'Order placed', null, ['source' => 'customer-api']);

    $this->shipwaySays = fn (mixed $booking) => Http::fake([
        'app.shipway.com/api/pincodeserviceable*' => Http::response(['success' => 1, 'message' => [['carrier_id' => 1]]]),
        'app.shipway.com/api/v2orders' => $booking,
        'app.shipway.com/api/getorders*' => Http::response(['success' => 0, 'message' => []]),
    ]);
    $this->accepts = fn () => ($this->shipwaySays)(Http::response(['success' => true, 'awb_response' => ['success' => true, 'AWB' => 'SW1']], 201));
    $this->bookings = fn () => Http::recorded(fn ($request) => str_contains($request->url(), 'v2orders'))->count();
});

test('a paid order is booked and marked shipped, once', function () {
    ($this->accepts)();

    $this->artisan('orders:auto-fulfil')->assertSuccessful();
    $this->artisan('orders:auto-fulfil')->assertSuccessful();

    expect($this->order->fresh())
        ->tracking_number->toBe('SW1')->carrier->toBe('Shipway')
        ->status->toBe('shipped')->fulfillment_status->toBe('fulfilled')->shipped_at->not->toBeNull();
    expect($this->order->items()->first()->quantity_fulfilled)->toBe(2);
    expect(($this->bookings)())->toBe(1);
    expect(Order::awaitingPickup('Shipway')->count())->toBe(1);
});

test('cash on delivery needs no payment first', function () {
    ($this->accepts)();
    $this->order->update(['payment_method' => 'Cash on Delivery', 'payment_status' => 'pending', 'transaction_id' => null, 'paid_at' => null]);

    $this->artisan('orders:auto-fulfil');

    expect($this->order->fresh()->status)->toBe('shipped');
});

test('a failed booking leaves the order unfulfilled, tells admin and is not retried', function (Closure $answer) {
    ($this->shipwaySays)($answer());
    $admin = User::factory()->create(['role' => 'admin', 'is_active' => true]);

    $this->artisan('orders:auto-fulfil');
    $this->artisan('orders:auto-fulfil');

    expect($this->order->fresh())->status->toBe('processing')->fulfillment_status->toBe('unfulfilled')->tracking_number->toBeNull();
    expect(($this->bookings)())->toBe(1);
    expect($admin->notifications()->where('type', CourierNotBooked::class)->count())->toBe(1);
})->with([
    'refused' => [fn () => Http::response(['success' => false, 'message' => 'No balance'])],
    'no answer' => [fn () => Http::response('oops', 502)],
]);

test('it leaves these alone', function (Closure $given) {
    ($this->accepts)();
    $given->call($this);

    $this->artisan('orders:auto-fulfil')->assertSuccessful();

    expect(($this->bookings)())->toBe(0);
})->with([
    'switched off' => [fn () => Setting::put(AutoFulfil::SINCE, '')],
    'no default courier' => [fn () => Setting::put(AutoCouriers::DEFAULT, '')],
    'older than the switch' => [fn () => $this->order->update(['placed_at' => now()->subDays(2)])],
    'just placed' => [fn () => $this->order->update(['placed_at' => now()->subMinutes(5)])],
    'just paid' => [fn () => $this->order->update(['paid_at' => now()->subMinutes(5)])],
    'unpaid' => [fn () => $this->order->update(['status' => 'pending', 'payment_status' => 'pending'])],
    'paid with nothing collected' => [fn () => $this->order->update(['transaction_id' => null])],
    'raised by hand' => [fn () => $this->order->events()->delete()],
    'demo account' => [fn () => $this->order->update(['email' => 'demo.team@callfororders.in'])],
    'cancelled' => [fn () => $this->order->update(['status' => 'cancelled'])],
    'cancellation waiting' => [fn () => $this->order->cancellations()->create(['number' => 'CAN-1', 'status' => 'pending', 'customer_id' => $this->order->customer_id, 'reason' => 'x'])],
]);

test('admin switches it on, and saving again does not move the date', function () {
    $this->actingAs(User::factory()->create(['role' => 'admin']));
    Setting::put(AutoFulfil::SINCE, '');
    $save = fn (array $data) => $this->put('/admin/settings/automatic-couriers', $data)->assertSessionHasNoErrors();

    $save(['default' => $this->shipway->id, 'fulfil' => true]);
    $since = Setting::read(AutoFulfil::SINCE);
    expect($since)->not->toBeEmpty();

    $this->travel(1)->hours();
    $save(['default' => $this->shipway->id, 'fulfil' => true]);
    expect(Setting::read(AutoFulfil::SINCE))->toBe($since);

    $save(['default' => '', 'fulfil' => true]);
    expect(AutoFulfil::isOn())->toBeFalse();
});
