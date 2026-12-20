<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ResellerApplication;
use App\Models\ResellerProductListing;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Places shopper orders for checkout and "Buy for me" shared carts.
 */
class OrderPlacement
{
    public function __construct(private PaymentService $payments) {}

    /**
     * @param  array{customer_name: string, phone_number: string, delivery_to: string, additional_notes?: ?string, payment_method?: string}  $details
     * @param  array<int, array{product_id: int, quantity: int}>  $items
     * @return array{0: JsonResponse, 1: ?Order}
     */
    public function placeAndPay(array $details, array $items, ?User $buyer = null): array
    {
        $order = $this->create($details, $items, $buyer);

        $order->load('vendor');
        if ($order->vendor?->store_type === 'ENTERPRISE') {
            try {
                $sms = \App\Services\MoolreService::sendMessage(
                    $order->vendor->phone_number,
                    'New order #'.$order->id.' from '.$order->customer_name.'. Please prepare it for delivery. Review the order in your Blue Space dashboard.',
                );
                if (! $sms instanceof \Illuminate\Http\Client\Response || ! $sms->successful()) {
                    \Illuminate\Support\Facades\Log::warning('Enterprise order preparation SMS failed.', ['order_id' => $order->id]);
                }
            } catch (\Illuminate\Http\Client\ConnectionException $exception) {
                \Illuminate\Support\Facades\Log::warning('Enterprise order preparation SMS failed.', ['order_id' => $order->id, 'exception' => $exception->getMessage()]);
            }
        }

        $isCod = $order->payment_method === 'CASH';
        if ($isCod) {
            $this->payments->notifyCodOrder($order);

            return [response()->json([
                'message' => 'Pay on Delivery order created. Pay the displayed total to the seller when your order arrives.',
                'order' => $order,
            ], 201), $order];
        }

        $paymentResponse = $this->payments->createPayment($order);

        if ($paymentResponse->getStatusCode() >= 400) {
            $this->releaseReservation($order->id);
            return [response()->json([
                'message' => 'Could not start payment for this order.',
                'payment_data' => $paymentResponse->getData(true),
            ], $paymentResponse->getStatusCode()), null];
        }

        return [response()->json([
            'message' => $isCod
                ? 'Order created. Pay the service fee to submit it to the seller.'
                : 'Order created. Complete payment to submit it to the seller.',
            'order' => $order,
            'payment_data' => $paymentResponse,
        ], 201), $order];
    }

