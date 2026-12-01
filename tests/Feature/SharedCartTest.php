<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\Payment;
use App\Models\Product;
use App\Models\SharedCart;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SharedCartTest extends TestCase
{
    use RefreshDatabase;

    public function test_shopper_shares_a_cart_and_the_payer_sees_it_without_the_requesters_phone(): void
    {
        $vendor = $this->createVendor();
        $scarf = $this->createProduct($vendor, 'Kente Scarf', 120, 5);

        $token = $this->postJson('/api/shared-carts', $this->sharePayload([
            ['product_id' => $scarf->id, 'quantity' => 1],
            ['product_id' => $scarf->id, 'quantity' => 1],
        ]))->assertCreated()->json('token');

        $this->assertSame(32, strlen($token));

        $this->getJson("/api/shared-carts/{$token}")
            ->assertOk()
            ->assertJsonPath('status', 'open')
            ->assertJsonPath('store.name', 'Ama Crafts')
            ->assertJsonPath('requester.name', 'Akosua Owusu')
            ->assertJsonPath('requester.delivery_to', 'Osu, Accra')
            ->assertJsonPath('message', 'Please help me pay, thank you!')
            ->assertJsonPath('items.0.quantity', 2)
            ->assertJsonPath('subtotal', 240)
            ->assertJsonPath('service_fee', 4.8)
            ->assertJsonPath('total', 244.8)
            ->assertJsonPath('all_available', true)
            ->assertJsonMissingPath('requester.phone_number');
    }

    public function test_payer_checkout_places_an_order_delivered_to_the_requester(): void
    {
        Http::fake(['*' => Http::response(['data' => ['authorization_url' => 'https://pay.example/abc']], 200)]);
        $vendor = $this->createVendor();
        $scarf = $this->createProduct($vendor, 'Kente Scarf', 120, 5);
        $token = $this->postJson('/api/shared-carts', $this->sharePayload([['product_id' => $scarf->id, 'quantity' => 2]]))->json('token');

        $buyer = $this->createBuyer();
        $this->actingAs($buyer, 'sanctum')->postJson("/api/shared-carts/{$token}/checkout", ['payer_name' => 'Uncle Kofi'])
            ->assertCreated()
            ->assertJsonPath('payment_data.original.moolre_response.data.authorization_url', 'https://pay.example/abc');

        $order = Order::firstOrFail();
        $this->assertSame('Akosua Owusu', $order->customer_name);
        $this->assertSame('0241234567', $order->phone_number);
        $this->assertSame('Osu, Accra', $order->delivery_to);
        $this->assertStringContainsString('paid by Uncle Kofi on behalf of Akosua Owusu', $order->additional_notes);
        $this->assertSame('240.00', $order->subtotal_amount);
        $this->assertSame(3, $scarf->fresh()->quantity);
        $this->assertDatabaseHas('shared_carts', ['token' => $token, 'order_id' => $order->id, 'payer_name' => 'Uncle Kofi']);

        // Once paid, the link shows as paid and can't be paid again.
        Payment::where('order_id', $order->id)->update(['payment_status' => 'PAID']);
        $this->getJson("/api/shared-carts/{$token}")->assertJsonPath('status', 'paid');
        $this->actingAs($buyer, 'sanctum')->postJson("/api/shared-carts/{$token}/checkout")->assertStatus(409);
        $this->assertSame(1, Order::count());
    }

    public function test_retrying_an_abandoned_payment_releases_the_earlier_reservation(): void
    {
        Http::fake(['*' => Http::response(['data' => ['authorization_url' => 'https://pay.example/abc']], 200)]);
        $vendor = $this->createVendor();
        $scarf = $this->createProduct($vendor, 'Kente Scarf', 120, 5);
        $token = $this->postJson('/api/shared-carts', $this->sharePayload([['product_id' => $scarf->id, 'quantity' => 2]]))->json('token');

        $buyer = $this->createBuyer();
        $this->actingAs($buyer, 'sanctum')->postJson("/api/shared-carts/{$token}/checkout")->assertCreated();
        // A retry straight away is refused while the first payment may still complete.
        $this->postJson("/api/shared-carts/{$token}/checkout")->assertStatus(409);
        $this->travel(11)->minutes();
        $this->postJson("/api/shared-carts/{$token}/checkout")->assertCreated();

        $this->assertSame(['CANCELLED', 'PENDING'], Order::orderBy('id')->pluck('status')->all());
        $this->assertSame(3, $scarf->fresh()->quantity);
    }

    public function test_sharing_rejects_other_stores_products_and_too_much_quantity(): void
    {
        $vendor = $this->createVendor();
        $mine = $this->createProduct($vendor, 'Kente Scarf', 120, 1);
        $other = User::create([
            'first_name' => 'Other', 'last_name' => 'Seller', 'business_name' => 'Other', 'link' => 'other-store',
            'phone_number' => '0240000002', 'email' => 'other@example.com', 'password' => Hash::make('password'),
        ]);
        $foreign = $this->createProduct($other, 'Foreign', 10, 5);

        $this->postJson('/api/shared-carts', $this->sharePayload([['product_id' => $foreign->id, 'quantity' => 1]]))
            ->assertUnprocessable();
        $this->postJson('/api/shared-carts', $this->sharePayload([['product_id' => $mine->id, 'quantity' => 2]]))
            ->assertUnprocessable();
        $this->assertSame(0, SharedCart::count());
    }

    public function test_expired_and_unknown_links(): void
    {
        $vendor = $this->createVendor();
        $scarf = $this->createProduct($vendor, 'Kente Scarf', 120, 5);
        $token = $this->postJson('/api/shared-carts', $this->sharePayload([['product_id' => $scarf->id, 'quantity' => 1]]))->json('token');

        $this->getJson('/api/shared-carts/not-a-real-token')->assertNotFound();

        $this->travel(SharedCart::LIFETIME_DAYS + 1)->days();
        $this->getJson("/api/shared-carts/{$token}")->assertJsonPath('status', 'expired');
        $this->actingAs($this->createBuyer(), 'sanctum')
            ->postJson("/api/shared-carts/{$token}/checkout")->assertStatus(410);
    }

    public function test_items_that_sold_out_since_sharing_are_flagged(): void
    {
        $vendor = $this->createVendor();
        $scarf = $this->createProduct($vendor, 'Kente Scarf', 120, 2);
        $token = $this->postJson('/api/shared-carts', $this->sharePayload([['product_id' => $scarf->id, 'quantity' => 2]]))->json('token');

        $scarf->update(['quantity' => 1]);

        $this->getJson("/api/shared-carts/{$token}")
            ->assertJsonPath('all_available', false)
            ->assertJsonPath('items.0.available', false)
            ->assertJsonPath('items.0.stock', 1);
    }

    private function sharePayload(array $items): array
    {
        return [
            'store' => 'ama-crafts',
            'customer_name' => 'Akosua Owusu',
            'phone_number' => '0241234567',
            'delivery_to' => 'Osu, Accra',
            'message' => 'Please help me pay, thank you!',
            'items' => $items,
        ];
    }

    private function createVendor(): User
    {
        return User::create([
            'first_name' => 'Ama', 'last_name' => 'Mensah', 'business_name' => 'Ama Crafts', 'link' => 'ama-crafts',
            'phone_number' => '0240000001', 'email' => 'ama@example.com', 'password' => Hash::make('password'),
            'role' => 'SELLER',
        ]);
    }

    private function createBuyer(): User
    {
        static $counter = 0;
        $counter++;

        return User::create([
            'first_name' => 'Shared',
            'last_name' => 'Buyer',
            'phone_number' => '23320000010'.(string) $counter,
            'password' => Hash::make('buyer-password'),
            'role' => 'BUYER',
        ]);
    }

    private function createProduct(User $vendor, string $name, float $price, int $stock): Product
    {
        return Product::create([
            'vendor_id' => $vendor->id, 'product_name' => $name, 'description' => '-', 'category' => 'Others',
            'price' => $price, 'quantity' => $stock, 'img' => 'https://images.example.com/p.jpg',
            'status' => $stock > 0 ? 'AVAILABLE' : 'OUT_OF_STOCK',
        ]);
    }
}
