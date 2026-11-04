<?php

use App\Models\Faq;
use App\Models\Setting;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * The support page — the Support URL handed to App Store Connect, which has
 * to open signed out and show a way to reach us.
 */
test('anybody can read it without signing in', function () {
    Setting::put('store_name', 'Example Bazaar');
    Setting::put('store_email', 'help@example.test');
    Setting::put('store_phone', '+91 90000 00000');
    Setting::put('support_hours', 'Every day, 9am to 9pm IST');

    $this->get('/support')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Support')
            ->where('store.name', 'Example Bazaar')
            ->where('store.email', 'help@example.test')
            ->where('store.phone', '+91 90000 00000')
            ->where('store.hours', 'Every day, 9am to 9pm IST')
        );
});

test('/help is the short address for it', function () {
    $this->get('/help')->assertRedirect('/support');
});

test('it shows the same FAQ as the app', function () {
    Faq::query()->delete();
    Faq::create(['question' => 'Where is my order?', 'answer' => 'Under Orders.', 'topic' => 'orders', 'position' => 0, 'is_active' => true]);

    $this->get('/support')
        ->assertInertia(fn (Assert $page) => $page
            ->has('faq', 1)
            ->where('faq.0.question', 'Where is my order?')
        );
});

test('with no contact details it does not invent any', function () {
    Setting::put('store_email', '');
    Setting::put('store_phone', '');

    $this->get('/support')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('store.email', null)
            ->where('store.phone', null)
        );
});
