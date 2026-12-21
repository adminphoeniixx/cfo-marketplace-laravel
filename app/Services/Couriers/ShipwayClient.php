<?php

namespace App\Services\Couriers;

use App\Models\DeliveryPartner;
use App\Models\Order;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Shipway, an aggregator: one account books with whichever of its couriers
 * (Delhivery, Xpressbees, Ekart…) it recommends, or the one named here.
 *
 * Documented at apidocs.shipway.com. What sets it apart, all handled here:
 *
 * - **Basic auth**: the Shipway login email and the License Key from
 *   Shipway → Profile → Manage profile. No token to fetch or refresh.
 * - **Booking and waybill in one call.** "Push order with label generation"
 *   creates the order, assigns an AWB and hands back the label's link in the
 *   same answer. The link is never offered again, so it is kept for `label()`.
 * - **Pickup is a manifest**, made from *order ids*, not waybills.
 * - **Cancelling takes two calls**, one for the parcel and one for the order
 *   it leaves behind.
 */
class ShipwayClient implements CourierClient, ExplainsPing, LinksItsParcels
{
    public const BASE_URL = 'https://app.shipway.com/api';

    /**
     * Their shipment status codes, in this marketplace's words.
     *
     * Public because the webhook needs it without credentials. The R-codes
     * are customer returns (reverse pickups), which this marketplace does not
     * book through Shipway, so they are left to the default.
     */
    public const STATUS_MAP = [
        'SCH' => 'booked',
        'NFI' => 'booked',
        'RSCH' => 'booked',
        'PKP' => 'in_transit',
        'INT' => 'in_transit',
        'OOD' => 'out_for_delivery',
        'OFD' => 'out_for_delivery',
        'DEL' => 'delivered',
        'UND' => 'undelivered',
        'ONH' => 'undelivered',
        'PKF' => 'undelivered',
        'RTO' => 'returning',
        'RTD' => 'returned',
        'CAN' => 'cancelled',
        'PCAN' => 'cancelled',
        'LOST' => 'lost',
    ];

    /**
     * Tracking pages of couriers Shipway uses that are not delivery partners
     * here. The rest come from the partners' own links.
     */
    private const TRACKING_PAGES = [
        'Amazon' => 'https://track.amazon.in/tracking/{tracking}',
    ];

    /** The courier Shipway said it gave the last booking to. */
    private ?string $bookedWith = null;

    /** Why the last ping failed, for the panel. Null after a good one. */
    private ?string $pingFailure = null;

    /**
     * @param  string|null  $carrierId  A Shipway carrier id; null lets Shipway pick.
     */
    public function __construct(
        private readonly string $email,
        private readonly string $licenseKey,
        private readonly string $warehouseId,
        private readonly ?string $returnWarehouseId = null,
        private readonly ?string $carrierId = null,
        private readonly string $baseUrl = self::BASE_URL,
        private readonly int $connectTimeout = 5,
        private readonly int $timeout = 30,
    ) {}

    /** Their code for a parcel's state, in ours. Unknown codes are still moving. */
    public static function normalise(string $code): string
    {
        return self::STATUS_MAP[mb_strtoupper(trim($code))] ?? 'in_transit';
    }

    /**
     * List the warehouses: a GET that changes nothing, refuses a bad login,
     * and proves the warehouse id typed into the panel is one of theirs.
     */
    public function ping(): bool
    {
        $this->pingFailure = null;

        try {
            $response = $this->request()->get('/getwarehouses');
        } catch (ConnectionException $e) {
            $this->pingFailure = 'Could not reach Shipway: '.$e->getMessage();

            return false;
        }

        if (in_array($response->status(), [401, 403], true)) {
            $this->pingFailure = "Shipway rejected the email and License Key (HTTP {$response->status()}). Use the Shipway login email, and the License Key from Shipway → Profile → Manage profile.";

            return false;
        }

        if (! $this->ok($response)) {
            $this->pingFailure = 'Shipway answered HTTP '.$response->status().$this->detail($response).'.';

            return false;
        }

        $warehouses = (array) $response->json('message');

        if (! array_key_exists($this->warehouseId, $warehouses)) {
            $known = collect($warehouses)
                ->map(fn ($w, $id) => $id.' ('.mb_substr((string) (is_array($w) ? ($w['title'] ?? '') : ''), 0, 30).')')
                ->take(5)
                ->implode(', ');

            $this->pingFailure = "Login works, but warehouse {$this->warehouseId} is not in this Shipway account. Yours: ".($known ?: 'none').'.';

            return false;
        }

        return $this->courierIsTheirs();
    }

