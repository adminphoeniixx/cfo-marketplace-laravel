<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Shipping\AutoCouriers;
use App\Actions\Shipping\AutoFulfil;
use App\Console\Commands\RecordHeartbeat;
use App\Http\Controllers\Controller;
use App\Models\DeliveryPartner;
use App\Models\Order;
use App\Models\Setting;
use App\Services\Couriers\Couriers;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class SettingController extends Controller
{
    /**
     * @var array<string, string>
     */
    protected array $defaults = [
        'store_name' => 'Marketplace',
        'store_email' => 'support@marketplace.test',
        'store_phone' => '',
        // Where "Need help with this order" goes in the shopper app. Whatever
        // the marketplace actually answers on — WhatsApp, a helpdesk, a page.
        'support_chat_url' => '',
        // Named on the help screen beside the chat button, and only ever
        // shown where there is a URL to go with it.
        'support_chat_provider' => '',
        'support_hours' => '',
        // "Sell on <marketplace>" in the shopper app's account screen.
        'seller_onboarding_url' => '',
        'currency' => 'INR',
        'weight_unit' => 'kg',
        'order_prefix' => '#',
        'default_commission' => '10',
        'auto_approve_vendors' => '0',
        'auto_approve_cancellations' => '0',
        'low_stock_threshold' => '5',
        'address' => '',
        /*
        | The marketplace's own identity on a commission invoice. `store_name`
        | is the brand and belongs on a screen; a tax invoice needs the name a
        | company is registered under, which is often not the same string.
        | Blank until somebody types the real thing in — none of this may be
        | invented, and an invoice refuses to issue without the GSTIN.
        */
        'legal_name' => '',
        'gst_number' => '',
        // The marketplace's own state, which decides whether commission is
        // taxed as CGST+SGST or as IGST for a seller in another state.
        'gst_state' => '',
        // GST on a marketplace commission is 18% at the time of writing. It is
        // a setting rather than a constant because rates move and an invoice
        // issued last year must keep the rate it was issued under.
        'commission_gst_rate' => '18',
        'invoice_prefix' => 'INV',
        'commission_invoice_prefix' => 'COM',
    ];

    public function index(): Response
    {
        $stored = Setting::pluck('value', 'key')->all();

        // Orders keep the courier's name, so usage is counted by name.
        $shipments = Order::query()
            ->whereNotNull('carrier')
            ->selectRaw('carrier, count(*) as total')
            ->groupBy('carrier')
            ->pluck('total', 'carrier');

        $partners = DeliveryPartner::orderBy('position')->orderBy('name')->get()
            ->map(fn (DeliveryPartner $partner) => [
                ...$partner->only(['id', 'name', 'code', 'tracking_url', 'support_phone', 'notes', 'is_active', 'position', 'driver']),
                'orders_count' => (int) ($shipments[$partner->name] ?? 0),
                /*
                | Which credential fields are filled, never their values.
                |
                | A token that has been typed once is shown back as "set" and
                | nothing else — there is no shape of this screen that reads a
                | secret out of the database and puts it in a page's props.
                */
                'credentials_set' => array_keys(array_filter(
                    $partner->credentials ?? [],
                    fn ($value) => is_string($value) && trim($value) !== '',
                )),
                /*
                | The fields that are not secret — pickup address, environment —
                | with their values, so the edit form opens filled in and the
                | row can say "Staging" without anybody opening it.
                */
                'settings' => collect(Couriers::DRIVERS[$partner->driver]['fields'] ?? [])
                    ->reject(fn (array $field) => $field['secret'])
                    ->map(fn (array $field, string $key) => (string) (($partner->credentials ?? [])[$key] ?? ''))
                    ->all(),
                'connected_at' => $partner->connected_at?->toIso8601String(),
                'connection_error' => $partner->connection_error,
            ]);

        $since = RecordHeartbeat::secondsSinceLastRun();

        return Inertia::render('admin/Settings', [
            // What the marketplace knows how to talk to, and what each needs
            // told. The form is built from this, so adding a courier is a
            // client and a registry entry rather than a forgotten input.
            'courierDrivers' => Couriers::DRIVERS,
            'settings' => [...$this->defaults, ...$stored],
            'deliveryPartners' => $partners,
            'autoCouriers' => [
                'default' => (string) Setting::read(AutoCouriers::DEFAULT, ''),
                'backup' => (string) Setting::read(AutoCouriers::BACKUP, ''),
                'fulfil' => AutoFulfil::isOn(),
            ],
            // Couriers sitting on orders that are not in the managed list.
            'unlistedPartners' => $shipments->keys()->diff($partners->pluck('name'))->values(),
            /*
            | Whether anything runs on its own.
            |
            | Courier tracking, and everything scheduled after it, happens only
            | because a process inside the web container calls `schedule:run`
            | every minute. Until this was shown here, knowing whether it did
            | meant reading a Dockerfile and believing it.
            |
            | Five minutes of slack: the tick is every minute, and a container
            | restart or a slow minute should not raise an alarm.
            */
            'scheduler' => [
                'last_run_at' => $stored[RecordHeartbeat::KEY] ?? null,
                'seconds_ago' => $since,
                'healthy' => $since !== null && $since < 300,
            ],
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'store_name' => ['required', 'string', 'max:120'],
            'store_email' => ['required', 'email', 'max:180'],
            'store_phone' => ['nullable', 'string', 'max:25'],
            'support_chat_url' => ['nullable', 'url', 'max:255'],
            'support_chat_provider' => ['nullable', 'string', 'max:40'],
            'support_hours' => ['nullable', 'string', 'max:120'],
            'seller_onboarding_url' => ['nullable', 'url', 'max:255'],
            'currency' => ['required', 'string', 'max:3'],
            'weight_unit' => ['required', 'string', 'max:5'],
            'order_prefix' => ['required', 'string', 'max:5'],
            'default_commission' => ['required', 'numeric', 'min:0', 'max:100'],
            'auto_approve_vendors' => ['boolean'],
            'auto_approve_cancellations' => ['boolean'],
            'low_stock_threshold' => ['required', 'integer', 'min:0'],
            'address' => ['nullable', 'string', 'max:500'],
            'legal_name' => ['nullable', 'string', 'max:180'],
            // Fifteen characters, and the shape is worth checking: a typo here
            // is reprinted on every commission invoice until somebody notices.
            'gst_number' => ['nullable', 'string', 'size:15', 'regex:/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][0-9A-Z]{3}$/'],
            'gst_state' => ['nullable', 'string', 'max:60'],
            // `sometimes` because these arrived after the form did: a caller
            // sending the older payload should save what it sent rather than
            // be refused for omitting a field it has never heard of. Present,
            // they still have to be real.
            'commission_gst_rate' => ['sometimes', 'required', 'numeric', 'min:0', 'max:100'],
            'invoice_prefix' => ['sometimes', 'required', 'string', 'max:8'],
            'commission_invoice_prefix' => ['sometimes', 'required', 'string', 'max:8'],
        ]);

        foreach ($data as $key => $value) {
            Setting::put($key, is_bool($value) ? (string) (int) $value : (string) $value);
        }

        return back()->with('success', 'Store settings saved.');
    }
}
