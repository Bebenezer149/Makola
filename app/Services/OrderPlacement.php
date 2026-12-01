<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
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

        if ($order->payment_method === 'CASH') {
            $payment = Payment::create([
                'order_id' => $order->id,
                'vendor_id' => $order->vendor_id,
                'amount' => $order->total_amount,
                'reference' => 'BS-'.$order->id.'-'.strtoupper(Str::random(6)),
                'payment_method' => 'CASH',
                'payment_status' => 'PENDING',
            ]);
            $cashToken = (string) random_int(100000, 999999);
            Cache::put('confirmation_token_'.$order->id, $cashToken, now()->addDay());

            return [response()->json([
                'message' => 'Cash token stored',
                'token' => $cashToken,
                'payment' => $payment,
                'order' => $order,
            ]), $order];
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
            'message' => 'Order created. Complete payment to submit it to the seller.',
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

            foreach ($requestedQuantities as $productId => $quantity) {
                if ($products[$productId]->quantity < $quantity) {
                    throw ValidationException::withMessages(['items' => "Insufficient stock for {$products[$productId]->product_name}."]);
                }
            }

            $order = Order::create([
                'vendor_id' => $products->first()->vendor_id,
                'buyer_id' => $buyer?->id,
                'customer_name' => $details['customer_name'],
                'phone_number' => $details['phone_number'],
                'delivery_to' => $details['delivery_to'],
                'additional_notes' => $details['additional_notes'] ?? '',
                'payment_method' => $details['payment_method'] ?? 'MOMO',
                'status' => 'PENDING',
                'total_amount' => 0,
            ]);

            $total = 0;
            foreach ($requestedQuantities as $productId => $quantity) {
                $product = $products[$productId];
                $subtotal = round((float) $product->price * $quantity, 2);
                $remainingQuantity = $product->quantity - $quantity;

                OrderItem::create([
                    'product_id' => $product->id,
                    'order_id' => $order->id,
                    'unit_price' => $product->price,
                    'quantity' => $quantity,
                    'subtotal' => $subtotal,
                ]);

                $product->update([
                    'quantity' => $remainingQuantity,
                    'status' => $remainingQuantity === 0 ? 'OUT_OF_STOCK' : 'AVAILABLE',
                ]);
                $total += $subtotal;
            }

            $subtotal = round($total, 2);
            $commission = self::serviceFee($subtotal);
            $order->update([
                'subtotal_amount' => $subtotal,
                'commission_amount' => $commission,
                'total_amount' => round($subtotal + $commission, 2),
                'order_confirmation_token' => Str::random(32),
            ]);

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

            $order->update(['status' => 'CANCELLED']);
        });
    }
}
