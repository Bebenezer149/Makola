<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\StoreEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class StoreInsightsTest extends TestCase
{
    use RefreshDatabase;

    public function test_tracking_records_events_dedupes_repeats_and_classifies_source(): void
    {
        $vendor = $this->createVendor();
        $product = $this->createProduct($vendor, 'Kente Scarf', 5);

        $view = ['store' => 'insights-store', 'event' => 'store_view', 'visitor_id' => 'visitor-1', 'referrer' => 'https://l.instagram.com/?u=x'];
        $this->postJson('/api/track', $view)->assertNoContent();
        $this->postJson('/api/track', $view)->assertNoContent();
        $this->postJson('/api/track', [
            'store' => 'insights-store', 'event' => 'product_view', 'product_id' => $product->id, 'visitor_id' => 'visitor-1', 'source' => 'whatsapp',
        ])->assertNoContent();

        $this->assertSame(1, StoreEvent::where('event_type', 'store_view')->count());
        $this->assertDatabaseHas('store_events', ['event_type' => 'store_view', 'source' => 'instagram']);
        $this->assertDatabaseHas('store_events', ['event_type' => 'product_view', 'product_id' => $product->id, 'source' => 'whatsapp']);
    }

    public function test_tracking_rejects_other_stores_products_and_ignores_the_sellers_own_visits(): void
    {
        $vendor = $this->createVendor();
        $other = User::create([
            'first_name' => 'Other', 'last_name' => 'Seller', 'business_name' => 'Other', 'link' => 'other-store',
            'phone_number' => '0240000002', 'email' => 'other@example.com', 'password' => Hash::make('password'),
        ]);
        $foreignProduct = $this->createProduct($other, 'Foreign', 1);

        $this->postJson('/api/track', [
            'store' => 'insights-store', 'event' => 'product_view', 'product_id' => $foreignProduct->id, 'visitor_id' => 'v',
        ])->assertUnprocessable();
        $this->postJson('/api/track', ['store' => 'missing', 'event' => 'store_view', 'visitor_id' => 'v'])->assertNotFound();

        $this->actingAs($vendor, 'sanctum')
            ->postJson('/api/track', ['store' => 'insights-store', 'event' => 'store_view', 'visitor_id' => 'v'])
            ->assertNoContent();

        $this->assertDatabaseCount('store_events', 0);
    }

    public function test_insights_summarise_traffic_products_and_suggest_restocking(): void
    {
        $vendor = $this->createVendor();
        $scarf = $this->createProduct($vendor, 'Kente Scarf', 5);
        $bracelet = $this->createProduct($vendor, 'Beaded Bracelet', 0);

        foreach (['a', 'b', 'c', 'd'] as $visitor) {
            $this->event($vendor, 'store_view', $visitor, null, 'whatsapp');
            $this->event($vendor, 'product_view', $visitor, $bracelet->id);
        }
        $this->event($vendor, 'product_view', 'a', $scarf->id);
        $this->event($vendor, 'add_to_cart', 'a', $scarf->id);
        $this->event($vendor, 'add_to_cart', 'b', $scarf->id);
        $this->paidOrder($vendor, $scarf, 2);

        $response = $this->actingAs($vendor, 'sanctum')
            ->getJson('/api/store-insights?days=7')
            ->assertOk()
            ->assertJsonPath('totals.store_views', 4)
            ->assertJsonPath('totals.unique_visitors', 4)
            ->assertJsonPath('totals.add_to_carts', 2)
            ->assertJsonPath('totals.orders', 1)
            ->assertJsonPath('totals.conversion_rate', 25)
            ->assertJsonPath('products.0.product_name', 'Beaded Bracelet')
            ->assertJsonPath('products.0.views', 4)
            ->assertJsonPath('products.1.units_sold', 2)
            ->assertJsonPath('sources.0.label', 'WhatsApp')
            ->assertJsonPath('funnel.1.visitors', 4)
            ->assertJsonPath('funnel.2.visitors', 2)
            ->assertJsonCount(7, 'daily');

        $titles = collect($response->json('insights'))->pluck('title');
        $this->assertContains('Restock Beaded Bracelet', $titles);
        $this->assertContains('Kente Scarf is your crowd favourite', $titles);
        $this->assertContains('Most shoppers come from WhatsApp', $titles);
    }

    public function test_insights_require_login_and_only_show_the_sellers_own_data(): void
    {
        $this->getJson('/api/store-insights')->assertUnauthorized();

        $vendor = $this->createVendor();
        StoreEvent::create(['vendor_id' => $vendor->id + 99, 'event_type' => 'store_view', 'visitor_id' => 'x', 'source' => 'direct']);

        $this->actingAs($vendor, 'sanctum')
            ->getJson('/api/store-insights')
            ->assertOk()
            ->assertJsonPath('totals.store_views', 0)
            ->assertJsonPath('insights.0.title', 'Get your first visitors');
    }

    private function createVendor(): User
    {
        return User::create([
            'first_name' => 'Insight', 'last_name' => 'Seller', 'business_name' => 'Insight Store', 'link' => 'insights-store',
            'phone_number' => '0240000001', 'email' => 'insights@example.com', 'password' => Hash::make('password'),
            'role' => 'SELLER',
        ]);
    }

    private function createProduct(User $vendor, string $name, int $stock): Product
    {
        return Product::create([
            'vendor_id' => $vendor->id, 'product_name' => $name, 'description' => 'Test', 'category' => 'Others',
            'price' => 50, 'quantity' => $stock, 'img' => 'https://images.example.com/p.jpg',
            'status' => $stock > 0 ? 'AVAILABLE' : 'OUT_OF_STOCK',
        ]);
    }

    private function event(User $vendor, string $type, string $visitor, ?int $productId = null, string $source = 'direct'): void
    {
        StoreEvent::create([
            'vendor_id' => $vendor->id, 'product_id' => $productId, 'event_type' => $type, 'visitor_id' => $visitor, 'source' => $source,
        ]);
    }

    private function paidOrder(User $vendor, Product $product, int $qty): void
    {
        $order = Order::create([
            'vendor_id' => $vendor->id, 'customer_name' => 'Buyer', 'phone_number' => '0240000099', 'delivery_to' => 'Accra',
            'additional_notes' => '-', 'payment_method' => 'MOMO', 'status' => 'PENDING',
            'subtotal_amount' => 100, 'commission_amount' => 2, 'total_amount' => 102, 'order_confirmation_token' => 'INSIGHTS',
        ]);
        OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'unit_price' => 50, 'quantity' => $qty, 'subtotal' => 100]);
        Payment::create(['order_id' => $order->id, 'vendor_id' => $vendor->id, 'amount' => 102, 'reference' => 'BS-INSIGHTS', 'payment_status' => 'PAID']);
    }
}
