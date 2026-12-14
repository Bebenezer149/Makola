<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductReview;
use App\Models\StoreReview;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ProductReviewController extends Controller
{
    public function store(Request $request)
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:64'],
            'order_item_id' => ['required', 'integer'],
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
                'rating' => 'You can rate products once your order has been delivered.',
            ]);
        }

        $orderItem = OrderItem::where('order_id', $order->id)
            ->whereKey($validated['order_item_id'])
            ->first();

        if (! $orderItem) {
            return response()->json(['message' => 'That product is not part of this order.'], 404);
        }

        $comment = isset($validated['comment']) ? trim($validated['comment']) : '';
        $review = ProductReview::updateOrCreate(
            ['order_item_id' => $orderItem->id],
            [
                'product_id' => $orderItem->product_id,
                'rating' => $validated['rating'],
                'comment' => $comment !== '' ? $comment : null,
                'reviewer_name' => StoreReview::displayName($order->customer_name),
            ]
        );

        return response()->json([
            'message' => 'Thanks for reviewing this product!',
            'review' => $this->present($review),
        ], $review->wasRecentlyCreated ? 201 : 200);
    }

    public function index(Request $request, Product $product)
    {
        $reviews = ProductReview::visible()
            ->where('product_id', $product->id)
            ->latest()
            ->paginate(min(max((int) $request->query('per_page', 5), 1), 20));

        return response()->json([
            'summary' => ProductReview::summaryFor($product->id),
            'reviews' => collect($reviews->items())->map(fn (ProductReview $review) => $this->present($review)),
            'has_more' => $reviews->hasMorePages(),
            'next_page' => $reviews->hasMorePages() ? $reviews->currentPage() + 1 : null,
        ]);
    }

    private function present(ProductReview $review): array
    {
        return [
            'id' => $review->id,
            'order_item_id' => $review->order_item_id,
            'rating' => $review->rating,
            'comment' => $review->comment,
            'reviewer_name' => $review->reviewer_name,
            'created_at' => $review->created_at,
            'updated_at' => $review->updated_at,
        ];
    }
}
