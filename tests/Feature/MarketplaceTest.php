<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class MarketplaceTest extends TestCase
{
    use RefreshDatabase;

    public function test_market_sellers_only_exposes_public_store_fields(): void
    {
        $seller = User::create([
            'first_name' => 'Ama', 'last_name' => 'Mensah', 'business_name' => 'Ama Crafts', 'link' => 'ama-crafts',
            'phone_number' => '0240000001', 'email' => 'ama@example.com', 'password' => Hash::make('password'),
        ]);
        Product::create([
            'vendor_id' => $seller->id, 'product_name' => 'Scarf', 'description' => '-', 'category' => 'Others',
            'price' => 10, 'quantity' => 1, 'img' => 'https://images.example.com/s.jpg', 'status' => 'AVAILABLE',
        ]);

        $response = $this->getJson('/api/market-sellers')
            ->assertOk()
            ->assertJsonPath('data.0.business_name', 'Ama Crafts')
            ->assertJsonPath('data.0.link', 'ama-crafts')
            ->assertJsonPath('data.0.available_products', 1);

        $this->assertSame(
            ['available_products', 'banner', 'business_name', 'id', 'link', 'profile_picture', 'rating_average', 'rating_count'],
            collect($response->json('data.0'))->keys()->sort()->values()->all()
        );
    }

    public function test_market_products_include_only_the_store_name_and_link(): void
    {
        $seller = User::create([
            'first_name' => 'Ama', 'last_name' => 'Mensah', 'business_name' => 'Ama Crafts', 'link' => 'ama-crafts',
            'phone_number' => '0240000001', 'email' => 'ama@example.com', 'password' => Hash::make('password'),
        ]);
        Product::create([
            'vendor_id' => $seller->id, 'product_name' => 'Scarf', 'description' => '-', 'category' => 'Others',
            'price' => 10, 'quantity' => 1, 'img' => 'https://images.example.com/s.jpg', 'status' => 'AVAILABLE',
        ]);

        $this->getJson('/api/market-products')
            ->assertOk()
            ->assertJsonPath('0.user.link', 'ama-crafts')
            ->assertJsonMissingPath('0.user.email')
            ->assertJsonMissingPath('0.user.phone_number');
    }

    public function test_stock_up_marketplace_exposes_active_enterprise_shops_and_available_products_only(): void
    {
        $enterprise = User::create([
            'first_name' => 'Ama', 'last_name' => 'Mensah', 'business_name' => 'Ama Wholesale',
            'role' => 'SELLER', 'store_type' => 'ENTERPRISE', 'link' => 'ama-wholesale',
            'banner' => 'https://images.example.com/ama-banner.jpg',
            'phone_number' => '0240000001', 'email' => 'ama@example.com', 'password' => Hash::make('password'),
        ]);
        $suspendedEnterprise = User::create([
            'first_name' => 'Kojo', 'last_name' => 'Mensah', 'business_name' => 'Suspended Wholesale',
            'role' => 'SELLER', 'store_type' => 'ENTERPRISE', 'link' => 'suspended-wholesale',
            'suspended_at' => now(), 'phone_number' => '0240000002', 'email' => 'kojo@example.com',
            'password' => Hash::make('password'),
        ]);
        $microStore = User::create([
            'first_name' => 'Esi', 'last_name' => 'Mensah', 'business_name' => 'Esi Store',
            'role' => 'SELLER', 'store_type' => 'MICRO_STORE', 'link' => 'esi-store',
            'phone_number' => '0240000003', 'email' => 'esi@example.com', 'password' => Hash::make('password'),
        ]);

        Product::create([
            'vendor_id' => $enterprise->id, 'product_name' => 'Bulk rice', 'description' => 'Rice',
            'category' => 'Food', 'price' => 100, 'quantity' => 4, 'img' => 'https://images.example.com/rice.jpg',
            'status' => 'AVAILABLE',
        ]);
        Product::create([
            'vendor_id' => $enterprise->id, 'product_name' => 'Unavailable stock', 'description' => '-',
            'category' => 'Food', 'price' => 20, 'quantity' => 0, 'img' => 'https://images.example.com/empty.jpg',
            'status' => 'AVAILABLE',
        ]);
        Product::create([
            'vendor_id' => $suspendedEnterprise->id, 'product_name' => 'Hidden stock', 'description' => '-',
            'category' => 'Food', 'price' => 20, 'quantity' => 2, 'img' => 'https://images.example.com/hidden.jpg',
            'status' => 'AVAILABLE',
        ]);
        Product::create([
            'vendor_id' => $microStore->id, 'product_name' => 'Micro-store item', 'description' => '-',
            'category' => 'Food', 'price' => 20, 'quantity' => 2, 'img' => 'https://images.example.com/micro.jpg',
            'status' => 'AVAILABLE',
        ]);

        $response = $this->getJson('/api/stock-up/marketplace')
            ->assertOk()
            ->assertJsonPath('data.0.business_name', 'Ama Wholesale')
            ->assertJsonPath('data.0.banner', 'https://images.example.com/ama-banner.jpg')
            ->assertJsonPath('data.0.stock_up_products', 1)
            ->assertJsonPath('data.0.products.0.product_name', 'Bulk rice')
            ->assertJsonMissing(['business_name' => 'Suspended Wholesale'])
            ->assertJsonMissing(['business_name' => 'Esi Store'])
            ->assertJsonMissing(['product_name' => 'Unavailable stock'])
            ->assertJsonMissing(['email' => 'ama@example.com'])
            ->assertJsonMissing(['phone_number' => '0240000001']);
    }
}