    /**
     * Shipway will not make a label without a courier ("carrier_id does not
     * exist"), so Test insists on one of the account's own, and names them.
     */
    private function courierIsTheirs(): bool
    {
        try {
            $response = $this->request()->get('/getcarrier');
        } catch (ConnectionException $e) {
            $this->pingFailure = 'Could not reach Shipway: '.$e->getMessage();

            return false;
        }

        $carriers = collect((array) $response->json('message'))->filter(fn ($c) => is_array($c) && isset($c['id']));
        $known = $carriers->map(fn ($c) => $c['id'].' ('.mb_substr((string) ($c['name'] ?? ''), 0, 30).')')->take(6)->implode(', ');

        if ($this->carrierId === null) {
            $this->pingFailure = 'Login and warehouse work, but Shipway needs a Courier ID to make a label. Yours: '.($known ?: 'none').'.';

            return false;
        }

        if ($carriers->isNotEmpty() && ! $carriers->contains(fn ($c) => (string) $c['id'] === $this->carrierId)) {
            $this->pingFailure = "Courier {$this->carrierId} is not on this Shipway account. Yours: {$known}.";

            return false;
        }

        return true;
    }

    public function pingFailure(): ?string
    {
        return $this->pingFailure;
    }

    /**
     * Whether any of the account's couriers delivers to a pincode, asked once
     * per payment type because that is how their API splits it.
     *
     * @return array{serviceable: bool, cod: bool, prepaid: bool, pickup: bool}|null
     */
    public function serviceability(string $pincode): ?array
    {
        $served = [];

        foreach (['P' => 'prepaid', 'C' => 'cod'] as $type => $key) {
            try {
                $response = $this->request()->get('/pincodeserviceable', [
                    'pincode' => $pincode,
                    'payment_type' => $type,
                ]);
            } catch (ConnectionException $e) {
                Log::warning('Shipway unreachable for a serviceability check.', [
                    'pincode' => $pincode, 'error' => $e->getMessage(),
                ]);

                return null;
            }

            if ($response->failed()) {
                return null;
            }

            $served[$key] = (int) $response->json('success') === 1
                && is_array($response->json('message'))
                && $response->json('message') !== [];
        }

        $any = $served['prepaid'] || $served['cod'];

        return ['serviceable' => $any, 'cod' => $served['cod'], 'prepaid' => $served['prepaid'], 'pickup' => $any];
    }

