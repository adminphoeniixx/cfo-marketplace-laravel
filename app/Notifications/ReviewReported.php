<?php

namespace App\Notifications;

use App\Models\ProductReview;
use App\Models\ReviewReport;

/**
 * A shopper flagged a review. Goes to whoever runs the catalogue.
 */
class ReviewReported extends AdminNotification
{
    public function __construct(
        private readonly ProductReview $review,
        private readonly ReviewReport $report,
    ) {}

    public static function section(): string
    {
        return 'products';
    }

    public function title(): string
    {
        return 'Review reported · '.($this->review->product->name ?? 'a product');
    }

    public function body(): string
    {
        return "A shopper reported a {$this->review->rating}★ review as “{$this->report->reasonLabel()}”.";
    }

    public function url(): string
    {
        return '/admin/reviews';
    }

    public function tone(): string
    {
        return 'attention';
    }
}
