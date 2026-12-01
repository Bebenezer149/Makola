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
}
