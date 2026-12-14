<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\StoreReview;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class StoreReviewController extends Controller
{
    /**
     * A buyer rates the seller of a delivered order. The order's private confirmation
     * token (sent to the buyer by SMS) proves they made the purchase. Submitting again
     * updates the existing rating.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'rating' => ['required', 'integer', 'between:1,5'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        $order = Order::paid()
            ->where('order_confirmation_token', $validated['token'])
            ->where('buyer_id', $request->user()->id)
            ->first();
        if (! $order) {
            return response()->json(['message' => 'We could not find this order.'], 404);
        }

        if ($order->status !== 'DELIVERED') {
            throw ValidationException::withMessages([
                'rating' => 'You can rate the seller once your order has been delivered.',
            ]);
        }

        $comment = isset($validated['comment']) ? trim($validated['comment']) : '';

        $review = StoreReview::updateOrCreate(
            ['order_id' => $order->id],
            [
                'vendor_id' => $order->vendor_id,
                'rating' => $validated['rating'],
                'comment' => $comment !== '' ? $comment : null,
                'reviewer_name' => StoreReview::displayName($order->customer_name),
            ]
        );

        return response()->json([
            'message' => 'Thanks for rating this seller!',
            'review' => $this->present($review),
        ], $review->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Public reviews for a store, newest first.
     */
    public function index(Request $request, string $store)
    {
        $vendor = User::where('link', $store)->first();
        if (! $vendor) {
            return response()->json(['message' => 'Store not found'], 404);
        }

        $reviews = StoreReview::visible()
            ->where('vendor_id', $vendor->id)
            ->with('order.Items.product:id,product_name')
            ->latest()
            ->paginate(min(max((int) $request->query('per_page', 5), 1), 20));

        return response()->json([
            'summary' => StoreReview::summaryFor($vendor->id),
            'reviews' => collect($reviews->items())->map(fn (StoreReview $review) => $this->present($review)),
            'has_more' => $reviews->hasMorePages(),
            'next_page' => $reviews->hasMorePages() ? $reviews->currentPage() + 1 : null,
        ]);
    }

    private function present(StoreReview $review): array
    {
        return [
            'id' => $review->id,
            'rating' => $review->rating,
            'comment' => $review->comment,
            'reviewer_name' => $review->reviewer_name,
            'created_at' => $review->created_at,
            'updated_at' => $review->updated_at,
            'products' => $review->relationLoaded('order')
                ? $review->order?->Items->map(fn ($item) => $item->product?->product_name)->filter()->values()
                : [],
        ];
    }
}
