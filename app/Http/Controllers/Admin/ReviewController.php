<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ProductReview;
use App\Models\ReviewReport;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Review moderation.
 *
 * Shoppers report reviews from the app (`POST /api/customer/reviews/{id}/report`);
 * this is where somebody decides. "Remove" hides the review rather than
 * deleting it: the shopper keeps seeing their own words, nobody else does,
 * and a mistake can be undone with "Restore". The star average is rewritten
 * either way, because it counts published reviews only.
 */
class ReviewController extends Controller
{
    /** The three queues on the screen, reported-and-waiting first. */
    protected const VIEWS = ['reported', 'hidden', 'all'];

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'view' => ['nullable', Rule::in(self::VIEWS)],
            'search' => ['nullable', 'string', 'max:120'],
            'rating' => ['nullable', 'integer', 'min:1', 'max:5'],
        ]);

        $view = $filters['view'] ?? 'reported';

        $reviews = ProductReview::query()
            ->when($view === 'reported', fn (Builder $query) => $query->whereHas(
                'reports', fn (Builder $reports) => $reports->where('status', 'open')
            ))
            ->when($view === 'hidden', fn (Builder $query) => $query->where('status', 'hidden'))
            ->when($filters['rating'] ?? null, fn (Builder $query, int $rating) => $query->where('rating', $rating))
            ->when($filters['search'] ?? null, fn (Builder $query, string $term) => $query
                ->where(fn (Builder $inner) => $inner
                    ->whereLike('title', "%{$term}%", caseSensitive: false)
                    ->orWhereLike('body', "%{$term}%", caseSensitive: false)
                    ->orWhereHas('product', fn (Builder $product) => $product
                        ->whereLike('name', "%{$term}%", caseSensitive: false))))
            ->withCount(['reports as open_reports_count' => fn (Builder $query) => $query->where('status', 'open')])
            ->with([
                'product:id,name,slug',
                // withTrashed: a closed account's review is still somebody's
                // words, and staff need to see whose.
                'customer' => fn ($query) => $query->withTrashed()->select('id', 'first_name', 'last_name', 'email', 'deleted_at'),
                'reports' => fn ($query) => $query->latest()->with([
                    'customer' => fn ($inner) => $inner->withTrashed()->select('id', 'first_name', 'last_name', 'deleted_at'),
                    'resolver:id,name',
                ]),
            ])
            // Most-reported first in the queue: ten people flagging one review
            // is the one to look at before a single flag on another.
            ->when($view === 'reported', fn (Builder $query) => $query->orderByDesc('open_reports_count'))
            ->latest()
            ->paginate(20)
            ->withQueryString();

        return Inertia::render('admin/reviews/Index', [
            'reviews' => $reviews->through(fn (ProductReview $review) => $this->row($review)),
            'filters' => ['view' => $view] + $filters,
            'summary' => [
                'reported' => ProductReview::whereHas('reports', fn (Builder $query) => $query->where('status', 'open'))->count(),
                'open_reports' => ReviewReport::where('status', 'open')->count(),
                'hidden' => ProductReview::where('status', 'hidden')->count(),
                'published' => ProductReview::published()->count(),
            ],
        ]);
    }

    /** Take a review down. Every open report on it counts as acted on. */
    public function hide(Request $request, ProductReview $review): RedirectResponse
    {
        $review->forceFill(['status' => 'hidden'])->save();
        $this->closeReports($review, 'resolved', $request);
        $review->product?->refreshRating();

        return back()->with('success', 'Review removed. Shoppers no longer see it.');
    }

    /** Put a removed review back. */
    public function restore(ProductReview $review): RedirectResponse
    {
        $review->forceFill(['status' => 'published'])->save();
        $review->product?->refreshRating();

        return back()->with('success', 'Review restored.');
    }

    /** Leave the review up and clear the reports against it. */
    public function dismiss(Request $request, ProductReview $review): RedirectResponse
    {
        $count = $this->closeReports($review, 'dismissed', $request);

        return back()->with('success', $count === 1 ? 'Report dismissed. The review stays up.' : "{$count} reports dismissed. The review stays up.");
    }

    protected function closeReports(ProductReview $review, string $status, Request $request): int
    {
        return $review->reports()->where('status', 'open')->update([
            'status' => $status,
            'resolved_by' => $request->user()->id,
            'resolved_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    protected function row(ProductReview $review): array
    {
        $customer = $review->customer;

        return [
            'id' => $review->id,
            'rating' => (int) $review->rating,
            'title' => $review->title,
            'body' => $review->body,
            'status' => $review->status,
            'is_verified' => (bool) $review->is_verified,
            'created_at' => $review->created_at?->toIso8601String(),
            'product' => $review->product ? [
                'id' => $review->product->id,
                'name' => $review->product->name,
            ] : null,
            'author' => $customer ? [
                'id' => $customer->id,
                'name' => trim($customer->first_name.' '.$customer->last_name),
                'email' => $customer->email,
                'closed' => $customer->trashed(),
            ] : null,
            'open_reports_count' => (int) $review->getAttribute('open_reports_count'),
            'reports' => $review->reports->map(fn (ReviewReport $report) => [
                'id' => $report->id,
                'reason' => $report->reason,
                'reason_label' => $report->reasonLabel(),
                'details' => $report->details,
                'status' => $report->status,
                'reporter' => $report->customer
                    ? trim($report->customer->first_name.' '.$report->customer->last_name)
                    : 'A shopper',
                'resolved_by' => $report->resolver?->name,
                'resolved_at' => $report->resolved_at?->toIso8601String(),
                'created_at' => $report->created_at?->toIso8601String(),
            ])->values(),
        ];
    }
}
