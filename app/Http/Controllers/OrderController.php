<?php

namespace App\Http\Controllers;

use App\Models\Ledger;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductReview;
use App\Models\StoreReview;
use App\Models\User;
use App\Services\CodDebtService;
use App\Services\MoolreService;
use App\Services\OrderPlacement;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;

class OrderController extends Controller
{
    public function createOrder(Request $request)
    {
        $buyer = $request->user();
        if (! $buyer || $buyer->role !== 'BUYER') {
            return response()->json(['message' => 'Sign in as a buyer before checkout.'], 401);
        }

        return $this->processOrder($request, $buyer);
    }

    private function processOrder(Request $request, ?User $buyer = null)
    {

        $validated = $request->validate([

            'customer_name' => 'required|string|max:255',
            'phone_number' => 'required|string|max:255',
            'delivery_to' => 'required|string|max:255',
            'payment_method' => 'sometimes|required|string|in:MOMO,CASH',
            'guest_access_token' => 'nullable|string|min:32|max:128',
            'store_id' => 'sometimes|required|integer|exists:users,id',
            'additional_notes' => 'nullable|string|max:1000',
            'items' => 'required|array|min:1|max:100',
            'items.*.product_id' => 'required|integer|exists:products,id',
            'items.*.quantity' => 'required|integer|min:1',
            'items.*.reseller_listing_id' => 'sometimes|nullable|integer|exists:reseller_product_listings,id',
        ]);

        [$response] = app(OrderPlacement::class)->placeAndPay($validated, $validated['items'], $buyer);

        return $response;
    }

    public function createBuyerOrder(Request $request)
    {
       $buyer = $request->user();

       if ($buyer->role !== 'BUYER') {
           return response()->json(['message' => 'Forbidden.'], 403);
       }

       $request->merge([
           'customer_name' => trim($buyer->first_name.' '.$buyer->last_name),
           'phone_number' => $buyer->phone_number,
       ]);

       return $this->processOrder($request, $buyer);
    }

    public function createStoreOrder(Request $request)
    {
        $buyer = $request->user();
        if ($buyer && $buyer->role !== 'BUYER') {
            return response()->json(['message' => 'Forbidden.'], 403);
        }
        if (! $buyer && ! $request->filled('guest_access_token')) {
            return response()->json(['message' => 'Guest order access token is required.'], 422);
        }
        return $this->processOrder($request, $buyer);
    }

    public function fetchGuestOrders(Request $request)
    {
        $data = $request->validate([
            'phone_number' => 'required|string|max:20',
            'guest_access_token' => 'required|string|min:32|max:128',
        ]);
        $orders = Order::whereNull('buyer_id')->where('phone_number', $data['phone_number'])
            ->where('guest_access_token_hash', hash('sha256', $data['guest_access_token']))
            ->with('Items.product')->latest()->get();
        return response()->json(['orders' => $orders]);
    }

    public function fetchBuyerOrders(Request $request)
    {
       $buyer = $request->user();
       $orders = Order::where('buyer_id', $buyer->id)
           ->with('Items.product')
           ->latest()
           ->get();

       foreach ($orders as $order) {
           $confirmationUrl = null;
           if (
               $order->status === 'CONFIRMED'
               && $order->order_confirmation_token
               && ! $order->is_token_expired
           ) {
               $confirmationUrl = rtrim((string) config('app.frontend_url'), '/')
                   .'/confirm-order/'.$order->order_confirmation_token;
           }

           $order->makeHidden('order_confirmation_token');
           $order->setAttribute('confirmation_url', $confirmationUrl);
       }

       return response()->json([
           'message' => 'Buyer orders retrieved successfully.',
           'orders' => $orders,
       ]);
    }

