<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A shopper flagging somebody else's review.
 *
 * @property Carbon|null $resolved_at
 */
class ReviewReport extends Model
{
    /**
     * What the app's report sheet offers. Keys are what the API accepts.
     *
     * @var array<string, string>
     */
    public const REASONS = [
        'spam' => 'Spam or advertising',
        'offensive' => 'Offensive or abusive',
        'fake' => 'Fake or misleading',
        'off_topic' => 'Not about this product',
        'personal_info' => 'Shares personal information',
        'other' => 'Something else',
    ];

    public const STATUSES = ['open', 'resolved', 'dismissed'];

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'resolved_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<ProductReview, $this>
     */
    public function review(): BelongsTo
    {
        return $this->belongsTo(ProductReview::class, 'product_review_id');
    }

    /**
     * @return BelongsTo<Customer, $this>
     */
    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    public function reasonLabel(): string
    {
        return self::REASONS[$this->reason] ?? ucfirst(str_replace('_', ' ', $this->reason));
    }
}
