<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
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

            if ($products->pluck('vendor_id')->unique()->count() !== 1) {
                throw ValidationException::withMessages(['items' => 'An order can contain products from only one store.']);
            }

            $seller = User::whereKey($products->first()->vendor_id)
                ->lockForUpdate()
                ->firstOrFail();
            if ($seller->suspended_at) {
                throw ValidationException::withMessages(['items' => 'This store is currently unavailable.']);
            }
            $isCod = ($details['payment_method'] ?? 'MOMO') === 'CASH';
            $subtotal = 0.0;
            foreach ($requestedQuantities as $productId => $quantity) {
                $subtotal += (float) $products[$productId]->price * $quantity;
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
                'vendor_id' => $products->first()->vendor_id,
                'buyer_id' => $buyer?->id,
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
                $lineSubtotal = round((float) $product->price * $quantity, 2);
                $remainingQuantity = $product->quantity - $quantity;

                OrderItem::create([
                    'product_id' => $product->id,
                    'order_id' => $order->id,
                    'unit_price' => $product->price,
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
