<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * An aggregator hands each parcel to a courier of its own, so one link per
 * partner goes wrong the day that courier is changed. Parcels booked so far
 * keep the link they have today.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->string('shipment_tracking_url', 500)->nullable()->after('shipment_label_url');
        });

        DB::table('delivery_partners')->where('driver', 'shipway')->whereNotNull('tracking_url')
            ->get(['name', 'tracking_url'])
            ->each(fn (object $partner) => DB::table('orders')
                ->where('carrier', $partner->name)
                ->whereNotNull('tracking_number')
                ->orderBy('id')
                ->get(['id', 'tracking_number'])
                ->each(fn (object $order) => DB::table('orders')->where('id', $order->id)->update([
                    'shipment_tracking_url' => str_replace('{tracking}', rawurlencode($order->tracking_number), $partner->tracking_url),
                ])));
    }

    public function down(): void
    {
        Schema::table('orders', fn (Blueprint $table) => $table->dropColumn('shipment_tracking_url'));
    }
};
