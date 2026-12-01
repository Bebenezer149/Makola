<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class BuyerOnboardingTest extends TestCase
{
    use RefreshDatabase;

    public function test_buyer_can_register_without_email_and_log_in_by_phone(): void
    {
        $registration = $this->postJson('/api/buyer/register', [
            'first_name' => 'Jamie',
            'last_name' => 'Buyer',
            'phone_number' => '233200000001',
            'password' => 'buyer-password',
        ])->assertCreated()
            ->assertJsonPath('user.role', 'BUYER')
            ->assertJsonPath('user.email', null)
            ->assertJsonPath('user.business_name', null);

        $this->assertDatabaseHas('users', [
            'phone_number' => '233200000001',
            'role' => 'BUYER',
            'email' => null,
            'business_name' => null,
        ]);

        $this->postJson('/api/buyer/login', [
            'phone_number' => '233200000001',
            'password' => 'buyer-password',
        ])->assertOk()
            ->assertJsonPath('user.id', $registration->json('user.id'));

        $this->postJson('/api/login', [
            'email' => 'jamie@example.com',
            'password' => 'buyer-password',
        ])->assertUnauthorized();

        $buyer = User::findOrFail($registration->json('user.id'));
        $this->actingAs($buyer, 'sanctum')
            ->getJson('/api/products')
            ->assertForbidden();

        $this->putJson('/api/update-profile', [
            'business_name' => 'Buyer should not have a business name',
        ])->assertUnprocessable();
        $this->assertDatabaseHas('users', [
            'id' => $buyer->id,
            'business_name' => null,
        ]);
    }

    public function test_buyer_checkout_saves_account_and_their_confirmation_link_is_retrievable(): void
    {
        Http::fake([
            '*/embed/link' => Http::response(['data' => ['authorization_url' => 'https://moolre.example/pay']], 200),
        ]);

        $buyer = User::create([
            'first_name' => 'Jamie',
            'last_name' => 'Buyer',
            'phone_number' => '233200000001',
            'password' => Hash::make('buyer-password'),
            'role' => 'BUYER',
        ]);
        $seller = User::create([
            'first_name' => 'Store',
            'last_name' => 'Owner',
            'business_name' => 'Store Owner',
            'link' => 'buyer-checkout-test-store',
            'phone_number' => '233200000002',
            'email' => 'seller@example.com',
            'password' => Hash::make('seller-password'),
            'role' => 'SELLER',
            'id_verified' => true,
        ]);
        $product = Product::create([
            'vendor_id' => $seller->id,
            'product_name' => 'Buyer Checkout Product',
            'description' => 'Product used for buyer checkout tests',
            'category' => 'Others',
            'price' => 45,
            'quantity' => 2,
            'img' => 'placeholder',
            'status' => 'AVAILABLE',
        ]);

        $checkout = $this->actingAs($buyer, 'sanctum')
            ->postJson('/api/buyer/orders', [
                'customer_name' => 'Untrusted Name',
                'phone_number' => '233200000099',
                'delivery_to' => 'Accra',
                'additional_notes' => 'Leave at reception',
                'payment_method' => 'CASH',
                'items' => [
                    ['product_id' => $product->id, 'quantity' => 1],
                ],
            ])->assertCreated();

        $order = Order::findOrFail($checkout->json('order.id'));
        $order->update(['status' => 'CONFIRMED']);
        Payment::where('order_id', $order->id)->update(['payment_status' => 'PAID']);

        $this->assertDatabaseHas('orders', [
            'id' => $order->id,
            'buyer_id' => $buyer->id,
            'customer_name' => 'Jamie Buyer',
            'phone_number' => '233200000001',
        ]);

        $history = $this->actingAs($buyer, 'sanctum')
            ->getJson('/api/buyer/orders')
            ->assertOk()
            ->assertJsonPath('orders.0.id', $order->id)
            ->assertJsonPath('orders.0.confirmation_url', rtrim((string) config('app.frontend_url'), '/').'/confirm-order/'.$order->order_confirmation_token);

        $history->assertJsonMissingPath('orders.0.order_confirmation_token');

        $otherBuyer = User::create([
            'first_name' => 'Other',
            'last_name' => 'Buyer',
            'phone_number' => '233200000003',
            'password' => Hash::make('buyer-password'),
            'role' => 'BUYER',
        ]);

        $this->actingAs($otherBuyer, 'sanctum')
            ->getJson('/api/buyer/orders')
            ->assertOk()
            ->assertJsonCount(0, 'orders');
    }
}
