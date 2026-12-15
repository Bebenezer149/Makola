<?php

namespace App\Http\Controllers;

use App\Models\Payment;
use App\Models\Product;
use App\Models\SharedCart;
use App\Models\User;
use App\Models\ResellerApplication;
use App\Models\ResellerProductListing;
use App\Services\OrderPlacement;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * "Buy for me": a shopper shares their cart and delivery details through a link,
 * and someone else pays for it. Paying places a normal order delivered to the requester.
 */
class SharedCartController extends Controller
{
    public function store(Request $request)
    {
        $validated = $request->validate([
            'store' => ['required', 'string', 'max:255'],
            'customer_name' => ['required', 'string', 'max:255'],
            'phone_number' => ['required', 'string', 'max:255'],
            'delivery_to' => ['required', 'string', 'max:255'],
            'additional_notes' => ['nullable', 'string', 'max:1000'],
            'message' => ['nullable', 'string', 'max:300'],
            'items' => ['required', 'array', 'min:1', 'max:100'],
            'items.*.product_id' => ['required', 'integer'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.reseller_listing_id' => ['sometimes', 'nullable', 'integer', 'exists:reseller_product_listings,id'],
        ]);

        $vendor = User::where('link', $validated['store'])->first();
        if (! $vendor) {
            return response()->json(['message' => 'Store not found'], 404);
        }

        $items = collect($validated['items'])->map(fn ($item) => [
            'product_id' => (int) $item['product_id'],
            'quantity' => (int) $item['quantity'],
            'reseller_listing_id' => isset($item['reseller_listing_id']) ? (int) $item['reseller_listing_id'] : null,
        ])->values();

        $products = Product::whereIn('id', $items->pluck('product_id'))
            ->get()
            ->keyBy('id');
        $listingIds = $items->pluck('reseller_listing_id')->filter();
        $listings = ResellerProductListing::whereIn('id', $listingIds)->where('reseller_id', $vendor->id)
            ->where('is_active', true)->get()->keyBy('id');

        foreach ($items as $item) {
            $product = $products[$item['product_id']] ?? null;
            $listing = $item['reseller_listing_id'] ? $listings->get($item['reseller_listing_id']) : null;
            $isOwn = $product && (int) $product->vendor_id === (int) $vendor->id && ! $item['reseller_listing_id'];
            $approved = $listing && ResellerApplication::where('enterprise_id', $product->vendor_id)
                ->where('reseller_id', $vendor->id)->where('status', 'APPROVED')->exists();
            if (! $product || (! $isOwn && (! $listing || (int) $listing->product_id !== (int) $product->id || ! $approved))) {
                throw ValidationException::withMessages(['items' => 'One or more products are not sold by this store.']);
            }
            if ($product->quantity < $item['quantity']) {
                throw ValidationException::withMessages(['items' => "Only {$product->quantity} {$product->product_name} left in stock."]);
            }
            if ($listing && (float) $listing->reseller_price < (float) $product->price) {
                throw ValidationException::withMessages(['items' => 'A supplier changed its price. Update this product in Stock Up before sharing the cart.']);
            }
        }

        $cart = SharedCart::create([
            'token' => Str::random(32),
            'vendor_id' => $vendor->id,
            'items' => $items->all(),
            'customer_name' => trim($validated['customer_name']),
            'phone_number' => trim($validated['phone_number']),
            'delivery_to' => trim($validated['delivery_to']),
            'additional_notes' => isset($validated['additional_notes']) ? trim($validated['additional_notes']) : null,
            'message' => isset($validated['message']) ? trim($validated['message']) : null,
            'expires_at' => now()->addDays(SharedCart::LIFETIME_DAYS),
        ]);

        return response()->json([
            'message' => 'Share this link with the person paying for your order.',
            'token' => $cart->token,
            'expires_at' => $cart->expires_at,
        ], 201);
    }

    /**
     * Public view for the payer. Prices and stock are always current; the requester's
     * phone number is never exposed. Checkout itself requires a signed-in buyer.
     */
    public function show(string $token)
    {
        $cart = SharedCart::where('token', $token)->with('vendor:id,business_name,link,profile_picture')->first();
        if (! $cart) {
            return response()->json(['message' => 'This link is not valid.'], 404);
        }

        $products = Product::whereIn('id', collect($cart->items)->pluck('product_id'))
            ->get()
            ->keyBy('id');
        $listings = ResellerProductListing::whereIn('id', collect($cart->items)->pluck('reseller_listing_id')->filter())
            ->where('reseller_id', $cart->vendor_id)->where('is_active', true)->get()->keyBy('id');

        $lines = collect($cart->items)->map(function (array $item) use ($products, $listings, $cart) {
            $product = $products[$item['product_id']] ?? null;
            $listing = isset($item['reseller_listing_id']) ? $listings->get($item['reseller_listing_id']) : null;
            if ($listing && ($listing->product_id != $product?->id || (float) $listing->reseller_price < (float) $product->price || ! ResellerApplication::where('enterprise_id', $product->vendor_id)->where('reseller_id', $cart->vendor_id)->where('status', 'APPROVED')->exists())) $listing = null;
            if ($product && (int) $product->vendor_id !== (int) $cart->vendor_id && ! $listing) $product = null;
            $stock = $product ? (int) $product->quantity : 0;
            $unitPrice = $listing ? (float) $listing->reseller_price : ($product ? (float) $product->price : 0.0);

            return [
                'product_id' => $item['product_id'],
                'product_name' => $product?->product_name ?? 'Removed product',
                'img' => $product?->img,
                'unit_price' => $unitPrice,
                'quantity' => $item['quantity'],
                'line_total' => $product ? round($unitPrice * $item['quantity'], 2) : 0.0,
                'available' => $product !== null && $product->status !== 'OUT_OF_STOCK' && $stock >= $item['quantity'],
                'stock' => $stock,
            ];
        });

        $subtotal = round($lines->sum('line_total'), 2);
        $fee = OrderPlacement::serviceFee($subtotal);

        return response()->json([
            'status' => $cart->isPaid() ? 'paid' : ($cart->isExpired() ? 'expired' : 'open'),
            'store' => [
                'name' => $cart->vendor?->business_name,
                'link' => $cart->vendor?->link,
                'profile_picture' => $cart->vendor?->profile_picture,
            ],
            'requester' => [
                'name' => $cart->customer_name,
                'delivery_to' => $cart->delivery_to,
            ],
            'message' => $cart->message,
            'items' => $lines->values(),
            'all_available' => $lines->every(fn ($line) => $line['available']),
            'subtotal' => $subtotal,
            'service_fee' => $fee,
            'total' => round($subtotal + $fee, 2),
            'expires_at' => $cart->expires_at,
        ]);
    }

    public function checkout(Request $request, string $token, OrderPlacement $placement)
    {
        $validated = $request->validate([
            'payer_name' => ['nullable', 'string', 'max:255'],
        ]);

        // One checkout per cart at a time, so two people paying at once can't create two orders.
        // A cache lock (not a DB transaction) avoids holding stock row locks during the Moolre call.
        try {
            return Cache::lock('shared-cart-checkout:'.$token, 30)->block(5, fn () => $this->placeSharedOrder($token, $validated, $placement, $request->user()));
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'This order is already being paid for. Please try again in a moment.'], 409);
        }
    }

    private function placeSharedOrder(string $token, array $validated, OrderPlacement $placement, User $buyer)
    {
        $cart = SharedCart::where('token', $token)->first();
        if (! $cart) {
            return response()->json(['message' => 'This link is not valid.'], 404);
        }
        if ($cart->isPaid()) {
            return response()->json(['message' => 'This order has already been paid for.'], 409);
        }
        if ($cart->isExpired()) {
            return response()->json(['message' => 'This link has expired. Ask for a new one.'], 410);
        }

        // A previous attempt that never got paid still holds stock; release it before retrying.
        // If its payment started recently it may still complete, so don't cancel it yet.
        if ($cart->order_id) {
            $paymentInProgress = Payment::where('order_id', $cart->order_id)
                ->where('payment_status', 'PENDING')
                ->where('created_at', '>=', now()->subMinutes(10))
                ->exists();

            if ($paymentInProgress) {
                return response()->json([
                    'message' => 'A payment for this order was started a few minutes ago. If you closed the payment page, try again in 10 minutes.',
                ], 409);
            }

            $placement->releaseReservation($cart->order_id);
        }

        $payer = isset($validated['payer_name']) ? trim($validated['payer_name']) : '';
        $note = trim(implode("\n", array_filter([
            $cart->additional_notes,
            'Buy for me: paid by '.($payer !== '' ? $payer : 'someone else').' on behalf of '.$cart->customer_name.'.',
        ])));

        [$response, $order] = $placement->placeAndPay([
            'customer_name' => $cart->customer_name,
            'phone_number' => $cart->phone_number,
            'delivery_to' => $cart->delivery_to,
            'store_id' => $cart->vendor_id,
            'additional_notes' => $note,
        ], $cart->items, $buyer);

        if ($order) {
            $cart->update(['order_id' => $order->id, 'payer_name' => $payer !== '' ? $payer : null]);
        }

        return $response;
    }
}
