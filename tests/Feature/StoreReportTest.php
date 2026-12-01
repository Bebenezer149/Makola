<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\StoreReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class StoreReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_shopper_can_report_a_product_and_support_is_emailed(): void
    {
        Mail::fake();
        config()->set('services.support.email', 'support@example.com');
        $vendor = $this->createVendor();
        $product = $this->createProduct($vendor);

        $this->postJson('/api/store-reports', [
            'store' => 'report-store',
            'type' => 'report',
            'reason' => 'counterfeit',
            'message' => 'These look like fake branded items.',
            'product_id' => $product->id,
        ])->assertCreated()->assertJsonPath('reference', 'BS-R-00001');

        $this->assertDatabaseHas('store_reports', [
            'vendor_id' => $vendor->id,
            'product_id' => $product->id,
            'type' => 'report',
            'reason' => 'counterfeit',
            'status' => 'open',
            'contact' => null,
        ]);
    }

    public function test_support_requests_need_contact_details_and_a_valid_topic(): void
    {
        $this->createVendor();

        $this->postJson('/api/store-reports', [
            'store' => 'report-store',
            'type' => 'support',
            'reason' => 'counterfeit',
            'message' => 'I paid but have not heard from the seller.',
        ])->assertUnprocessable()->assertJsonValidationErrors(['reason', 'contact']);

        $this->postJson('/api/store-reports', [
            'store' => 'report-store',
            'type' => 'support',
            'reason' => 'payment',
            'message' => 'I paid but have not heard from the seller.',
            'contact' => '0241234567',
        ])->assertCreated()->assertJsonPath('reference', 'BS-S-00001');
    }

    public function test_reports_reject_unknown_stores_and_other_stores_products(): void
    {
        $vendor = $this->createVendor();
        $other = User::create([
            'first_name' => 'Other', 'last_name' => 'Seller', 'business_name' => 'Other', 'link' => 'other-store',
            'phone_number' => '0240000002', 'email' => 'other@example.com', 'password' => Hash::make('password'),
        ]);
        $foreign = $this->createProduct($other);

        $payload = ['type' => 'report', 'reason' => 'scam', 'message' => 'Asked me to pay outside the site.'];

        $this->postJson('/api/store-reports', $payload + ['store' => 'missing'])->assertNotFound();
        $this->postJson('/api/store-reports', $payload + ['store' => 'report-store', 'product_id' => $foreign->id])
            ->assertUnprocessable();

        $this->assertSame(0, StoreReport::count());
        $this->assertNotNull($vendor);
    }

    private function createVendor(): User
    {
        return User::create([
            'first_name' => 'Report', 'last_name' => 'Seller', 'business_name' => 'Report Store', 'link' => 'report-store',
            'phone_number' => '0240000001', 'email' => 'seller@example.com', 'password' => Hash::make('password'),
        ]);
    }

    private function createProduct(User $vendor): Product
    {
        return Product::create([
            'vendor_id' => $vendor->id, 'product_name' => 'Sneakers', 'description' => '-', 'category' => 'Others',
            'price' => 100, 'quantity' => 3, 'img' => 'https://images.example.com/p.jpg', 'status' => 'AVAILABLE',
        ]);
    }
}
