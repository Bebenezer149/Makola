<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\ProductReview;
use App\Models\StoreReview;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class StoreReviewTest extends TestCase
{
    use RefreshDatabase;

    public function test_buyer_rates_a_delivered_order_and_can_update_it(): void
    {
        $vendor = $this->createVendor();
        $order = $this->paidOrder($vendor, 'DELIVERED', 'TOKEN001', 'Akosua Boatemaa Owusu');

        $this->postJson('/api/reviews', ['token' => 'TOKEN001', 'rating' => 4, 'comment' => 'Fast delivery, lovely scarf.'])
            ->assertCreated()
            ->assertJsonPath('review.rating', 4)
            ->assertJsonPath('review.reviewer_name', 'Akosua O.');

        $this->postJson('/api/reviews', ['token' => 'TOKEN001', 'rating' => 5, 'comment' => ''])
            ->assertOk()
            ->assertJsonPath('review.rating', 5)
            ->assertJsonPath('review.comment', null);

        $this->assertSame(1, StoreReview::count());
        $this->getJson('/api/order-confirmation?token=TOKEN001')->assertJsonPath('review.rating', 5);
        $this->assertSame($order->id, StoreReview::first()->order_id);
    }

    public function test_only_delivered_paid_orders_can_be_rated(): void
    {
        $vendor = $this->createVendor();
        $this->paidOrder($vendor, 'CONFIRMED', 'NOTYET01');

        $this->postJson('/api/reviews', ['token' => 'NOTYET01', 'rating' => 5])->assertUnprocessable();
        $this->postJson('/api/reviews', ['token' => 'NO-SUCH', 'rating' => 5])->assertNotFound();
        $this->postJson('/api/reviews', ['token' => 'NOTYET01', 'rating' => 6])->assertUnprocessable();

        $unpaid = $this->paidOrder($vendor, 'DELIVERED', 'UNPAID01');
        Payment::where('order_id', $unpaid->id)->update(['payment_status' => 'PENDING']);
        $this->postJson('/api/reviews', ['token' => 'UNPAID01', 'rating' => 5])->assertNotFound();

        $this->assertSame(0, StoreReview::count());
    }

    public function test_store_reviews_list_summary_and_hide_moderated_reviews(): void
    {
        $vendor = $this->createVendor();
        foreach ([5, 5, 4, 2] as $i => $rating) {
            $this->paidOrder($vendor, 'DELIVERED', "TOK{$i}");
            $this->postJson('/api/reviews', ['token' => "TOK{$i}", 'rating' => $rating, 'comment' => "Review {$i}"]);
        }
        StoreReview::where('rating', 2)->update(['is_hidden' => true]);

        $this->getJson('/api/stores/review-store/reviews?per_page=2')
            ->assertOk()
            ->assertJsonPath('summary.count', 3)
            ->assertJsonPath('summary.average', 4.7)
            ->assertJsonPath('summary.breakdown.5', 2)
            ->assertJsonPath('summary.breakdown.2', 0)
            ->assertJsonCount(2, 'reviews')
            ->assertJsonPath('reviews.0.products.0', 'Kente Scarf')
            ->assertJsonPath('has_more', true)
            ->assertJsonMissingPath('reviews.0.is_hidden');

        $this->getJson('/api/show-products?link=review-store')->assertJsonPath('rating.average', 4.7);
        $this->getJson('/api/stores/missing/reviews')->assertNotFound();
    }

    public function test_buyer_can_review_a_purchased_product_after_delivery_and_update_it(): void
    {
        $vendor = $this->createVendor();
        $order = $this->paidOrder($vendor, 'DELIVERED', 'PRODUCT01', 'Akosua Boatemaa Owusu');
        $item = $order->Items()->first();

        $this->postJson('/api/product-reviews', [
            'token' => 'PRODUCT01',
            'order_item_id' => $item->id,
            'rating' => 3,
            'comment' => 'Good quality and true to size.',
        ])->assertCreated()
            ->assertJsonPath('review.rating', 3)
            ->assertJsonPath('review.reviewer_name', 'Akosua O.');

        $this->postJson('/api/product-reviews', [
            'token' => 'PRODUCT01',
            'order_item_id' => $item->id,
            'rating' => 5,
            'comment' => '',
        ])->assertOk()
            ->assertJsonPath('review.rating', 5)
            ->assertJsonPath('review.comment', null);

        $this->assertSame(1, ProductReview::count());
        $this->getJson('/api/products/'.$item->product_id.'/reviews')
            ->assertOk()
            ->assertJsonPath('summary.average', 5)
            ->assertJsonPath('summary.count', 1)
            ->assertJsonCount(1, 'reviews');
        $this->getJson('/api/order-confirmation?token=PRODUCT01')
            ->assertJsonPath('product_reviews.'.$item->id.'.rating', 5);
    }

    public function test_product_reviews_require_a_delivered_paid_order_item(): void
    {
        $vendor = $this->createVendor();
        $order = $this->paidOrder($vendor, 'CONFIRMED', 'NOTDELIV1');
        $item = $order->Items()->first();

        $this->postJson('/api/product-reviews', [
            'token' => 'NOTDELIV1',
            'order_item_id' => $item->id,
            'rating' => 5,
        ])->assertUnprocessable();
        $order->update(['status' => 'DELIVERED']);
        $otherOrder = $this->paidOrder($vendor, 'DELIVERED', 'OTHERORD1');
        $this->postJson('/api/product-reviews', [
            'token' => 'NOTDELIV1',
            'order_item_id' => $otherOrder->Items()->first()->id,
            'rating' => 5,
        ])->assertNotFound();

        $this->assertSame(0, ProductReview::count());
    }

    private function createVendor(): User
    {
        return User::create([
            'first_name' => 'Ama', 'last_name' => 'Mensah', 'business_name' => 'Review Store', 'link' => 'review-store',
            'phone_number' => '0240000001', 'email' => 'seller@example.com', 'password' => Hash::make('password'),
        ]);
    }

    private function paidOrder(User $vendor, string $status, string $token, string $customer = 'Kofi Boateng'): Order
    {
        $product = Product::firstOrCreate(
            ['vendor_id' => $vendor->id, 'product_name' => 'Kente Scarf'],
            ['description' => '-', 'category' => 'Others', 'price' => 50, 'quantity' => 10, 'img' => 'https://images.example.com/p.jpg', 'status' => 'AVAILABLE']
        );
        $order = Order::create([
            'vendor_id' => $vendor->id, 'customer_name' => $customer, 'phone_number' => '0240000099', 'delivery_to' => 'Accra',
            'additional_notes' => '', 'payment_method' => 'MOMO', 'status' => $status,
            'subtotal_amount' => 50, 'commission_amount' => 1, 'total_amount' => 51, 'order_confirmation_token' => $token,
        ]);
        OrderItem::create(['order_id' => $order->id, 'product_id' => $product->id, 'unit_price' => 50, 'quantity' => 1, 'subtotal' => 50]);
        Payment::create(['order_id' => $order->id, 'vendor_id' => $vendor->id, 'amount' => 51, 'reference' => 'BS-'.$token, 'payment_status' => 'PAID']);

        return $order;
    }
}