    /**
     * Book one order and hand back its waybill.
     *
     * @param  array<string, mixed>  $overrides  Weight in grams, dimensions in cm.
     *
     * @throws RuntimeException When Shipway refuses or cannot be reached.
     */
    public function createShipment(Order $order, array $overrides = []): string
    {
        $address = (array) $order->shipping_address;
        $isCod = $order->isPayOnDelivery() && $order->payment_status !== 'paid';
        $phone = $this->phone((string) ($address['phone'] ?? $order->phone ?? ''));

        $line = [
            'firstname' => mb_substr((string) ($address['first_name'] ?? 'Customer'), 0, 60),
            'lastname' => mb_substr((string) ($address['last_name'] ?? ''), 0, 60),
            'address' => (string) ($address['address_line1'] ?? ''),
            'address2' => (string) ($address['address_line2'] ?? ''),
            'city' => (string) ($address['city'] ?? ''),
            'state' => (string) ($address['state'] ?? ''),
            'country' => (string) ($address['country'] ?? 'India'),
            'phone' => $phone,
            'zipcode' => (string) ($address['postcode'] ?? ''),
        ];

        $payload = [
            'order_id' => $order->number,
            'warehouse_id' => $this->warehouseId,
            'return_warehouse_id' => $this->returnWarehouseId ?: $this->warehouseId,
            'products' => $order->items->map(fn ($item) => [
                'product' => (string) $item->name,
                'price' => (string) round((float) $item->unit_price, 2),
                'product_code' => mb_substr((string) ($item->sku ?: 'SKU-'.$item->id), 0, 100),
                'product_quantity' => (string) (int) $item->quantity,
                'discount' => '0',
            ])->values()->all(),
            // P prepaid, C cash. Taxes 0 tells Shipway the prices already
            // include tax, which ours do.
            'payment_type' => $isCod ? 'C' : 'P',
            'taxes' => '0',
            'order_total' => (string) round((float) $order->grand_total, 2),
            'email' => (string) ($order->email ?? ''),
            'order_weight' => (string) (float) ($overrides['weight'] ?? 500),
            'box_length' => (string) (int) ($overrides['length'] ?? 20),
            'box_breadth' => (string) (int) ($overrides['width'] ?? 15),
            'box_height' => (string) (int) ($overrides['height'] ?? 10),
            'order_date' => ($order->placed_at ?? $order->created_at ?? now())->format('Y-m-d H:i:s'),
        ];

        foreach (['billing', 'shipping'] as $side) {
            foreach ($line as $field => $value) {
                $payload["{$side}_{$field}"] = $value;
            }
        }

        if ($this->carrierId !== null) {
            $payload['carrier_id'] = (int) $this->carrierId;
        }

        try {
            $response = $this->request()->post('/v2orders', $payload);
        } catch (ConnectionException $e) {
            throw new CourierUnreachable('Shipway could not be reached: '.$e->getMessage());
        }

        $waybill = $response->json('awb_response.AWB');

        if ($response->successful() && $response->json('success') === true
            && $response->json('awb_response.success') === true
            && is_scalar($waybill) && (string) $waybill !== '') {
            $with = $response->json('awb_response.carrier_id');
            $this->bookedWith = is_scalar($with) && (string) $with !== '' ? (string) $with : null;

            $label = $response->json('awb_response.shipping_url');

            if (is_string($label) && $label !== '') {
                Cache::put(self::labelKey((string) $waybill), $label, now()->addDays(30));
            }

            return (string) $waybill;
        }

        /*
        | The same order pushed twice — a first attempt that timed out after
        | Shipway had already booked it — is refused. Ask Shipway what it
        | already holds for this order before calling that a failure.
        */
        $existing = $this->existingWaybill($order->number);

        if ($existing !== null) {
            return $existing;
        }

        $why = $this->reason($response);

        Log::error('Shipway refused a booking.', [
            'order' => $order->number,
            'status' => $response->status(),
            'why' => $why,
        ]);

        // A server error is not a no: the booking may have gone through.
        throw $response->serverError() ? new CourierUnreachable($why) : new RuntimeException($why);
    }

    /**
     * Where a parcel has got to.
     *
     * @return array{status: string, raw_status: string, location: string|null, updated_at: string|null, scans: list<array<string, mixed>>}|null
     */
    public function track(string $waybill): ?array
    {
        try {
            $response = $this->request()->get('/tracking', [
                'awb_numbers' => $waybill,
                'tracking_history' => 1,
            ]);
        } catch (ConnectionException $e) {
            Log::warning('Shipway unreachable while tracking.', [
                'waybill' => $waybill, 'error' => $e->getMessage(),
            ]);

            return null;
        }

        if ($response->failed() || ! is_array($response->json())) {
            return null;
        }

        $row = collect((array) $response->json())
            ->first(fn ($r) => is_array($r) && (string) ($r['awb'] ?? '') === $waybill);
        $details = is_array($row) ? (array) ($row['tracking_details'] ?? []) : [];
        $code = (string) ($details['shipment_status'] ?? '');

        if ($code === '') {
            return null;
        }

        $shipment = (array) (((array) ($details['shipment_details'] ?? []))[0] ?? []);
        $events = array_values(array_filter((array) ($details['tracking_history'] ?? []), 'is_array'));
        // The docs do not promise an order, so the newest is found, not assumed.
        $latest = collect($events)->sortByDesc(fn (array $e) => (string) ($e['timestamp'] ?? ''))->first() ?? [];

        $status = self::normalise($code);

        // A parcel nobody has scanned has not moved. Shipway answers INT, or a
        // code of its own, for one booked a minute ago; believing it tells the
        // shopper it is on the way and hides it from the pickup request.
        // PKP is left alone: that one says the courier has it.
        if ($status === 'in_transit' && $events === [] && mb_strtoupper(trim($code)) !== 'PKP') {
            $status = 'booked';
        }

        return [
            'status' => $status,
            'raw_status' => (string) ($shipment['current_status'] ?? $code),
            'location' => is_string($latest['location'] ?? null) ? $latest['location'] : null,
            'updated_at' => is_string($latest['timestamp'] ?? null) ? $latest['timestamp'] : null,
            'scans' => array_map(fn (array $event) => [
                'status' => $event['status'] ?? null,
                'instructions' => $event['remarks'] ?? null,
                'location' => $event['location'] ?? null,
                'at' => $event['timestamp'] ?? null,
            ], $events),
        ];
    }