    public function getBuyerConfirmationLink(Request $request, Order $order)
    {
        $order = DB::transaction(function () use ($request, $order) {
            $lockedOrder = Order::whereKey($order->id)
                ->where('buyer_id', $request->user()->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedOrder->payment_method !== 'MOMO'
                || $lockedOrder->status !== 'CONFIRMED'
                || ! $lockedOrder->payments()->where('payment_status', 'PAID')->exists()) {
                throw ValidationException::withMessages([
                    'order' => 'A delivery confirmation link is only available for confirmed, paid Mobile Money orders.',
                ]);
            }

            if (! $lockedOrder->order_confirmation_token || $lockedOrder->is_token_expired) {
                $lockedOrder->update([
                    'order_confirmation_token' => Str::random(48),
                    'is_token_expired' => false,
                ]);
            }

            return $lockedOrder->fresh();
        }, 3);

        return response()->json([
            'confirmation_url' => rtrim((string) config('app.frontend_url'), '/')
                .'/confirm-order/'.$order->order_confirmation_token,
        ]);
    }

    public function getBuyerHandoffCode(Request $request, Order $order)
    {
        if ((int) $order->buyer_id !== (int) $request->user()->id) {
            return response()->json(['message' => 'Order not found.'], 404);
        }

        if ($order->payment_method !== 'CASH' || ! in_array($order->status, ['PENDING', 'CONFIRMED'], true)) {
            return response()->json(['message' => 'The Pay on Delivery code is not available.'], 410);
        }

        $codOrderPayment = $order->payments()
            ->where('payment_purpose', 'COD_ORDER')
            ->where('payment_status', 'PENDING')
            ->latest()
            ->first();
        $feePayment = $order->payments()
            ->where('payment_purpose', 'COD_SERVICE_FEE')
            ->latest()
            ->first();

        if (! $codOrderPayment && $feePayment?->payment_status === 'PENDING') {
            return response()->json(['message' => 'Confirming your MoMo service-fee payment.'], 202);
        }

        if ((! $codOrderPayment && $feePayment?->payment_status !== 'PAID')
            || ! $order->handoff_code_encrypted
            || ! $order->handoff_code_expires_at
            || $order->handoff_code_expires_at->isPast()) {
            return response()->json(['message' => 'The Pay on Delivery code is not available.'], 410);
        }

        return response()->json([
            'order_id' => $order->id,
            'code' => Crypt::decryptString($order->handoff_code_encrypted),
            'expires_at' => $order->handoff_code_expires_at,
            'amount_due_at_handoff' => $order->cod_amount_due_at_handoff,
        ]);
    }

    public function verifyCodHandoff(Request $request, Order $order, \App\Services\CodDebtService $codDebt)
    {
        $validated = $request->validate(['code' => ['required', 'digits:6']]);

        $completed = DB::transaction(function () use ($request, $order, $validated, $codDebt) {
            $lockedOrder = Order::whereKey($order->id)
                ->where('vendor_id', $request->user()->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedOrder->payment_method !== 'CASH'
                || $lockedOrder->status !== 'CONFIRMED'
                || ! $lockedOrder->handoff_code_hash
                || ! $lockedOrder->handoff_code_expires_at
                || $lockedOrder->handoff_code_expires_at->isPast()
                || (
                    ! $lockedOrder->payments()
                    ->where('payment_purpose', 'COD_SERVICE_FEE')
                    ->where('payment_status', 'PAID')
                    ->exists()
                    && ! $lockedOrder->payments()
                        ->where('payment_purpose', 'COD_ORDER')
                        ->where('payment_status', 'PENDING')
                        ->exists()
                )) {
                throw ValidationException::withMessages([
                    'order' => 'This Pay on Delivery order is not eligible for handoff confirmation.',
                ]);
            }

            if (! hash_equals($lockedOrder->handoff_code_hash, hash('sha256', $validated['code']))) {
                throw ValidationException::withMessages(['code' => 'The handoff code is incorrect.']);
            }

            $lockedOrder->payments()
                ->where('payment_purpose', 'COD_ORDER')
                ->where('payment_status', 'PENDING')
                ->update(['payment_status' => 'PAID']);
            $codDebt->recordCodCompletion($lockedOrder);
            $lockedOrder->update([
                'status' => 'DELIVERED',
                'cod_commission_reserved' => false,
                'cod_completed_at' => now(),
                'handoff_code_hash' => null,
                'handoff_code_encrypted' => null,
            ]);

            return $lockedOrder->fresh();
        }, 3);

        return response()->json([
            'message' => 'Handoff confirmed. The COD order is marked delivered.',
            'order' => $completed,
        ]);
    }

