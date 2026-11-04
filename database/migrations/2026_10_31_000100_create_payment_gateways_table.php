<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Payment gateways as rows, so switching one is a button rather than a deploy.
 *
 * Razorpay used to live in the environment, which meant only somebody with
 * the server could turn online payment on, and a second gateway was a code
 * change on top of an env change. One row per gateway the code can speak,
 * each holding its own keys, and **at most one switched on**: the app opens
 * exactly one checkout SDK, so "which gateway takes the money" has one answer.
 *
 * `credentials` is cast `encrypted:array`, as on couriers: what sits in
 * Postgres is ciphertext, and rotating a key is a form field.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payment_gateways', function (Blueprint $table) {
            $table->id();
            // Names the client that knows how to talk to it. Unique: a
            // gateway is a piece of code, and there is one of each.
            $table->string('driver', 30)->unique();
            $table->string('name', 60);
            // `test` or `live`. Some gateways (Cashfree) have a different host
            // for each; Razorpay reads it off the key instead.
            $table->string('mode', 10)->default('test');
            $table->text('credentials')->nullable();
            $table->boolean('is_active')->default(false);
            $table->unsignedInteger('position')->default(0);
            // The last time somebody proved these keys work, and what went
            // wrong if they did not.
            $table->timestamp('connected_at')->nullable();
            $table->string('connection_error')->nullable();
            $table->timestamps();

            $table->index('is_active');
        });

        $now = now();

        /*
        | A marketplace that already had Razorpay keys in its environment keeps
        | taking money exactly as before: its row starts switched on, and the
        | client falls back to those keys until somebody types new ones in.
        | Everywhere else — production included — it starts off.
        */
        $envRazorpay = filled(config('services.razorpay.key')) && filled(config('services.razorpay.secret'));

        DB::table('payment_gateways')->insert([
            [
                'driver' => 'razorpay',
                'name' => 'Razorpay',
                'mode' => str_starts_with((string) config('services.razorpay.key'), 'rzp_live_') ? 'live' : 'test',
                'is_active' => $envRazorpay,
                'position' => 0,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'driver' => 'cashfree',
                'name' => 'Cashfree',
                'mode' => 'test',
                'is_active' => false,
                'position' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('payment_gateways');
    }
};
