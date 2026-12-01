<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OrderPaymentGateTest extends TestCase
{
    use RefreshDatabase;

    public function test_unpaid_order_is_hidden_and_cannot_be_confirmed_or_delivered(): void
    {
        $vendor = $this->createVendor();
        $order = $this->createOrder($vendor);
        $this->actingAs($vendor, 'sanctum');

        $this->getJson('/api/orders')
            ->assertOk()
            ->assertJsonCount(0, 'order');
        $this->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('total_orders', 0)
            ->assertJsonPath('pending_orders', 0);

        $this->putJson('/api/update-status', [
            'id' => $order->id,
            'status' => 'CONFIRMED',
        ])->assertUnprocessable();

        $this->postJson('/api/delivered', [
            'token' => $order->order_confirmation_token,
            'status' => 'DELIVERED',
        ])->assertUnprocessable();

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'PENDING',
        ]);
        $this->assertDatabaseCount('ledgers', 0);
    }

    public function test_paid_callback_exposes_order_and_delivery_credits_seller_once(): void
    {
        Http::fake([
            '*/open/transact/status' => Http::response(['data' => ['txstatus' => 1]], 200),
            '*' => Http::response([], 200),
        ]);

        $vendor = $this->createVendor();
        $order = $this->createOrder($vendor);
        $payment = $order->payments()->firstOrFail();
        $callback = [
            'data' => [
                'externalref' => $payment->reference,
                'txstatus' => 1,
            ],
        ];

        $this->postJson('/api/moolre/callback', $callback)->assertOk();
        $this->postJson('/api/moolre/callback', $callback)->assertOk();

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'payment_status' => 'PAID',
        ]);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'status' => 'PENDING',
        ]);
        // Two status verifications (one per callback) and a single seller SMS.
        Http::assertSentCount(3);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/open/transact/status')
            && $request->data()['id'] === $payment->reference
        );

        $this->actingAs($vendor, 'sanctum');
        $this->getJson('/api/orders')
            ->assertOk()
            ->assertJsonCount(1, 'order');
        $this->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('total_orders', 1)
            ->assertJsonPath('pending_orders', 1);

        $this->putJson('/api/update-status', [
            'id' => $order->id,
            'status' => 'CONFIRMED',
        ])->assertOk();

        $deliveryRequest = [
            'token' => $order->order_confirmation_token,
            'status' => 'DELIVERED',
        ];

        $this->postJson('/api/delivered', $deliveryRequest)->assertOk();
        $this->postJson('/api/delivered', $deliveryRequest)->assertOk();

        $this->assertDatabaseHas('ledgers', [
            'vendor_id' => $vendor->id,
            'available_balance' => '45.00',
        ]);
    }

    public function test_guest_checkout_is_rejected_and_legacy_cash_verification_cannot_complete_orders(): void
    {
        $vendor = $this->createVendor();
        $product = Product::create([
            'vendor_id' => $vendor->id,
            'product_name' => 'Cash Order Product',
            'description' => 'Product used for cash order tests',
            'category' => 'Others',
            'price' => 45,
            'quantity' => 2,
            'img' => 'placeholder',
            'status' => 'AVAILABLE',
        ]);

        $this->postJson('/api/create-order', [
            'customer_name' => 'Cash Buyer',
            'phone_number' => '233200000002',
            'delivery_to' => 'Accra',
            'additional_notes' => 'Cash order test',
            'payment_method' => 'CASH',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ])->assertUnauthorized();

        $this->actingAs($vendor, 'sanctum')
            ->postJson('/api/verify-transaction', [
                'order_id' => 999,
                'token' => '123456',
            ])
            ->assertNotFound();
    }

    public function test_seller_cannot_change_an_order_payment_method_after_checkout(): void
    {
        $vendor = $this->createVendor();
        $order = $this->createOrder($vendor);

        $this->actingAs($vendor, 'sanctum')->putJson('/api/update-order', [
            'id' => $order->id,
            'customer_name' => 'Buyer',
            'phone_number' => '233200000002',
            'delivery_to' => 'Accra',
            'additional_notes' => 'Updated note',
            'payment_method' => 'CASH',
        ])->assertOk();

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'payment_method' => 'MOMO',
        ]);
    }

    public function test_order_checkout_defaults_payment_method_to_momo(): void
    {
        Http::fake([
            '*/embed/link' => Http::response(['data' => ['authorization_url' => 'https://moolre.example/pay']], 200),
        ]);

        $vendor = $this->createVendor();
        $product = Product::create([
            'vendor_id' => $vendor->id,
            'product_name' => 'MOMO Default Product',
            'description' => 'Product used for MOMO default tests',
            'category' => 'Others',
            'price' => 45,
            'quantity' => 2,
            'img' => 'placeholder',
            'status' => 'AVAILABLE',
        ]);

        $buyer = $this->createBuyer();
        $this->actingAs($buyer, 'sanctum')->postJson('/api/create-order', [
            'customer_name' => 'MOMO Buyer',
            'phone_number' => '233200000002',
            'delivery_to' => 'Accra',
            'items' => [
                ['product_id' => $product->id, 'quantity' => 1],
            ],
        ])->assertCreated()
            ->assertJsonPath('order.payment_method', 'MOMO');

        $this->assertDatabaseHas('orders', [
            'customer_name' => 'MOMO Buyer',
            'payment_method' => 'MOMO',
        ]);
        $this->assertDatabaseHas('payments', [
            'payment_method' => 'MOMO',
            'payment_status' => 'PENDING',
        ]);
    }

    public function test_callback_status_is_verified_with_moolre_not_trusted_from_payload(): void
    {
        Http::fake([
            '*/open/transact/status' => Http::response(['data' => ['txstatus' => 0]], 200),
            '*' => Http::response([], 200),
        ]);

        $vendor = $this->createVendor();
        $order = $this->createOrder($vendor);
        $payment = $order->payments()->firstOrFail();

        $this->postJson('/api/moolre/callback', [
            'data' => [
                'externalref' => $payment->reference,
                'txstatus' => 1,
            ],
        ])->assertOk();

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'payment_status' => 'PENDING',
        ]);
    }

    public function test_callback_marks_payment_failed_when_moolre_reports_txstatus_two(): void
    {
        Http::fake([
            '*/open/transact/status' => Http::response(['data' => ['txstatus' => 2]], 200),
        ]);

        $vendor = $this->createVendor();
        $order = $this->createOrder($vendor);
        $payment = $order->payments()->firstOrFail();

        $this->postJson('/api/moolre/callback', [
            'data' => ['externalref' => $payment->reference],
        ])->assertOk();

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'payment_status' => 'FAILED',
        ]);
    }

    public function test_vendor_order_list_includes_items_with_product_names(): void
    {
        $vendor = $this->createVendor();
        $order = $this->createOrder($vendor);
        $order->payments()->update(['payment_status' => 'PAID']);
        $product = Product::create([
            'vendor_id' => $vendor->id,
            'product_name' => 'Kente Scarf',
            'description' => 'Handwoven',
            'price' => 45,
            'quantity' => 1,
            'img' => 'https://images.example.com/scarf.jpg',
            'status' => 'AVAILABLE',
        ]);
        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'unit_price' => 45,
            'subtotal' => 45,
            'quantity' => 1,
        ]);

        $this->actingAs($vendor, 'sanctum')
            ->getJson('/api/orders')
            ->assertOk()
            ->assertJsonPath('order.0.items.0.quantity', 1)
            ->assertJsonPath('order.0.items.0.product.product_name', 'Kente Scarf');
    }

    public function test_order_confirmation_returns_items_and_404s_for_unknown_token(): void
    {
        $vendor = $this->createVendor();
        $order = $this->createOrder($vendor);
        $product = Product::create([
            'vendor_id' => $vendor->id,
            'product_name' => 'Kente Scarf',
            'description' => 'Handwoven',
            'price' => 45,
            'quantity' => 1,
            'img' => 'https://images.example.com/scarf.jpg',
            'status' => 'AVAILABLE',
        ]);
        OrderItem::create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'unit_price' => 45,
            'subtotal' => 45,
            'quantity' => 1,
        ]);

        $this->getJson('/api/order-confirmation?token='.$order->order_confirmation_token)
            ->assertOk()
            ->assertJsonPath('order.items.0.quantity', 1)
            ->assertJsonPath('order.items.0.product.product_name', 'Kente Scarf');

        $this->getJson('/api/order-confirmation?token=missing')
            ->assertNotFound();
    }

    public function test_seller_can_regenerate_and_resend_a_paid_confirmed_momo_delivery_link(): void
    {
        Http::fake(['*' => Http::response(['status' => 1], 200)]);

        $vendor = $this->createVendor();
        $order = $this->createOrder($vendor);
        $oldToken = $order->order_confirmation_token;
        $order->update(['status' => 'CONFIRMED']);
        $order->payments()->update(['payment_status' => 'PAID']);

        $response = $this->actingAs($vendor, 'sanctum')
            ->postJson('/api/orders/'.$order->id.'/confirmation-link')
            ->assertOk()
            ->assertJsonPath('sms_sent', true);

        $newUrl = $response->json('confirmation_url');
        $this->assertNotSame($oldToken, $order->fresh()->order_confirmation_token);
        $this->assertSame(
            rtrim((string) config('app.frontend_url'), '/').'/confirm-order/'.$order->fresh()->order_confirmation_token,
            $newUrl,
        );
        $this->getJson('/api/order-confirmation?token='.$oldToken)->assertNotFound();
        $this->getJson('/api/order-confirmation?token='.$order->fresh()->order_confirmation_token)->assertOk();
        Http::assertSent(fn ($request) => str_contains($request->url(), '/open/sms/send')
            && str_contains($request->data()['messages'][0]['message'], $newUrl));

        $otherVendor = $this->createVendor('other-order-vendor@example.com', '233200000010');
        $this->actingAs($otherVendor, 'sanctum')
            ->postJson('/api/orders/'.$order->id.'/confirmation-link')
            ->assertNotFound();
    }

    public function test_seller_cannot_regenerate_a_delivery_link_for_an_unconfirmed_or_unpaid_order(): void
    {
        $vendor = $this->createVendor();
        $order = $this->createOrder($vendor);

        $this->actingAs($vendor, 'sanctum')
            ->postJson('/api/orders/'.$order->id.'/confirmation-link')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order');

        $order->update(['status' => 'CONFIRMED']);
        $this->postJson('/api/orders/'.$order->id.'/confirmation-link')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('order');
    }

    private function createVendor(string $email = 'order-vendor@example.com', string $phone = '233200000001'): User
    {
        return User::create([
            'first_name' => 'Order',
            'last_name' => 'Vendor',
            'link' => 'order-vendor',
            'business_name' => 'Order Vendor',
            'phone_number' => $phone,
            'email' => $email,
            'password' => Hash::make('password'),
            'role' => 'SELLER',
        ]);
    }

    private function createBuyer(): User
    {
        return User::create([
            'first_name' => 'MOMO',
            'last_name' => 'Buyer',
            'phone_number' => '233200000004',
            'password' => Hash::make('buyer-password'),
            'role' => 'BUYER',
        ]);
    }

    private function createOrder(User $vendor): Order
    {
        $order = Order::create([
            'vendor_id' => $vendor->id,
            'customer_name' => 'Buyer',
            'phone_number' => '233200000002',
            'delivery_to' => 'Accra',
            'additional_notes' => 'Leave at reception',
            'payment_method' => 'MOMO',
            'status' => 'PENDING',
            'subtotal_amount' => 45,
            'commission_amount' => 0,
            'total_amount' => 45,
            'order_confirmation_token' => 'order-token-123',
        ]);

        Payment::create([
            'order_id' => $order->id,
            'vendor_id' => $vendor->id,
            'amount' => 45,
            'payment_method' => 'MOMO',
            'reference' => 'BS-'.$order->id.'-PAYMENT',
            'payment_status' => 'PENDING',
        ]);

        return $order;
    }
}