    /**
     * The label link Shipway handed back at booking. They do not offer it
     * again through the API, so a parcel booked elsewhere has none here.
     */
    public function label(string $waybill): ?string
    {
        $url = Cache::get(self::labelKey($waybill));

        return is_string($url) && $url !== '' ? $url : null;
    }

    /**
     * Manifest the parcels, which is how Shipway hands them to the courier
     * for collection. Their manifest takes order ids, so the waybills are
     * turned back into the order numbers they were booked under.
     *
     * @param  list<string>  $waybills
     * @return array{scheduled: bool, reference: string|null, message: string|null}|null
     */
    public function schedulePickup(array $waybills, ?string $date = null): ?array
    {
        $orderIds = Order::query()
            ->whereIn('tracking_number', $waybills)
            ->pluck('number')
            ->map(fn ($n) => (string) $n)
            ->values()
            ->all();

        if ($orderIds === []) {
            return ['scheduled' => false, 'reference' => null, 'message' => 'None of these parcels is an order here.'];
        }

        try {
            $response = $this->request()->post('/Createmanifest/', ['order_ids' => $orderIds]);
        } catch (ConnectionException $e) {
            Log::warning('Shipway unreachable while manifesting.', ['error' => $e->getMessage()]);

            return null;
        }

        $ok = $response->successful() && $response->json('status') === true;
        $reference = $response->json('manifest ids');

        return [
            'scheduled' => $ok,
            'reference' => is_scalar($reference) && (string) $reference !== '' ? (string) $reference : null,
            'message' => $ok ? 'Manifested with Shipway.' : $this->reason($response),
        ];
    }

    /**
     * Call a booking off: first the parcel, then the order behind it.
     *
     * Cancelling the parcel only unassigns its courier, and Shipway keeps the
     * order as a new one that somebody could ship again. The second call closes
     * it, and failing there does not bring the parcel back, so it is logged.
     *
     * Their docs name the couriers they tell directly, and Delhivery is not on
     * that list: for the rest the parcel is cancelled on Shipway's side only.
     */
    public function cancel(string $waybill): bool
    {
        try {
            $response = $this->request()->post('/Cancel/', ['awb_number' => [$waybill]]);
        } catch (ConnectionException $e) {
            Log::warning('Shipway unreachable while cancelling.', ['waybill' => $waybill, 'error' => $e->getMessage()]);

            return false;
        }

        // One answer covers a list of parcels, so "success" is not enough: ours
        // may be the one it names as refused.
        $refused = [
            ...$this->numbers($response->json('shipment_failed_tracking_numbers')),
            ...$this->numbers($response->json('invalid_tracking_numbers')),
        ];

        if (! $this->ok($response) || in_array($waybill, $refused, true)) {
            Log::warning('Shipway would not cancel a parcel.', ['waybill' => $waybill, 'why' => $this->detail($response)]);

            return false;
        }

        $this->closeOrder($waybill);

        return true;
    }

    /** Cancel the Shipway order a cancelled parcel leaves behind. */
    private function closeOrder(string $waybill): void
    {
        $number = Order::query()->where('tracking_number', $waybill)->value('number');

        if (! is_string($number) || $number === '') {
            return;
        }

        try {
            $response = $this->request()->post('/Cancelorders/', ['order_ids' => [$number]]);
            $closed = $response->successful() && $response->json('0.success') === true;
            $why = $closed ? null : mb_substr($response->body(), 0, 200);
        } catch (ConnectionException $e) {
            $closed = false;
            $why = $e->getMessage();
        }

        if (! $closed) {
            Log::warning('A Shipway parcel is cancelled but its order is still open there.', ['order' => $number, 'why' => $why]);
        }
    }

    /**
     * Their lists of waybills come as one comma-separated string.
     *
     * @return list<string>
     */
    private function numbers(mixed $list): array
    {
        $parts = is_array($list) ? $list : explode(',', is_scalar($list) ? (string) $list : '');

        return array_values(array_filter(array_map(fn ($n) => is_scalar($n) ? trim((string) $n) : '', $parts)));
    }