    public function create(array $details, array $items, ?User $buyer = null): Order
    {
        return DB::transaction(function () use ($details, $items, $buyer) {
            // Collect the array into requested quantities and sum each item
            $requestedQuantities = collect($items)
                ->groupBy('product_id')
                ->map(fn ($lines) => $lines->sum('quantity'));

            $products = Product::whereIn('id', $requestedQuantities->keys())
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            if ($products->count() !== $requestedQuantities->count()) {
                throw ValidationException::withMessages(['items' => 'One or more products are no longer available.']);
            }

            $seller = User::whereKey($details['store_id'] ?? $products->first()->vendor_id)
                ->lockForUpdate()
                ->firstOrFail();
            if ($seller->role !== 'SELLER') {
                throw ValidationException::withMessages(['items' => 'This store is not available for checkout.']);
            }
            if ($seller->suspended_at) {
                throw ValidationException::withMessages(['items' => 'This store is currently unavailable.']);
            }
            $listingByProduct = collect($items)->keyBy('product_id')
                ->mapWithKeys(fn ($item, $id) => [$id => $item['reseller_listing_id'] ?? null]);
            $resellerListings = ResellerProductListing::whereIn('id', $listingByProduct->filter()->values())
                ->where('reseller_id', $seller->id)->where('is_active', true)->lockForUpdate()->get()->keyBy('product_id');
            foreach ($requestedQuantities as $productId => $quantity) {
                $product = $products[$productId];
                $listingId = $listingByProduct[$productId] ?? null;
                if ((int) $product->vendor_id === (int) $seller->id) {
                    if ($listingId) {
                        throw ValidationException::withMessages(['items' => 'A store product cannot use a reseller listing.']);
                    }
                    continue;
                }
                $listing = $resellerListings->get($productId);
                $approved = ResellerApplication::where('enterprise_id', $product->vendor_id)
                    ->where('reseller_id', $seller->id)->where('status', 'APPROVED')
                    ->whereHas('enterprise', fn ($query) => $query->where('store_type', 'ENTERPRISE')->whereNull('suspended_at'))
                    ->exists();
                if (! $listingId || ! $listing || (int) $listing->id !== (int) $listingId || ! $approved || $seller->store_type !== 'MICRO_STORE'
                    || (float) $listing->reseller_price < (float) $product->price) {
                    throw ValidationException::withMessages(['items' => 'This product is not available through your approved reseller listings.']);
                }
            }
            $isCod = ($details['payment_method'] ?? 'MOMO') === 'CASH';
            if ($isCod && $resellerListings->isNotEmpty()) {
                throw ValidationException::withMessages(['payment_method' => 'Pay on Delivery is not available for orders containing Stock Up products yet.']);
            }
            $subtotal = 0.0;
            foreach ($requestedQuantities as $productId => $quantity) {
                $unitPrice = $resellerListings->get($productId)?->reseller_price ?? $products[$productId]->price;
                $subtotal += (float) $unitPrice * $quantity;
            }
            $subtotal = round($subtotal, 2);

            if ($isCod) {
                if (! $buyer || $buyer->role !== 'BUYER') {
                    throw ValidationException::withMessages(['payment_method' => 'Sign in as a buyer to use Pay on Delivery.']);
                }

                $codDebt = app(CodDebtService::class);
                $codDebt->refreshEnabledState($seller);
                $seller->refresh();

                if (! $seller->cod_enabled) {
                    throw ValidationException::withMessages(['payment_method' => 'This seller is not eligible for Pay on Delivery.']);
                }

                if ($subtotal < 20.00) {
                    throw ValidationException::withMessages([
                        'payment_method' => 'Pay on Delivery is available for item subtotals of at least GH₵20.00.',
                    ]);
                }

                $commissionOwed = round($subtotal * 0.03, 2);
                $exposure = round(
                    abs(min(0, (float) $seller->cod_debt_balance))
                    + (float) $seller->cod_reserved_commission,
                    2,
                );
                $projectedExposure = round($exposure + $commissionOwed, 2);

                if ($projectedExposure > CodDebtService::DEBT_CAP) {
                    throw ValidationException::withMessages([
                        'payment_method' => 'This seller has reached the Pay on Delivery commission limit.',
                    ]);
                }
            } else {
                $commissionOwed = 0.0;
            }

            foreach ($requestedQuantities as $productId => $quantity) {
                if ($products[$productId]->quantity < $quantity) {
                    throw ValidationException::withMessages(['items' => "Insufficient stock for {$products[$productId]->product_name}."]);
                }
            }

            $commission = self::serviceFee($subtotal);
            $handoffCode = $isCod ? (string) random_int(100000, 999999) : null;
            $order = Order::create([
                'vendor_id' => $seller->id,
                'buyer_id' => $buyer?->id,
                'guest_access_token_hash' => $buyer || empty($details['guest_access_token']) ? null : hash('sha256', $details['guest_access_token']),
                'customer_name' => $details['customer_name'],
                'phone_number' => $details['phone_number'],
                'delivery_to' => $details['delivery_to'],
                'additional_notes' => $details['additional_notes'] ?? '',
                'payment_method' => $details['payment_method'] ?? 'MOMO',
                'status' => 'PENDING',
                'subtotal_amount' => $subtotal,
                'commission_amount' => $commission,
                'total_amount' => round($subtotal + $commission, 2),
                'cod_commission_owed' => $commissionOwed,
                'cod_amount_due_at_handoff' => $isCod ? round($subtotal + $commission, 2) : 0,
                'cod_commission_reserved' => $isCod,
                'handoff_code_hash' => $handoffCode ? hash('sha256', $handoffCode) : null,
                'handoff_code_encrypted' => $handoffCode ? Crypt::encryptString($handoffCode) : null,
                'handoff_code_expires_at' => $handoffCode ? now()->addDay() : null,
                'order_confirmation_token' => Str::random(32),
            ]);

            if ($isCod) {
                $seller->increment('cod_reserved_commission', $commissionOwed);
                $seller->refresh();
                $codDebt->refreshEnabledState($seller);
                Payment::create([
                    'order_id' => $order->id,
                    'vendor_id' => $order->vendor_id,
                    'amount' => $order->cod_amount_due_at_handoff,
                    'payment_method' => 'CASH',
                    'payment_purpose' => 'COD_ORDER',
                    'reference' => 'BS-COD-'.$order->id.'-'.strtoupper(Str::random(6)),
                    'payment_status' => 'PENDING',
                ]);
            }

            foreach ($requestedQuantities as $productId => $quantity) {
                $product = $products[$productId];
                $listing = $resellerListings->get($productId);
                $unitPrice = (float) ($listing?->reseller_price ?? $product->price);
                $lineSubtotal = round($unitPrice * $quantity, 2);
                $remainingQuantity = $product->quantity - $quantity;

                OrderItem::create([
                    'product_id' => $product->id,
                    'source_vendor_id' => $product->vendor_id,
                    'wholesale_unit_price' => $listing ? $product->price : null,
                    'reseller_margin' => $listing ? round($unitPrice - (float) $product->price, 2) : 0,
                    'order_id' => $order->id,
                    'unit_price' => $unitPrice,
                    'quantity' => $quantity,
                    'subtotal' => $lineSubtotal,
                ]);

                $product->update([
                    'quantity' => $remainingQuantity,
                    'status' => $remainingQuantity === 0 ? 'OUT_OF_STOCK' : 'AVAILABLE',
                ]);
            }

            return $order;
        }, 3);
    }

    /**
     * Blue Space's service fee paid by the customer: 2% of the subtotal, capped at GH₵ 5.
     */
    public static function serviceFee(float $subtotal): float
    {
        return min(round($subtotal * 0.02, 2), 5.00);
    }

    /**
     * Put an unpaid order's stock back and cancel it.
     */
    public function releaseReservation(int $orderId): void
    {
        DB::transaction(function () use ($orderId) {
            $order = Order::whereKey($orderId)->lockForUpdate()->firstOrFail();

            if ($order->status !== 'PENDING' || $order->payments()->where('payment_status', 'PAID')->exists()) {
                return;
            }

            $items = OrderItem::where('order_id', $order->id)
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
                        'status' => $remainingQuantity > 0 ? 'AVAILABLE' : 'OUT_OF_STOCK',
                    ]);
                }
            }

            app(CodDebtService::class)->releaseCodReservation($order);
            $order->update(['status' => 'CANCELLED']);
        });
    }
}