    public function fetchOrders()
    {
        $foundOrder = Order::sellerVisible()
            ->where('vendor_id', auth()->id())
            ->with('Items.product:id,product_name,img')
            ->orderBy('created_at', 'desc')
            ->get();

        return response()->json([
            'message' => 'Orders retrieved successfully',
            'order' => $foundOrder
        ]);
    }

    public function fetchOneOrder(Request $request)
    {
        $id = $request->input('id');

        $foundOrder = Order::sellerVisible()
            ->where('vendor_id', auth()->id())
            ->where('id', $id)
            ->with('Items.product')
            ->firstOrFail();

        return response()->json([
            'message' => 'Found Order Successfully',
            'order_details' => $foundOrder
        ]);
    }

    public function regenerateConfirmationLink(Request $request, Order $order)
    {
        $order = DB::transaction(function () use ($request, $order) {
            $lockedOrder = Order::whereKey($order->id)
                ->where('vendor_id', $request->user()->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedOrder->payment_method !== 'MOMO'
                || $lockedOrder->status !== 'CONFIRMED'
                || $lockedOrder->is_token_expired
                || ! $lockedOrder->payments()->where('payment_status', 'PAID')->exists()) {
                throw ValidationException::withMessages([
                    'order' => 'A delivery confirmation link is only available for confirmed, paid Mobile Money orders.',
                ]);
            }

            $lockedOrder->update(['order_confirmation_token' => Str::random(32)]);

            return $lockedOrder->fresh();
        }, 3);

        $confirmationUrl = rtrim((string) config('app.frontend_url'), '/')
            .'/confirm-order/'.$order->order_confirmation_token;

        try {
            $sms = MoolreService::sendMessage(
                $order->phone_number,
                'Your delivery confirmation link for order #'.$order->id.' is '.$confirmationUrl
                    .'. Open it after your order arrives to confirm delivery or report a problem.',
            );
            $smsSent = $sms instanceof \Illuminate\Http\Client\Response && $sms->successful();
        } catch (ConnectionException $exception) {
            Log::warning('Regenerated order confirmation link SMS could not be sent.', [
                'order_id' => $order->id,
                'exception' => $exception->getMessage(),
            ]);
            $smsSent = false;
        }

        if (! $smsSent) {
            Log::warning('Regenerated order confirmation link SMS failed.', ['order_id' => $order->id]);
        }

        return response()->json([
            'message' => $smsSent
                ? 'A new delivery confirmation link was sent to the buyer.'
                : 'The link was regenerated, but the SMS could not be sent. Copy and share the link with the buyer.',
            'confirmation_url' => $confirmationUrl,
            'sms_sent' => $smsSent,
        ]);
    }

