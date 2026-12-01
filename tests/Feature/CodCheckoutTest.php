<?php

namespace Tests\Feature;

use App\Models\CodDebtTransaction;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CodCheckoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_cod_checkout_collects_the_full_total_at_handoff_without_online_payment(): void
    {
        Http::fake([
            '*/embed/link' => Http::response(['data' => ['authorization_url' => 'https://moolre.example/pay']], 200),
            '*/open/transact/status' => Http::response(['data' => ['txstatus' => 1]], 200),
            '*' => Http::response([], 200),
        ]);

        $seller = $this->createSeller(['id_verified' => true]);
        $buyer = $this->createBuyer();
        $product = $this->createProduct($seller);

        $checkout = $this->actingAs($buyer, 'sanctum')->postJson('/api/buyer/orders', [
            'delivery_to' => 'Accra',
            'additional_notes' => 'COD test',
            'payment_method' => 'CASH',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated();

        $order = Order::findOrFail($checkout->json('order.id'));
        $this->assertSame('0.90', $order->commission_amount);
        $this->assertSame('1.35', $order->cod_commission_owed);
        $this->assertSame('45.90', $order->cod_amount_due_at_handoff);
        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,
            'payment_method' => 'CASH',
            'payment_purpose' => 'COD_ORDER',
            'amount' => '45.90',
            'payment_status' => 'PENDING',
        ]);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/embed/link'));
        $this->assertDatabaseHas('users', [
            'id' => $seller->id,
            'cod_reserved_commission' => '1.35',
        ]);

        $payment = $order->payments()->firstOrFail();
        $codeResponse = $this->actingAs($buyer, 'sanctum')
            ->getJson('/api/buyer/orders/'.$order->id.'/handoff-code')
            ->assertOk();
        $this->assertSame('45.90', $codeResponse->json('amount_due_at_handoff'));
        $code = $codeResponse->json('code');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $this->assertSame(
            now()->addDay()->toDateTimeString(),
            $order->fresh()->handoff_code_expires_at->toDateTimeString(),
        );

        $this->actingAs($seller, 'sanctum')
            ->getJson('/api/orders')
            ->assertOk()
            ->assertJsonCount(1, 'order')
            ->assertJsonPath('order.0.status', 'PENDING');
        $this->getJson('/api/dashboard')
            ->assertOk()
            ->assertJsonPath('total_orders', 1)
            ->assertJsonPath('pending_orders', 1);

        $this->actingAs($seller, 'sanctum')->putJson('/api/update-status', [
            'id' => $order->id,
            'status' => 'CONFIRMED',
        ])->assertOk();

        $this->postJson('/api/orders/'.$order->id.'/cod-handoff', ['code' => $code])
            ->assertOk()
            ->assertJsonPath('order.status', 'DELIVERED');
        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'payment_status' => 'PAID']);

        $this->assertDatabaseHas('users', [
            'id' => $seller->id,
            'cod_debt_balance' => '-1.35',
            'cod_reserved_commission' => '0.00',
        ]);
        $this->assertDatabaseHas('cod_debt_transactions', [
            'vendor_id' => $seller->id,
            'order_id' => $order->id,
            'transaction_type' => 'COD_COMMISSION',
            'amount' => '1.35',
        ]);
        $this->postJson('/api/orders/'.$order->id.'/cod-handoff', ['code' => $code])
            ->assertUnprocessable();
    }

    public function test_cod_debt_payment_callback_settles_orderless_payment_and_duplicate_callbacks_are_idempotent(): void
    {
        Http::fake([
            '*/embed/link' => Http::response(['data' => ['authorization_url' => 'https://moolre.example/pay']], 200),
            '*/open/transact/status' => Http::response(['data' => ['txstatus' => 1]], 200),
            '*' => Http::response([], 200),
        ]);

        $seller = $this->createSeller(['cod_debt_balance' => -5.00]);

        $checkout = $this->actingAs($seller, 'sanctum')
            ->postJson('/api/cod-debt/payment')
            ->assertOk();
        $reference = $checkout->json('reference');
        $payment = Payment::where('reference', $reference)->firstOrFail();
        $this->assertNull($payment->order_id);

        $callback = ['data' => ['externalref' => $reference]];
        $this->postJson('/api/moolre/callback', $callback)->assertOk();
        $this->postJson('/api/moolre/callback', $callback)->assertOk();

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'payment_status' => 'PAID',
        ]);
        $this->assertDatabaseHas('users', [
            'id' => $seller->id,
            'cod_debt_balance' => '0.00',
            'cod_debt_payment_reserved' => '0.00',
        ]);
        $this->assertSame(1, CodDebtTransaction::where('reference', 'COD-PAYMENT-'.$payment->id)->count());
    }

    public function test_shared_cart_checkout_requires_a_signed_in_buyer(): void
    {
        $this->postJson('/api/shared-carts/untrusted-token/checkout', [])
            ->assertUnauthorized();
    }

    public function test_cod_checkout_rejects_small_subtotals_and_pauses_at_fifty_cedis_exposure(): void
    {
        Http::fake([
            '*/embed/link' => Http::response(['data' => ['authorization_url' => 'https://moolre.example/pay']], 200),
        ]);
        $seller = $this->createSeller(['id_verified' => true, 'cod_debt_balance' => -49.00]);
        $buyer = $this->createBuyer();
        $product = $this->createProduct($seller);

        $this->actingAs($buyer, 'sanctum')->postJson('/api/buyer/orders', [
            'delivery_to' => 'Accra',
            'payment_method' => 'CASH',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated();

        $this->getJson('/api/show-products?link=cod-seller')
            ->assertOk()
            ->assertJsonPath('cod_available', false);
        $this->actingAs($buyer, 'sanctum')->postJson('/api/buyer/orders', [
            'delivery_to' => 'Accra',
            'payment_method' => 'CASH',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('payment_method');

        $underThresholdSeller = $this->createSeller([
            'id_verified' => true,
            'cod_debt_balance' => -47.65,
            'phone_number' => '233200000104',
            'email' => 'cod-seller-under@example.com',
            'link' => 'cod-seller-under',
        ]);
        $underThresholdProduct = $this->createProduct($underThresholdSeller);
        $this->actingAs($buyer, 'sanctum')->postJson('/api/buyer/orders', [
            'delivery_to' => 'Accra',
            'payment_method' => 'CASH',
            'items' => [['product_id' => $underThresholdProduct->id, 'quantity' => 1]],
        ])->assertCreated();
        $this->getJson('/api/show-products?link=cod-seller-under')
            ->assertOk()
            ->assertJsonPath('cod_available', true);

        $underThresholdSeller->update(['cod_debt_balance' => -48.65]);
        $this->getJson('/api/show-products?link=cod-seller-under')
            ->assertOk()
            ->assertJsonPath('cod_available', false);
        $this->actingAs($buyer, 'sanctum')->postJson('/api/buyer/orders', [
            'delivery_to' => 'Accra',
            'payment_method' => 'CASH',
            'items' => [['product_id' => $underThresholdProduct->id, 'quantity' => 1]],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('payment_method');

        $underThresholdSeller->update(['cod_debt_balance' => 0, 'cod_reserved_commission' => 0]);
        $underThresholdProduct->update(['price' => 4000]);
        $this->actingAs($buyer, 'sanctum')->postJson('/api/buyer/orders', [
            'delivery_to' => 'Accra',
            'payment_method' => 'CASH',
            'items' => [['product_id' => $underThresholdProduct->id, 'quantity' => 1]],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('payment_method');

        $underThresholdProduct->update(['price' => 19]);

        $this->actingAs($buyer, 'sanctum')->postJson('/api/buyer/orders', [
            'delivery_to' => 'Accra',
            'payment_method' => 'CASH',
            'items' => [['product_id' => $underThresholdProduct->id, 'quantity' => 1]],
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('payment_method');
    }

    public function test_cod_checkout_does_not_depend_on_a_moolre_collection(): void
    {
        Http::fake([
            '*/embed/link' => function () {
                throw new ConnectionException('Moolre unavailable');
            },
        ]);
        $seller = $this->createSeller(['id_verified' => true]);
        $buyer = $this->createBuyer();
        $product = $this->createProduct($seller);

        $this->actingAs($buyer, 'sanctum')->postJson('/api/buyer/orders', [
            'delivery_to' => 'Accra',
            'payment_method' => 'CASH',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated();

        $this->assertDatabaseHas('orders', ['payment_method' => 'CASH', 'status' => 'PENDING']);
        $this->assertSame(1, $product->fresh()->quantity);
        $this->assertDatabaseHas('users', [
            'id' => $seller->id,
            'cod_reserved_commission' => '1.35',
        ]);
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/embed/link'));
    }

    public function test_seller_cancellation_releases_pending_cod_stock_and_commission_reservations(): void
    {
        Http::fake([
            '*/embed/link' => Http::response(['data' => ['authorization_url' => 'https://moolre.example/pay']], 200),
            '*/open/transact/status' => Http::response(['data' => ['txstatus' => 2]], 200),
            '*' => Http::response([], 200),
        ]);
        $seller = $this->createSeller(['id_verified' => true]);
        $buyer = $this->createBuyer();
        $product = $this->createProduct($seller);

        $checkout = $this->actingAs($buyer, 'sanctum')->postJson('/api/buyer/orders', [
            'delivery_to' => 'Accra',
            'payment_method' => 'CASH',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated();
        $order = Order::findOrFail($checkout->json('order.id'));
        $this->actingAs($seller, 'sanctum')->putJson('/api/update-status', [
            'id' => $order->id,
            'status' => 'CANCELLED',
        ])->assertOk();

        $this->assertDatabaseHas('orders', ['id' => $order->id, 'status' => 'CANCELLED']);
        $this->assertDatabaseHas('payments', [
            'order_id' => $order->id,
            'payment_purpose' => 'COD_ORDER',
            'payment_status' => 'PENDING',
        ]);
        $this->assertSame(2, $product->fresh()->quantity);
        $this->assertDatabaseHas('users', ['id' => $seller->id, 'cod_reserved_commission' => '0.00']);
    }

    public function test_handoff_code_is_unavailable_after_its_24_hour_expiry(): void
    {
        Http::fake([
            '*/embed/link' => Http::response(['data' => ['authorization_url' => 'https://moolre.example/pay']], 200),
            '*/open/transact/status' => Http::response(['data' => ['txstatus' => 1]], 200),
            '*' => Http::response([], 200),
        ]);
        $seller = $this->createSeller(['id_verified' => true]);
        $buyer = $this->createBuyer();
        $product = $this->createProduct($seller);

        $checkout = $this->actingAs($buyer, 'sanctum')->postJson('/api/buyer/orders', [
            'delivery_to' => 'Accra',
            'payment_method' => 'CASH',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated();
        $order = Order::findOrFail($checkout->json('order.id'));
        $this->travel(25)->hours();
        $this->actingAs($buyer, 'sanctum')
            ->getJson('/api/buyer/orders/'.$order->id.'/handoff-code')
            ->assertStatus(410);
    }

    public function test_seller_cancellation_releases_cod_debt_without_creating_a_commission_debt(): void
    {
        Http::fake([
            '*/embed/link' => Http::response(['data' => ['authorization_url' => 'https://moolre.example/pay']], 200),
            '*/open/transact/status' => Http::response(['data' => ['txstatus' => 1]], 200),
            '*' => Http::response([], 200),
        ]);
        $seller = $this->createSeller(['id_verified' => true]);
        $buyer = $this->createBuyer();
        $product = $this->createProduct($seller);

        $checkout = $this->actingAs($buyer, 'sanctum')->postJson('/api/buyer/orders', [
            'delivery_to' => 'Accra',
            'payment_method' => 'CASH',
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
        ])->assertCreated();
        $order = Order::findOrFail($checkout->json('order.id'));
        $payment = $order->payments()->firstOrFail();

        $this->actingAs($seller, 'sanctum')->putJson('/api/update-status', [
            'id' => $order->id,
            'status' => 'CANCELLED',
        ])->assertOk();

        $this->assertDatabaseHas('payments', ['id' => $payment->id, 'payment_status' => 'PENDING']);
        $this->assertDatabaseHas('users', [
            'id' => $seller->id,
            'cod_debt_balance' => '0.00',
            'cod_reserved_commission' => '0.00',
        ]);
        $this->assertDatabaseMissing('cod_debt_transactions', [
            'order_id' => $order->id,
            'transaction_type' => 'COD_COMMISSION',
        ]);
        $this->actingAs($buyer, 'sanctum')
            ->getJson('/api/buyer/orders/'.$order->id.'/handoff-code')
            ->assertStatus(410);
    }

    public function test_online_momo_earnings_offset_cod_debt_before_crediting_the_seller(): void
    {
        $seller = $this->createSeller(['cod_debt_balance' => -5.00]);
        $order = Order::create([
            'vendor_id' => $seller->id,
            'customer_name' => 'Buyer',
            'phone_number' => '233200000103',
            'delivery_to' => 'Accra',
            'additional_notes' => '',
            'payment_method' => 'MOMO',
            'status' => 'CONFIRMED',
            'subtotal_amount' => 45,
            'commission_amount' => 0.90,
            'total_amount' => 45.90,
            'order_confirmation_token' => 'cod-offset-order',
        ]);
        Payment::create([
            'order_id' => $order->id,
            'vendor_id' => $seller->id,
            'amount' => 45.90,
            'payment_method' => 'MOMO',
            'payment_purpose' => 'ORDER_TOTAL',
            'reference' => 'COD-OFFSET-PAYMENT',
            'payment_status' => 'PAID',
        ]);

        $this->actingAs($seller, 'sanctum')->putJson('/api/update-status', [
            'id' => $order->id,
            'status' => 'DELIVERED',
        ])->assertOk();

        $this->assertDatabaseHas('users', ['id' => $seller->id, 'cod_debt_balance' => '0.00']);
        $this->assertDatabaseHas('ledgers', ['vendor_id' => $seller->id, 'available_balance' => '40.00']);
        $this->assertDatabaseHas('cod_debt_transactions', [
            'order_id' => $order->id,
            'transaction_type' => 'ONLINE_EARNINGS_OFFSET',
            'amount' => '5.00',
        ]);
    }

    private function createSeller(array $attributes = []): User
    {
        return User::create(array_merge([
            'first_name' => 'COD',
            'last_name' => 'Seller',
            'business_name' => 'COD Seller',
            'link' => 'cod-seller',
            'phone_number' => '233200000101',
            'email' => 'cod-seller@example.com',
            'password' => Hash::make('seller-password'),
            'role' => 'SELLER',
        ], $attributes));
    }

    private function createBuyer(): User
    {
        return User::create([
            'first_name' => 'COD',
            'last_name' => 'Buyer',
            'phone_number' => '233200000102',
            'password' => Hash::make('buyer-password'),
            'role' => 'BUYER',
        ]);
    }

    private function createProduct(User $seller): Product
    {
        return Product::create([
            'vendor_id' => $seller->id,
            'product_name' => 'COD Product',
            'description' => 'Product used for COD tests',
            'category' => 'Others',
            'price' => 45,
            'quantity' => 2,
            'img' => 'placeholder',
            'status' => 'AVAILABLE',
        ]);
    }
}
