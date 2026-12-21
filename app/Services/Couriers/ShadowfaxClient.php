<?php

namespace App\Services\Couriers;

use App\Models\Order;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Shadowfax, spoken over HTTP — their "Forward Logistics" API.
 *
 * Documented at developer.shadowfax.in. Three things set it apart from the
 * other two clients, and all three live here:
 *
 * - **Every booking carries the pickup address itself.** Delhivery and
 *   Shiprocket take the *name* of a warehouse registered in their panel;
 *   Shadowfax wants the name, phone, street and pincode on each order. Those
 *   come from the partner row, typed once in the admin panel.
 * - **A refusal is a 200.** A rejected order answers HTTP 200 with
 *   `message: "Failure"` and an `errors` field, so the status code alone says
 *   nothing about whether a waybill exists.
 * - **There is no pickup request.** A Marketplace order (`pickup_type: seller`)
 *   is assigned to a rider by Shadowfax as soon as it is placed, so
 *   `schedulePickup` asks nothing and says so.
 *
 * Staging and production are separate hosts with separate tokens, both shown
 * in Shadowfax 360 under Integrations. Orders on staging never trigger a van.
 */
class ShadowfaxClient implements CourierClient, ExplainsPing
{
    public const PRODUCTION_URL = 'https://dale.shadowfax.in/api';

    public const STAGING_URL = 'https://dale.staging.shadowfax.in/api';

    /**
     * Their `status_id`, in this marketplace's words.
     *
     * Public because the webhook needs it without credentials: a push is the
     * courier telling us something, and understanding it must not depend on a
     * working token.
     */
    public const STATUS_MAP = [
        'new' => 'booked',
        'assigned_for_pickup' => 'booked',
        'assigned_for_seller_pickup' => 'booked',
        'picked' => 'in_transit',
        'recd_at_fwd_hub' => 'in_transit',
        'in_transit' => 'in_transit',
        // A failed attempt reopened for another try is moving again.
        'reopen_ndr' => 'in_transit',
        'assigned_for_delivery' => 'out_for_delivery',
        'ofd' => 'out_for_delivery',
        'delivered' => 'delivered',
        // Customer asked for another date, not contactable, not attempted,
        // held: all of them a delivery that did not happen today.
        'cid' => 'undelivered',
        'nc' => 'undelivered',
        'na' => 'undelivered',
        'on_hold' => 'undelivered',
        // RTS goes back to the seller, RTO to the origin warehouse; for this
        // marketplace both mean the parcel is coming home.
        'rts' => 'returning',
        'rto' => 'returning',
        'rts_d' => 'returned',
        'rto_d' => 'returned',
        'cancelled_by_customer' => 'cancelled',
        // What a cancel through this API reads as afterwards.
        'cancelled_by_seller' => 'cancelled',
        'cancelled' => 'cancelled',
        'lost' => 'lost',
    ];

    /**
     * @param  array{name: string, phone: string, address: string, city: string|null, pincode: string}  $pickup
     *                                                                                                           Where the rider collects from, and where a failed delivery comes back to.
     */
    public function __construct(
        private readonly string $token,
        private readonly array $pickup,
        private readonly string $baseUrl = self::PRODUCTION_URL,
        private readonly int $connectTimeout = 5,
        private readonly int $timeout = 30,
    ) {}

    /** Why the last ping failed, for the panel. Null after a good one. */
    private ?string $pingFailure = null;

    /**
     * The token as Shadowfax wants it: no surrounding space, and without the
     * "Token " the docs print in front of it, which is easy to copy along.
     */
    public static function bareToken(string $token): string
    {
        return trim((string) preg_replace('/^\s*(token|bearer)\s+/i', '', $token));
    }

    /** Their word for a parcel's state, in ours. Unknown codes are still moving. */
    public static function normalise(string $statusId): string
    {
        return self::STATUS_MAP[mb_strtolower(trim($statusId))] ?? 'in_transit';
    }