    /**
     * Shipway names its couriers "Delhivery Surface (0.250 kg)", so the link is
     * that of the partner whose name it starts with.
     */
    public function trackingUrl(string $waybill): ?string
    {
        $name = $this->courierName($this->bookedWith ?? $this->carrierId);

        if ($name === null) {
            return null;
        }

        $pages = DeliveryPartner::query()
            ->whereNotNull('tracking_url')
            ->where(fn ($query) => $query->whereNull('driver')->orWhereNotIn('driver', ['shipway', 'shiprocket']))
            ->pluck('tracking_url', 'name')
            ->all() + self::TRACKING_PAGES;

        // Compared without spaces: "Blue Dart" here is "Bluedart" there.
        $plain = fn (string $text): string => (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower($text));

        foreach ($pages as $courier => $page) {
            if ($plain((string) $courier) !== '' && str_starts_with($plain($name), $plain((string) $courier))) {
                return str_replace('{tracking}', rawurlencode($waybill), (string) $page);
            }
        }

        Log::warning('No tracking page is known for a Shipway courier.', ['courier' => $name]);

        return null;
    }

    /** What Shipway calls one of the account's couriers. Kept for a week. */
    private function courierName(?string $id): ?string
    {
        if ($id === null) {
            return null;
        }

        $key = 'shipway:courier-name:'.sha1($this->email.'|'.$id);
        $known = Cache::get($key);

        if (is_string($known)) {
            return $known;
        }

        try {
            $response = $this->request()->get('/getcarrier');
        } catch (ConnectionException) {
            return null;
        }

        $name = collect((array) $response->json('message'))
            ->first(fn ($c) => is_array($c) && (string) ($c['id'] ?? '') === $id)['name'] ?? null;

        if (! is_string($name) || $name === '') {
            return null;
        }

        Cache::put($key, $name, now()->addWeek());

        return $name;
    }

    /** The waybill Shipway already holds for an order number, if any. */
    private function existingWaybill(string $orderNumber): ?string
    {
        try {
            $response = $this->request()->get('/getorders', ['orderid' => $orderNumber]);
        } catch (ConnectionException) {
            return null;
        }

        $found = collect((array) ($response->json('message') ?? []))
            ->first(fn ($o) => is_array($o) && (string) ($o['order_id'] ?? '') === $orderNumber);
        $awb = is_array($found) ? ($found['tracking_number'] ?? null) : null;

        return is_scalar($awb) && trim((string) $awb) !== '' ? (string) $awb : null;
    }

    private static function labelKey(string $waybill): string
    {
        return 'shipway:label:'.$waybill;
    }

    /** `success: 1` (or true), which their GET endpoints answer with. */
    private function ok(Response $response): bool
    {
        $success = $response->json('success');

        return $response->successful() && ($success === true || (int) $success === 1);
    }

    /** Their refusal in one line: the AWB step's message first, then the order's. */
    private function reason(Response $response): string
    {
        foreach (['awb_response.message', 'message', 'error', 'error_response'] as $path) {
            $said = $response->json($path);

            if (is_array($said)) {
                $said = implode('; ', array_map(fn ($v) => is_scalar($v) ? (string) $v : json_encode($v), $said));
            }

            if (is_string($said) && trim($said) !== '' && ! in_array(mb_strtolower(trim($said)), ['order has been added successfully.'], true)) {
                return mb_substr(trim($said), 0, 250);
            }
        }

        return 'Shipway would not book this parcel (HTTP '.$response->status().': '.mb_substr($response->body(), 0, 200).').';
    }

    /** What they said, short enough for one line on the panel. */
    private function detail(Response $response): string
    {
        $said = $response->json('message') ?? $response->json('error');

        if (is_array($said)) {
            $said = json_encode($said);
        }

        if (! is_string($said) || trim($said) === '') {
            $said = trim(strip_tags($response->body()));
        }

        return $said === '' ? '' : ': '.mb_substr($said, 0, 120);
    }

    /** Ten digits: Shipway's examples carry no country code. */
    private function phone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', $phone) ?? '';

        return strlen($digits) > 10 ? substr($digits, -10) : $digits;
    }

    private function request(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl)
            ->withBasicAuth(trim($this->email), trim($this->licenseKey))
            ->acceptJson()
            ->asJson()
            ->connectTimeout($this->connectTimeout)
            ->timeout($this->timeout);
    }
}
