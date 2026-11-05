<?php

use App\Models\Customer;
use App\Models\ProductReview;
use App\Models\ReviewReport;
use App\Models\User;

/*
| Review moderation, from the staff side.
*/

function reportedReview(int $reports = 1, array $attributes = []): ProductReview
{
    $review = ProductReview::factory()->create(['product_id' => sellableProduct()->id, ...$attributes]);

    foreach (range(1, $reports) as $i) {
        ReviewReport::create([
            'product_review_id' => $review->id,
            'customer_id' => Customer::factory()->create()->id,
            'reason' => 'spam',
            'details' => "Report {$i}",
        ]);
    }

    return $review;
}

test('the queue shows reported reviews, most reported first', function () {
    actingAsAdmin();

    $once = reportedReview(1);
    $thrice = reportedReview(3);
    ProductReview::factory()->create(); // never reported

    $this->get(route('admin.reviews.index'))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->component('admin/reviews/Index')
            ->has('reviews.data', 2)
            ->where('reviews.data.0.id', $thrice->id)
            ->where('reviews.data.0.open_reports_count', 3)
            ->where('reviews.data.1.id', $once->id)
            ->has('reviews.data.0.reports', 3)
            ->where('reviews.data.0.reports.0.reason_label', 'Spam or advertising')
            ->where('summary.reported', 2)
            ->where('summary.open_reports', 4));
});

test('removing a review hides it, closes its reports and fixes the stars', function () {
    $admin = actingAsAdmin();
    $review = reportedReview(2, ['rating' => 1]);
    $product = $review->product;
    ProductReview::factory()->create(['product_id' => $product->id, 'rating' => 5]);
    $product->refreshRating();
    expect((float) $product->fresh()->rating)->toBe(3.0);

    $this->patch(route('admin.reviews.hide', $review))->assertRedirect();

    expect($review->fresh()->status)->toBe('hidden')
        ->and($review->reports()->where('status', 'open')->count())->toBe(0)
        ->and($review->reports()->first()->resolved_by)->toBe($admin->id)
        ->and((float) $product->fresh()->rating)->toBe(5.0);

    // Gone from the product page.
    $this->getJson(route('api.customer.products.reviews', $product->id))
        ->assertJsonMissing(['id' => $review->id]);

    // And it can be put back.
    $this->patch(route('admin.reviews.restore', $review))->assertRedirect();
    expect($review->fresh()->status)->toBe('published')
        ->and((float) $product->fresh()->rating)->toBe(3.0);
});

test('keeping a review up dismisses the reports and leaves it published', function () {
    actingAsAdmin();
    $review = reportedReview(2);

    $this->patch(route('admin.reviews.dismiss', $review))->assertRedirect();

    expect($review->fresh()->status)->toBe('published')
        ->and($review->reports()->where('status', 'dismissed')->count())->toBe(2);

    $this->get(route('admin.reviews.index'))
        ->assertInertia(fn ($page) => $page->has('reviews.data', 0));
});

test('the sidebar badge counts reviews waiting on a decision', function () {
    actingAsAdmin();
    reportedReview(2);
    reportedReview(1);

    $this->get(route('admin.reviews.index'))
        ->assertInertia(fn ($page) => $page->where('adminCounts.reported_reviews', 2));
});

test('moderation needs the products section', function () {
    $review = reportedReview();

    $staff = User::factory()->create(['role' => 'staff', 'email_verified_at' => now()]);
    $this->actingAs($staff);

    $this->get(route('admin.reviews.index'))->assertForbidden();
    $this->patch(route('admin.reviews.hide', $review))->assertForbidden();

    expect($review->fresh()->status)->toBe('published');
});
