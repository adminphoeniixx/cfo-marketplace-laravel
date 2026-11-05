<?php

namespace App\Http\Controllers\Api\Customer;

use App\Http\Controllers\Controller;
use App\Http\Resources\Customer\ReviewResource;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductReview;
use App\Models\ReviewReport;
use App\Notifications\ReviewReported;
use App\Services\Notifier;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Ratings.
 *
 * Only people who bought the thing may rate it, and only once per product —
 * which is what makes the star average worth showing at all. The product's
 * cached `rating` is rewritten on every change, because that column is what
 * listing and search sort on.
 */
class ReviewController extends Controller
{
    use ScopesToCustomer;

    /** Published reviews for one product. Open to anyone. */
    public function index(Request $request, int $product): JsonResponse
    {
        $request->validate(['rating' => ['nullable', 'integer', 'min:1', 'max:5']]);

        $reviews = ProductReview::query()
            ->published()
            ->where('product_id', $product)
            ->when($request->integer('rating'), fn ($query, int $rating) => $query->where('rating', $rating))
            ->with('customer:id,first_name,last_name')
            ->orderByDesc('created_at')
            ->paginate($this->perPage($request))
            ->withQueryString();

        return response()->json(
            $reviews->through(fn (ProductReview $review) => new ReviewResource($review))->toArray()
        );
    }

    /** What this shopper has written, and what is still waiting to be rated. */
    public function mine(Request $request): JsonResponse
    {
        $customer = $this->customer($request);

        $written = $customer->reviews()->with('product:id,name,slug')->orderByDesc('created_at')->get();

        // Delivered lines with no review yet — the "rate this" pile.
        $orders = Order::query()
            ->where('customer_id', $customer->id)
            ->where('status', 'completed')
            ->with('items')
            ->get();

        $pending = [];

        foreach ($orders as $order) {
            foreach ($order->items as $item) {
                $productId = $item->product_id;

                if (! $productId
                    || isset($pending[$productId])
                    || $written->contains('product_id', $productId)) {
                    continue;
                }

                $pending[$productId] = [
                    'order_number' => $order->number,
                    'product_id' => $productId,
                    'name' => $item->name,
                    'delivered_at' => $order->delivered_at?->toIso8601String(),
                ];
            }
        }

        return response()->json([
            'written' => ReviewResource::collection($written),
            'pending' => array_values($pending),
        ]);
    }

    public function store(Request $request, int $product): JsonResponse
    {
        $customer = $this->customer($request);

        $data = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'title' => ['nullable', 'string', 'max:120'],
            'body' => ['nullable', 'string', 'max:2000'],
        ]);

        $model = Product::findOrFail($product);

        // The order this rating is entitled to: delivered, theirs, and with
        // this product on it.
        $order = Order::query()
            ->where('customer_id', $customer->id)
            ->where('status', 'completed')
            ->whereHas('items', fn ($query) => $query->where('product_id', $model->id))
            ->latest('delivered_at')
            ->first();

        if (! $order) {
            throw ValidationException::withMessages([
                'rating' => 'Only people who have received this item can rate it.',
            ]);
        }

        $existing = ProductReview::query()
            ->where('product_id', $model->id)
            ->where('customer_id', $customer->id)
            ->first();

        // A review staff took down stays down when its author edits it —
        // otherwise "edit and save" would undo every moderation decision.
        $status = $existing?->status === 'hidden' ? 'hidden' : 'published';

        $review = ProductReview::updateOrCreate(
            ['product_id' => $model->id, 'customer_id' => $customer->id],
            $data + ['order_id' => $order->id, 'is_verified' => true, 'status' => $status],
        );

        $model->refreshRating();

        return response()->json([
            'data' => new ReviewResource($review->load('customer:id,first_name,last_name')),
        ], 201);
    }

    /**
     * Flag somebody else's review for staff to look at.
     *
     * Reporting the same review again replaces the earlier reason rather than
     * adding a second vote, and a report on a review already dealt with
     * reopens it — the second person may have seen something the first did
     * not. The review stays up until somebody decides; one shopper's tap is
     * not a takedown.
     */
    public function report(Request $request, int $review): JsonResponse
    {
        $customer = $this->customer($request);

        $data = $request->validate([
            'reason' => ['required', 'string', Rule::in(array_keys(ReviewReport::REASONS))],
            'details' => ['nullable', 'string', 'max:1000'],
        ]);

        // Only what this shopper can actually see: a hidden review is not
        // there to report, and saying otherwise would confirm it exists.
        $model = ProductReview::query()->published()->findOrFail($review);

        if ($model->customer_id === $customer->id) {
            throw ValidationException::withMessages([
                'review' => 'This is your own review. You can edit or delete it instead.',
            ]);
        }

        $report = ReviewReport::updateOrCreate(
            ['product_review_id' => $model->id, 'customer_id' => $customer->id],
            [
                'reason' => $data['reason'],
                'details' => $data['details'] ?? null,
                'status' => 'open',
                'resolved_by' => null,
                'resolved_at' => null,
            ],
        );

        // Staff hear about the first report on a review, not every repeat of
        // it — a review that ten people flag is one job, not ten pings.
        if ($report->wasRecentlyCreated && $model->reports()->where('status', 'open')->count() === 1) {
            Notifier::send(new ReviewReported($model->load('product:id,name'), $report));
        }

        return response()->json([
            'reported' => true,
            'message' => 'Thanks — our team will take a look at this review.',
            'data' => [
                'id' => $report->id,
                'review_id' => $model->id,
                'reason' => $report->reason,
                'details' => $report->details,
                'status' => $report->status,
                'created_at' => $report->created_at?->toIso8601String(),
            ],
        ], $report->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(Request $request, int $review): JsonResponse
    {
        $model = $this->customer($request)->reviews()->findOrFail($review);
        $product = $model->product;

        $model->delete();
        $product?->refreshRating();

        return response()->json(['deleted' => true]);
    }
}
