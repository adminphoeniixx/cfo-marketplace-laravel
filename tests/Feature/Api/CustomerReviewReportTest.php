<?php

use App\Models\Customer;
use App\Models\Order;
use App\Models\ProductReview;
use App\Models\ReviewReport;
use App\Notifications\ReviewReported;
use Illuminate\Support\Facades\Notification;

/*
| "Report this review" — the shopper's half of moderation.
*/

beforeEach(function () {
    Notification::fake();
    $this->customer = actingAsCustomer();
    $this->review = ProductReview::factory()->create(['product_id' => sellableProduct()->id]);
});

test('a shopper can report somebody else\'s review', function () {
    $staff = adminUser();

    $this->postJson(route('api.customer.reviews.report', $this->review->id), [
        'reason' => 'offensive',
        'details' => 'Calls the seller names.',
    ])->assertCreated()
        ->assertJsonPath('reported', true)
        ->assertJsonPath('data.reason', 'offensive')
        ->assertJsonPath('data.status', 'open');

    expect(ReviewReport::where('product_review_id', $this->review->id)->first())
        ->customer_id->toBe($this->customer->id)
        ->details->toBe('Calls the seller names.');

    // One report is not a takedown: the review stays up until staff decide.
    expect($this->review->fresh()->status)->toBe('published');

    Notification::assertSentTo($staff, ReviewReported::class);
});

test('reporting twice changes the reason rather than counting twice', function () {
    $url = route('api.customer.reviews.report', $this->review->id);

    $this->postJson($url, ['reason' => 'spam'])->assertCreated();
    $this->postJson($url, ['reason' => 'fake', 'details' => 'On second look'])->assertOk();

    expect(ReviewReport::count())->toBe(1)
        ->and(ReviewReport::first()->reason)->toBe('fake');
});

test('the reason has to be one the app offers', function () {
    $this->postJson(route('api.customer.reviews.report', $this->review->id), ['reason' => 'boring'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('reason');

    $this->postJson(route('api.customer.reviews.report', $this->review->id), [])
        ->assertStatus(422)
        ->assertJsonValidationErrors('reason');
});

test('nobody reports their own review', function () {
    $mine = ProductReview::factory()->create(['customer_id' => $this->customer->id]);

    $this->postJson(route('api.customer.reviews.report', $mine->id), ['reason' => 'spam'])
        ->assertStatus(422)
        ->assertJsonValidationErrors('review');
});

test('a hidden or missing review cannot be reported', function () {
    $this->review->update(['status' => 'hidden']);

    $this->postJson(route('api.customer.reviews.report', $this->review->id), ['reason' => 'spam'])
        ->assertNotFound();
    $this->postJson(route('api.customer.reviews.report', 999999), ['reason' => 'spam'])
        ->assertNotFound();
});

test('signing in is required', function () {
    $this->withHeaders(['Authorization' => ''])->flushHeaders();
    app('auth')->forgetGuards();

    $this->postJson(route('api.customer.reviews.report', $this->review->id), ['reason' => 'spam'])
        ->assertUnauthorized();
});

test('editing a review staff removed does not put it back up', function () {
    $product = sellableProduct();
    $order = Order::factory()->create([
        'customer_id' => $this->customer->id, 'status' => 'completed', 'delivered_at' => now(),
    ]);
    $order->items()->create([
        'product_id' => $product->id, 'vendor_id' => $product->vendor_id, 'name' => $product->name,
        'unit_price' => 1000, 'quantity' => 1, 'total' => 1000,
    ]);
    ProductReview::factory()->create([
        'product_id' => $product->id, 'customer_id' => $this->customer->id, 'status' => 'hidden',
    ]);

    $this->postJson(route('api.customer.reviews.store', $product->id), ['rating' => 5, 'body' => 'Again'])
        ->assertCreated();

    expect(ProductReview::where('customer_id', $this->customer->id)->where('product_id', $product->id)->value('status'))
        ->toBe('hidden');
});

test('a closed account\'s reports do not break the admin queue', function () {
    $other = Customer::factory()->create();
    ReviewReport::create([
        'product_review_id' => $this->review->id, 'customer_id' => $other->id, 'reason' => 'spam',
    ]);
    $other->delete();

    actingAsAdmin();

    $this->get(route('admin.reviews.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page->has('reviews.data', 1));
});