    public function updateOrder(Request $request)
    {
        $id = $request->input('id');
        $foundOrder = Order::findOrFail($id);
        if ($foundOrder->vendor_id !== auth()->id()) {
            return response()->json([
                'message' => 'Cannot update Order'
            ], 403);
        } else {
            $validated = $request->validate([
                'customer_name' => 'required|string|max:255',
                'phone_number' => 'required|string|max:255',
                'delivery_to' => 'required|string|max:255',
                'additional_notes' => 'required|string',
            ]);

            $foundOrder->update($validated);
            $foundOrder->load('Items.product');
            return response()->json([
                'message' => 'Order updated Successfully',
                'order_details' => $foundOrder
            ]);
        }
    }
    public function updateStatus(Request $request)
    {
        $validated = $request->validate([
            'id' => 'required|integer',
            'status' => 'required|in:PENDING,CONFIRMED,DELIVERED,CANCELLED',
            'estimated_ready_time' => 'required_if:status,CONFIRMED|nullable|string|max:120',
        ]);

        $allowedTransitions = [
            'PENDING' => ['CONFIRMED', 'CANCELLED'],
            'CONFIRMED' => ['DELIVERED', 'CANCELLED'],
            'DELIVERED' => [],
            'CANCELLED' => [],
        ];

        $foundOrder = DB::transaction(function () use ($request, $validated, $allowedTransitions) {
            $foundOrder = Order::where('vendor_id', $request->user()->id)
                ->lockForUpdate()
                ->findOrFail($validated['id']);

            $hasPaidPayment = $foundOrder->payments()->where('payment_status', 'PAID')->exists();
            $hasPendingCodOrder = $foundOrder->payment_method === 'CASH'
                && $foundOrder->payments()
                    ->where('payment_purpose', 'COD_ORDER')
                    ->where('payment_status', 'PENDING')
                    ->exists();
            if (! $hasPaidPayment && ! $hasPendingCodOrder) {
                throw ValidationException::withMessages([
                    'payment' => 'The order cannot be processed until payment is confirmed.',
                ]);
            }

            if (! in_array($validated['status'], $allowedTransitions[$foundOrder->status] ?? [], true)) {
                throw ValidationException::withMessages([
                    'status' => 'This order status transition is not allowed.',
                ]);
            }

            if ($validated['status'] === 'CANCELLED') {
                $items = OrderItem::where('order_id', $foundOrder->id)
                    ->lockForUpdate()
                    ->get();

                foreach ($items as $item) {
                    $product = Product::whereKey($item->product_id)
                        ->lockForUpdate()
                        ->first();

                    if ($product) {
                        $remainingQuantity = $product->quantity + $item->quantity;
                        $product->update([
                            'quantity' => $remainingQuantity,
                            'status' => 'AVAILABLE',
                        ]);
                    }
                }

                app(\App\Services\CodDebtService::class)->releaseCodReservation($foundOrder);
            }

            if ($validated['status'] === 'DELIVERED') {
                if ($foundOrder->payment_method === 'CASH') {
                    throw ValidationException::withMessages([
                        'status' => 'Pay on Delivery orders must be completed with the buyer handoff code.',
                    ]);
                }

                $foundOrder->update(['status' => 'DELIVERED']);
                app(CodDebtService::class)->applyOnlineEarnings(
                    (int) $foundOrder->vendor_id,
                    (float) $foundOrder->subtotal_amount,
                    (int) $foundOrder->id,
                );
            }

            if ($validated['status'] !== 'DELIVERED') {
                $foundOrder->update([
                    'status' => $validated['status'],
                    ...($validated['status'] === 'CONFIRMED' ? ['estimated_ready_time' => trim($validated['estimated_ready_time'])] : []),
                ]);
            }

            return $foundOrder;
        });

        $sms = null;

        if ($validated['status'] === 'CONFIRMED') {
            $readyTime = 'The seller estimates it will be ready for delivery: '.$foundOrder->estimated_ready_time.'.';
            $message = $foundOrder->payment_method === 'CASH'
                ? 'Your Pay on Delivery order #'.$foundOrder->id.' is confirmed. '.$readyTime.' Have the 6-digit handoff code ready and share it only with the seller when the order arrives.'
                : 'Hey there, your order #'.$foundOrder->id.' is confirmed. '.$readyTime.' Let us know when it arrives here '
                    .config('app.frontend_url').'/confirm-order/'.$foundOrder->order_confirmation_token
                    .' Thanks for buying from '.$request->user()->business_name;
            $sms = MoolreService::sendMessage($foundOrder->phone_number, $message);
        }

        return response()->json([
            'message' => 'Order status updated successfully',
            'order' => $foundOrder,
            'sms' => $sms,
        ]);
    }
    public function deleteOrder(Request $request)
    {
        $id = $request->input('id');
        $deleteOrder = Order::findOrFail($id);

        if ($deleteOrder->vendor_id !== auth()->id()) {
            return response()->json([
                'message' => 'Cannot delete order'
            ], 403);
        } else {
            DB::transaction(function () use ($deleteOrder) {
                OrderItem::where('order_id', $deleteOrder->id)->delete();
                $deleteOrder->delete();
            });

            return response()->json([
                'message' => 'Order deleted successfully'
            ]);
        }
    }