    /**
     * Ask about a pincode nobody could mistake for a booking.
     *
     * Serviceability is a GET that changes nothing, and a bad token is a 401.
     * When the token is refused, the other environment is asked too: staging
     * and production tokens sit side by side in Shadowfax 360, and pasting
     * one into the other's slot is the likeliest way for this to fail.
     */
    public function ping(): bool
    {
        $this->pingFailure = null;

        try {
            $response = $this->serviceabilityProbe($this->baseUrl);
        } catch (ConnectionException $e) {
            $this->pingFailure = 'Could not reach '.parse_url($this->baseUrl, PHP_URL_HOST).': '.$e->getMessage();

            return false;
        }

        if ($response->successful()) {
            return true;
        }

        $here = $this->baseUrl === self::STAGING_URL ? 'staging' : 'production';
        $there = $here === 'staging' ? 'production' : 'staging';

        if (in_array($response->status(), [401, 403], true)) {
            try {
                $elsewhere = $this->serviceabilityProbe($here === 'staging' ? self::PRODUCTION_URL : self::STAGING_URL);
            } catch (ConnectionException) {
                $elsewhere = null;
            }

            $this->pingFailure = $elsewhere?->successful()
                ? "This is a {$there} token, but Environment is set to {$here}. Set Environment to ".ucfirst($there).", or paste the {$here} token."
                : "Shadowfax rejected the token on {$here} (HTTP {$response->status()}".$this->detail($response).'). Copy it again from Shadowfax 360 → Integrations, and check it is the '.$here.' one.';

            return false;
        }

        $this->pingFailure = "Shadowfax {$here} answered HTTP {$response->status()}".$this->detail($response).'.';

        return false;
    }

    public function pingFailure(): ?string
    {
        return $this->pingFailure;
    }

    /** @throws ConnectionException */
    private function serviceabilityProbe(string $baseUrl): Response
    {
        return $this->request($baseUrl)->get('/v1/clients/serviceability/', [
            'service' => 'customer_delivery',
            'pincodes' => '110001',
        ]);
    }

    /** What they said, short enough for one line on the panel. */
    private function detail(Response $response): string
    {
        $said = $response->json('detail') ?? $response->json('message') ?? $response->json('errors');

        if (is_array($said)) {
            $said = json_encode($said);
        }

        if (! is_string($said) || trim($said) === '') {
            $said = trim(strip_tags($response->body()));
        }

        return $said === '' ? '' : ': '.mb_substr($said, 0, 160);
    }

    /**
     * Whether Shadowfax delivers to a pincode.
     *
     * Their answer lists the service tiers a pincode has and nothing about
     * payment, so COD and prepaid follow serviceability. A pincode missing
     * from the answer, or present with no tiers, is not served.
     *
     * @return array{serviceable: bool, cod: bool, prepaid: bool, pickup: bool}|null
     */
    public function serviceability(string $pincode): ?array
    {
        try {
            $response = $this->request()->get('/v1/clients/serviceability/', [
                'service' => 'customer_delivery',
                'pincodes' => $pincode,
            ]);
        } catch (ConnectionException $e) {
            Log::warning('Shadowfax unreachable for a serviceability check.', [
                'pincode' => $pincode, 'error' => $e->getMessage(),
            ]);

            return null;
        }

        if ($response->failed() || ! is_array($response->json())) {
            return null;
        }

        $served = collect((array) $response->json())
            ->first(fn ($row) => is_array($row) && (string) ($row['code'] ?? '') === $pincode && ! empty($row['services']));

        $ok = $served !== null;

        return ['serviceable' => $ok, 'cod' => $ok, 'prepaid' => $ok, 'pickup' => $ok];
    }

