<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A number to call, and one to WhatsApp, beside each category on the home
 * screen: the shopper who wants cookware reaches the person who sells it.
 *
 * Stored as the ten Indian digits; the API adds the +91 and the links. A
 * blank WhatsApp number means "the calling number", because that is how
 * the client handed them over: one number per category, for both.
 */
return new class extends Migration
{
    /**
     * The client's list of 18 Dec 2026, by slug. Two pairs share a number
     * (Fashion and Haircare, Men's Clothing and Wearables) and that is what
     * was asked for. Filled only where nothing is set, so an admin's own
     * edit is never overwritten by a later deploy.
     *
     * @var array<string, string>
     */
    private array $numbers = [
        'cookware' => '8267939232',
        'fashion' => '8950437725',
        'gym-equipment' => '9058587712',
        'mens-clothing' => '8679008724',
        'mobiles-tablets' => '8923383689',
        'skincare' => '8979376889',
        'audio' => '8923468889',
        'electronics' => '8679608789',
        'haircare' => '8950437725',
        'home-decor' => '8679549189',
        'sportswear' => '8708522231',
        'womens-clothing' => '8979957898',
        'footwear' => '8865820898',
        'fragrances' => '8679006828',
        'furniture' => '8679006845',
        'home-kitchen' => '8679008425',
        'laptops' => '8679008504',
        'outdoor' => '8679008538',
        'bags-wallets' => '8679008539',
        'beauty-personal-care' => '8679008567',
        'storage' => '8679008587',
        'wearables' => '8679008724',
        'sports-fitness' => '8679008726',
    ];

    public function up(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->string('contact_phone', 15)->nullable()->after('icon');
            $table->string('whatsapp_phone', 15)->nullable()->after('contact_phone');
        });

        foreach ($this->numbers as $slug => $number) {
            DB::table('categories')
                ->where('slug', $slug)
                ->whereNull('contact_phone')
                ->update(['contact_phone' => $number]);
        }
    }

    public function down(): void
    {
        Schema::table('categories', function (Blueprint $table) {
            $table->dropColumn(['contact_phone', 'whatsapp_phone']);
        });
    }
};