    public function getTokenAndUpdateStatus(Request $request)
    {
        $validated = $request->validate([
            'token' => 'required|string',
            'status' => 'required|string',
        ]);

        if ($validated['status'] !== 'DELIVERED') {
            return response()->json(['message' => "Couldn't update order"], 422);
        }

        [$foundOrder, $ledger] = DB::transaction(function () use ($validated, $request) {
            $foundOrder = Order::where('order_confirmation_token', $validated['token'])
                ->where('buyer_id', $request->user()->id)
                ->lockForUpdate()
                ->first();

            if (! $foundOrder) {
                throw ValidationException::withMessages([
                    'token' => 'Your order could not be found.',
                ]);
            }

            if (! $foundOrder->payments()->where('payment_status', 'PAID')->exists()) {
                throw ValidationException::withMessages([
                    'payment' => 'The order cannot be delivered until payment is confirmed.',
                ]);
            }

            if ($foundOrder->payment_method === 'CASH') {
                throw ValidationException::withMessages([
                    'payment' => 'Pay on Delivery orders must be completed with the buyer handoff code.',
                ]);
            }

            if ($foundOrder->status === 'DELIVERED') {
                $ledger = Ledger::where('vendor_id', $foundOrder->vendor_id)->first();
                return [$foundOrder, $ledger];
            }

            if ($foundOrder->status !== 'CONFIRMED') {
                throw ValidationException::withMessages([
                    'status' => 'Only confirmed orders can be marked as delivered.',
                ]);
            }

            $foundOrder->update(['status' => 'DELIVERED']);
            $resellerItems = OrderItem::where('order_id', $foundOrder->id)
                ->whereNotNull('wholesale_unit_price')->get();
            if ($resellerItems->isEmpty()) {
                app(CodDebtService::class)->applyOnlineEarnings(
                    (int) $foundOrder->vendor_id,
                    (float) $foundOrder->subtotal_amount,
                    (int) $foundOrder->id,
                );
            } else {
                $earnings = [];
                foreach ($resellerItems as $item) {
                    $enterpriseShare = round((float) $item->wholesale_unit_price * $item->quantity, 2);
                    $resellerShare = round((float) $item->reseller_margin * $item->quantity, 2);
                    $earnings[$item->source_vendor_id] = ($earnings[$item->source_vendor_id] ?? 0) + $enterpriseShare;
                    $earnings[$foundOrder->vendor_id] = ($earnings[$foundOrder->vendor_id] ?? 0) + $resellerShare;
                }
                $directSales = (float) OrderItem::where('order_id', $foundOrder->id)
                    ->whereNull('wholesale_unit_price')->sum('subtotal');
                $earnings[$foundOrder->vendor_id] = ($earnings[$foundOrder->vendor_id] ?? 0) + $directSales;
                foreach ($earnings as $sellerId => $amount) {
                    if ($amount > 0) {
                        app(CodDebtService::class)->applyOnlineEarnings(
                            (int) $sellerId,
                            (float) $amount,
                            (int) $foundOrder->id,
                            '-'.$sellerId,
                        );
                    }
                }
            }

            return [$foundOrder, Ledger::where('vendor_id', $foundOrder->vendor_id)->first()];
        });

        return response()->json([
            'message' => 'Order delivered successfully',
            'order' => $foundOrder,
            'ledger' => $ledger,
        ]);
    }