    /**
     * Book one order and hand back its waybill.
     *
     * @param  array<string, mixed>  $overrides  Weight in grams (as the other
     *                                           clients take it), seller name.
     *
     * @throws RuntimeException When Shadowfax refuses or cannot be reached.
     */
    public function createShipment(Order $order, array $overrides = []): string
    {
        $address = (array) $order->shipping_address;
        $isCod = $order->isPayOnDelivery() && $order->payment_status !== 'paid';
        $total = round((float) $order->grand_total, 2);

        $pickup = [
            'name' => $overrides['seller_name'] ?? $this->pickup['name'],
            'contact' => $this->phone($this->pickup['phone']),
            'address_line_1' => $this->pickup['address'],
            'city' => $this->pickup['city'] ?? '',
            'pincode' => (int) $this->pickup['pincode'],
        ];

        $payload = [
            'order_details' => [
                'client_order_id' => $order->number,
                'product_value' => $total,
                'total_amount' => $total,
                // Lower-case, unlike Delhivery's "COD"/"Prepaid". The amount
                // must be zero on a prepaid parcel or the order is refused.
                'payment_mode' => $isCod ? 'cod' : 'prepaid',
                'cod_amount' => $isCod ? $total : 0,
                // Kilograms. The other clients are handed grams, so convert.
                'actual_weight' => round(((float) ($overrides['weight'] ?? 500)) / 1000, 3),
                'order_service' => 'Regular',
            ],
            'customer_details' => [
                'name' => mb_substr(trim(($address['first_name'] ?? '').' '.($address['last_name'] ?? '')) ?: 'Customer', 0, 100),
                'contact' => $this->phone((string) ($address['phone'] ?? $order->phone ?? '')),
                'address_line_1' => trim(($address['address_line1'] ?? '').' '.($address['address_line2'] ?? '')),
                'city' => mb_substr((string) ($address['city'] ?? ''), 0, 50),
                'state' => mb_substr((string) ($address['state'] ?? ''), 0, 40),
                'pincode' => (int) ($address['postcode'] ?? 0),
            ],
            'pickup_details' => ['pickup_type' => 'seller', ...$pickup],
            // A failed delivery comes back to where it was collected from.
            'return_details' => [
                'return_type' => 'seller',
                'name' => $pickup['name'],
                'contact' => $pickup['contact'],
                'address_line_1' => $pickup['address_line_1'],
                'city' => $pickup['city'],
                'pincode' => $pickup['pincode'],
            ],
            'product_details' => $order->items->map(fn ($item) => [
                'sku_name' => (string) $item->name,
                'sku_id' => mb_substr((string) ($item->sku ?: 'SKU-'.$item->id), 0, 100),
                'price' => round((float) $item->unit_price, 2),
                'additional_details' => ['quantity' => (int) $item->quantity],
            ])->values()->all(),
        ];

        try {
            $response = $this->request()->post('/v3/clients/orders/', $payload);
        } catch (ConnectionException $e) {
            throw new CourierUnreachable('Shadowfax could not be reached: '.$e->getMessage());
        }

        $waybill = $response->json('data.awb_number');

        if ($this->succeeded($response) && is_string($waybill) && $waybill !== '') {
            return $waybill;
        }

        /*
        | The same order number booked again inside their five-minute window is
        | refused, but the refusal names the waybill already made. That is a
        | booking we lost the answer to — a timeout on the first try — not a
        | parcel to book twice.
        */
        $existing = $response->json('AWB');

        if (is_string($existing) && $existing !== '') {
            return $existing;
        }

        $why = $this->reason($response);

        Log::error('Shadowfax refused a booking.', [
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
            $response = $this->request()->get('/v4/clients/orders/'.rawurlencode($waybill).'/track/');
        } catch (ConnectionException $e) {
            Log::warning('Shadowfax unreachable while tracking.', [
                'waybill' => $waybill, 'error' => $e->getMessage(),
            ]);

            return null;
        }

        if (! $this->succeeded($response)) {
            return null;
        }

        $details = (array) ($response->json('order_details') ?? []);
        $events = array_values(array_filter((array) ($response->json('tracking_details') ?? []), 'is_array'));
        $statusId = (string) ($details['status'] ?? '');

        if ($statusId === '') {
            return null;
        }

        $latest = $events === [] ? [] : $events[array_key_last($events)];

        return [
            'status' => self::normalise($statusId),
            'raw_status' => (string) ($details['status_display'] ?? $statusId),
            'location' => is_string($latest['location'] ?? null) ? $latest['location'] : null,
            'updated_at' => is_string($latest['created'] ?? null) ? $latest['created'] : null,
            'scans' => array_map(fn (array $event) => [
                'status' => $event['status'] ?? $event['status_id'] ?? null,
                'instructions' => $event['remarks'] ?? null,
                'location' => $event['location'] ?? null,
                'at' => $event['created'] ?? null,
            ], $events),
        ];
    }

    /**
     * The label, as a link to a PDF Shadowfax hosts for two days.
     *
     * Only before pickup: a collected or cancelled parcel answers 400, which
     * comes back here as null like any other "no label to give".
     */
    public function label(string $waybill): ?string
    {
        try {
            $response = $this->request()->post('/client/generate_label/', [
                'awb_number' => $waybill,
                'file_type' => 'pdf',
            ]);
        } catch (ConnectionException $e) {
            Log::warning('Shadowfax unreachable while fetching a label.', [
                'waybill' => $waybill, 'error' => $e->getMessage(),
            ]);

            return null;
        }

        $url = $response->json('data.label_url');

        return $this->succeeded($response) && is_string($url) && $url !== '' ? $url : null;
    }

    /**
     * Nothing to ask for: Shadowfax assigns a rider to every Marketplace order
     * the moment it is placed.
     *
     * Answered as scheduled so the morning run marks these parcels as handled
     * rather than trying again every day.
     *
     * @param  list<string>  $waybills
     * @return array{scheduled: bool, reference: string|null, message: string|null}
     */
    public function schedulePickup(array $waybills, ?string $date = null): array
    {
        return [
            'scheduled' => true,
            'reference' => null,
            'message' => 'Shadowfax collects every booked parcel on its own.',
        ];
    }

    /**
     * Call a booking off. Before pickup it is immediate; after, Shadowfax
     * routes the parcel back, which is still the answer the caller wanted.
     */
    public function cancel(string $waybill): bool
    {
        try {
            $response = $this->request()->post('/v3/clients/orders/cancel/', [
                'request_id' => $waybill,
                'cancel_remarks' => 'Cancelled by the marketplace',
            ]);
        } catch (ConnectionException $e) {
            Log::warning('Shadowfax unreachable while cancelling.', [
                'waybill' => $waybill, 'error' => $e->getMessage(),
            ]);

            return false;
        }

        if ($response->failed()) {
            return false;
        }

        // Cancel answers in its own shape — `responseCode`/`responseMsg` —
        // rather than the `message` every other endpoint uses.
        $code = $response->json('responseCode');

        if ($code !== null) {
            return (int) $code === 200;
        }

        return $this->succeeded($response);
    }

    /** HTTP success *and* their own "Success", which a refusal does not carry. */
    private function succeeded(Response $response): bool
    {
        return $response->successful()
            && mb_strtolower((string) $response->json('message')) === 'success';
    }

    /** Their refusal, flattened: a string, a list, or field => messages. */
    private function reason(Response $response): string
    {
        $errors = $response->json('errors') ?? $response->json('message');

        if (is_array($errors)) {
            $errors = collect($errors)
                ->map(fn ($value, $key) => (is_string($key) ? $key.': ' : '').(is_array($value) ? implode(', ', array_map('strval', $value)) : (string) $value))
                ->implode('; ');
        }

        return is_string($errors) && trim($errors) !== '' && mb_strtolower($errors) !== 'failure'
            ? $errors
            : 'Shadowfax would not book this parcel ('.mb_substr($response->body(), 0, 200).').';
    }

    /** Digits and a leading +, which is all their contact fields accept. */
    private function phone(string $phone): string
    {
        $clean = preg_replace('/[^0-9+]/', '', $phone) ?? '';

        // A ten-digit Indian number written with its country code is still
        // the same number, and their limit on the pickup side is 13 characters.
        if (str_starts_with($clean, '+91') && strlen($clean) === 13) {
            return substr($clean, 3);
        }

        return $clean;
    }

    private function request(?string $baseUrl = null): PendingRequest
    {
        return Http::baseUrl($baseUrl ?? $this->baseUrl)
            ->withHeaders([
                'Authorization' => 'Token '.self::bareToken($this->token),
                'Accept' => 'application/json',
            ])
            ->asJson()
            ->connectTimeout($this->connectTimeout)
            ->timeout($this->timeout);
    }
}