    public function getByToken(Request $request)
    {
        $token = $request->query('token');

        $order = is_string($token) && $token !== ''
            ? Order::where('order_confirmation_token', $token)
                ->where('is_token_expired', false)
                ->with('Items.product:id,product_name')
                ->first()
            : null;

        if ($order) {
            $review = StoreReview::visible()
                ->where('order_id', $order->id)
                ->first(['rating', 'comment', 'updated_at']);
            $productReviews = ProductReview::whereIn('order_item_id', $order->Items->pluck('id'))
                ->visible()
                ->get(['order_item_id', 'rating', 'comment'])
                ->mapWithKeys(fn (ProductReview $productReview) => [
                    $productReview->order_item_id => [
                        'rating' => $productReview->rating,
                        'comment' => $productReview->comment,
                    ],
                ]);

            $store = User::find($order->vendor_id, ['business_name', 'link']);

            $publicOrder = [
                'id' => $order->id,
                'status' => $order->status,
                'created_at' => $order->created_at,
                'total_amount' => $order->total_amount,
                'items' => $order->Items->map(fn (OrderItem $item) => [
                    'id' => $item->id,
                    'quantity' => $item->quantity,
                    'product' => $item->product ? [
                        'product_name' => $item->product->product_name,
                    ] : null,
                ])->values(),
            ];

            return response()->json([
                'order' => $publicOrder,
                'review' => $review,
                'product_reviews' => $productReviews,
                'store' => $store ? ['name' => $store->business_name, 'link' => $store->link] : null,
            ]);
        }
        return response()->json([
            'message' => "Couldn't find order"
        ], 404);
    }


    public function verifyTransactionToken(Request $request)
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        $validated = $request->validate([
            'token' => ['required', 'digits:6'],
            'order_id' => ['required', 'integer'],
        ]);

        $order = Order::whereKey($validated['order_id'])
            ->where('vendor_id', $user->id)
            ->where('payment_method', 'CASH')
            ->whereNull('handoff_code_hash')
            ->first();

        if (! $order) {
            return response()->json(['message' => 'Cash order not found.'], 404);
        }

        $cacheKey = 'confirmation_token_'.$order->id;
        $cachedToken = Cache::get($cacheKey);

        if (! is_string($cachedToken) && ! is_int($cachedToken)) {
            return response()->json(['message' => 'This token has expired.'], 410);
        }

        if (! hash_equals((string) $cachedToken, (string) $validated['token'])) {
            return response()->json(['message' => 'Invalid token.'], 422);
        }

        $result = DB::transaction(function () use ($order, $user) {
            $lockedOrder = Order::whereKey($order->id)
                ->where('vendor_id', $user->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedOrder->is_token_expired || ! in_array($lockedOrder->status, ['PENDING', 'CONFIRMED'], true)) {
                throw ValidationException::withMessages([
                    'order' => 'This order can no longer be completed with this token.',
                ]);
            }

            $payment = Payment::where('order_id', $lockedOrder->id)
                ->where('payment_method', 'CASH')
                ->lockForUpdate()
                ->first();

            if (! $payment) {
                throw ValidationException::withMessages([
                    'payment' => 'Payment cannot be found for this order.',
                ]);
            }

            if ($payment->payment_status !== 'PENDING') {
                throw ValidationException::withMessages([
                    'payment' => 'This cash payment has already been processed.',
                ]);
            }

            $ledger = Ledger::where('vendor_id', $lockedOrder->vendor_id)
                ->lockForUpdate()
                ->first();

            if (! $ledger) {
                $ledger = Ledger::create([
                    'vendor_id' => $lockedOrder->vendor_id,
                    'available_balance' => 0,
                    'payout_amount' => 0,
                    'status' => 'live',
                ]);
            }

            $payment->update(['payment_status' => 'PAID']);
            $lockedOrder->update([
                'status' => 'DELIVERED',
                'is_token_expired' => true,
            ]);
            $ledger->increment('available_balance', (float) $lockedOrder->subtotal_amount);

            return $lockedOrder->fresh();
        });

        Cache::forget($cacheKey);

        return response()->json([
            'message' => 'Cash payment verified and order marked as delivered.',
            'order' => $result,
        ]);
    }
}
