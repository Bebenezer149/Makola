<?php

namespace Tests\Feature;

use App\Models\AdminAccount;
use App\Models\CodDebtTransaction;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Payout;
use App\Models\PlatformVisit;
use App\Models\Product;
use App\Models\StoreReport;
use App\Models\User;
use App\Services\OrderPlacement;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as ClientRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_first_owner_can_register_once_through_web_with_allowlisted_account_sms(): void
    {
        $owner = $this->createUser('SELLER', 'owner@example.com');
        $owner->forceFill(['phone_number' => '0241234567'])->save();
        Config::set('admin.bootstrap_email', $owner->email);
        Config::set('admin.bootstrap_phone', '233241234567');

        $otp = null;
        Http::fake(function (ClientRequest $request) use (&$otp) {
            preg_match('/code is ([0-9]{6})/', $request->data()['messages'][0]['message'], $matches);
            $otp = $matches[1] ?? null;

            return Http::response(['status' => 'sent'], 200);
        });

        $this->getJson('/api/admin/bootstrap/status')
            ->assertOk()
            ->assertJsonPath('available', true);
        $this->postJson('/api/admin/bootstrap', [
            'email' => 'other@example.com',
            'password' => 'correct-password',
        ])->assertUnauthorized();
        $start = $this->postJson('/api/admin/bootstrap', [
            'email' => $owner->email,
            'password' => 'correct-password',
        ])->assertAccepted()->assertJsonStructure(['challenge_id']);

        $this->assertNotNull($otp);
        $verified = $this->postJson('/api/admin/bootstrap/verify', [
            'challenge_id' => $start->json('challenge_id'),
            'otp' => $otp,
        ])->assertCreated()
            ->assertJsonPath('admin.role', 'OWNER')
            ->assertJsonStructure(['token', 'admin' => ['role', 'user']]);

        $this->assertDatabaseHas('admin_accounts', ['user_id' => $owner->id, 'role' => 'OWNER']);
        $this->assertDatabaseHas('admin_bootstrap_states', ['id' => 1, 'consumed' => true]);
        $this->getJson('/api/admin/bootstrap/status')->assertJsonPath('available', false);
        $this->postJson('/api/admin/bootstrap', [
            'email' => $owner->email,
            'password' => 'correct-password',
        ])->assertConflict();

        Auth::forgetGuards();
        $this->withToken($verified->json('token'))->getJson('/api/admin/overview')->assertOk();
    }

    public function test_admin_sign_in_requires_sms_otp_and_consumes_the_challenge_once(): void
    {
        $user = $this->createUser('OWNER');
        AdminAccount::create(['user_id' => $user->id, 'role' => 'OWNER']);
        $regularToken = $user->createToken('vendor-token')->plainTextToken;
        $this->withToken($regularToken)->getJson('/api/admin/overview')->assertForbidden();
        $this->flushHeaders();
        Auth::forgetGuards();
        $otp = null;
        Http::fake(function (ClientRequest $request) use (&$otp) {
            preg_match('/code is ([0-9]{6})/', $request->data()['messages'][0]['message'], $matches);
            $otp = $matches[1] ?? null;

            return Http::response(['status' => 'sent'], 200);
        });

        $login = $this->postJson('/api/admin/login', [
            'email' => $user->email,
            'password' => 'correct-password',
        ])->assertAccepted()->assertJsonStructure(['challenge_id']);

        $this->assertNotNull($otp);
        $challengeId = $login->json('challenge_id');
        $verified = $this->postJson('/api/admin/login/verify', [
            'challenge_id' => $challengeId,
            'otp' => $otp,
        ])->assertOk()->assertJsonStructure(['token', 'admin' => ['role', 'user']]);

        $token = $verified->json('token');
        Auth::forgetGuards();
        $this->withToken($token)->getJson('/api/admin/overview')->assertOk();
        $this->postJson('/api/admin/login/verify', [
            'challenge_id' => $challengeId,
            'otp' => $otp,
        ])->assertUnprocessable();
    }

    public function test_regular_account_cannot_access_admin_api_and_suspension_revokes_existing_access(): void
    {
        $owner = $this->createUser('SELLER', 'owner@example.com');
        $ownerAdmin = AdminAccount::create(['user_id' => $owner->id, 'role' => 'OWNER']);
        $buyer = $this->createUser('BUYER', 'buyer@example.com');
        $buyerToken = $buyer->createToken('buyer')->plainTextToken;

        $this->withToken($buyerToken)->getJson('/api/admin/overview')->assertForbidden();

        Auth::forgetGuards();
        $ownerToken = $owner->createToken('admin-dashboard', ['admin'])->plainTextToken;
        $this->withToken($ownerToken)->getJson('/api/admin/overview')->assertOk();
        $this->withToken($ownerToken)->patchJson('/api/admin/users/'.$buyer->id.'/suspension', [
            'suspended' => true,
            'reason' => 'Repeated fraudulent orders',
        ])->assertOk();

        $this->assertDatabaseMissing('personal_access_tokens', ['tokenable_id' => $buyer->id]);
        $this->postJson('/api/buyer/login', [
            'phone_number' => $buyer->phone_number,
            'password' => 'correct-password',
        ])->assertUnauthorized();
        $this->actingAs($buyer->fresh(), 'sanctum')->getJson('/api/user')->assertForbidden();
        $this->assertDatabaseHas('users', ['id' => $buyer->id, 'suspension_reason' => 'Repeated fraudulent orders']);
        $this->assertDatabaseHas('admin_activity_logs', [
            'admin_account_id' => $ownerAdmin->id,
            'action' => 'account_suspended',
            'subject_id' => $buyer->id,
        ]);
    }

    public function test_admin_user_list_shows_store_links_and_exports_all_matching_accounts_as_csv(): void
    {
        $owner = $this->createUser('SELLER', 'owner@example.com');
        AdminAccount::create(['user_id' => $owner->id, 'role' => 'OWNER']);
        $seller = $this->createUser('SELLER', 'ama@example.com');
        $seller->forceFill([
            'first_name' => 'Ama',
            'last_name' => 'Mensah',
            'business_name' => 'Ama Textiles',
            'phone_number' => '0241234567',
            'link' => 'ama-textiles',
        ])->save();
        $buyer = $this->createUser('BUYER', 'buyer@example.com');
        $token = $owner->createToken('admin-dashboard', ['admin'])->plainTextToken;

        $users = $this->withToken($token)->getJson('/api/admin/users?search=Ama')
            ->assertOk();
        $sellerRow = collect($users->json('data'))->firstWhere('id', $seller->id);

        $this->assertSame('Ama', $sellerRow['first_name']);
        $this->assertSame('Mensah', $sellerRow['last_name']);
        $this->assertSame('Ama Textiles', $sellerRow['business_name']);
        $this->assertSame('0241234567', $sellerRow['phone_number']);
        $this->assertSame('ama-textiles', $sellerRow['link']);
        $this->assertNull(collect($users->json('data'))->firstWhere('id', $buyer->id));

        $export = $this->withToken($token)->get('/api/admin/users/export?search=Ama')
            ->assertOk()
            ->assertHeader('content-type', 'text/csv; charset=UTF-8');
        $csv = $export->streamedContent();

        $this->assertStringContainsString('Ama Textiles', $csv);
        $this->assertStringContainsString('0241234567', $csv);
        $this->assertStringContainsString(rtrim((string) config('app.frontend_url'), '/').'/store/ama-textiles', $csv);
        $this->assertStringNotContainsString('buyer@example.com', $csv);
    }

    public function test_owner_can_onboard_an_existing_account_after_phone_otp_verification(): void
    {
        $owner = $this->createUser('SELLER', 'owner@example.com');
        AdminAccount::create(['user_id' => $owner->id, 'role' => 'OWNER']);
        $newAdmin = $this->createUser('BUYER', 'analyst@example.com');
        $ownerToken = $owner->createToken('admin-dashboard', ['admin'])->plainTextToken;
        $otp = null;
        Http::fake(function (ClientRequest $request) use (&$otp) {
            preg_match('/code is ([0-9]{6})/', $request->data()['messages'][0]['message'], $matches);
            $otp = $matches[1] ?? null;

            return Http::response(['status' => 'sent'], 200);
        });

        $start = $this->withToken($ownerToken)->postJson('/api/admin/invitations', [
            'email' => $newAdmin->email,
            'phone' => $newAdmin->phone_number,
            'role' => 'ANALYST',
        ])->assertAccepted()->assertJsonStructure(['challenge_id']);
        $this->assertNotNull($otp);

        $this->postJson('/api/admin/invitations/verify', [
            'challenge_id' => $start->json('challenge_id'),
            'otp' => $otp,
        ])->assertCreated()->assertJsonPath('admin.role', 'ANALYST');
        $this->assertDatabaseHas('admin_accounts', ['user_id' => $newAdmin->id, 'role' => 'ANALYST']);
    }

    public function test_owner_can_verify_sellers_without_changing_buyer_phone_verification(): void
    {
        $owner = $this->createUser('SELLER', 'owner@example.com');
        AdminAccount::create(['user_id' => $owner->id, 'role' => 'OWNER']);
        $seller = $this->createUser('SELLER', 'seller@example.com');
        $buyer = $this->createUser('BUYER', 'buyer@example.com');
        $token = $owner->createToken('admin-dashboard', ['admin'])->plainTextToken;

        $this->withToken($token)->patchJson('/api/admin/users/'.$seller->id.'/verification', [
            'verified' => true,
        ])->assertOk();
        $this->assertDatabaseHas('users', ['id' => $seller->id, 'id_verified' => true]);
        $this->patchJson('/api/admin/users/'.$buyer->id.'/verification', [
            'verified' => true,
        ])->assertUnprocessable();
        $this->assertDatabaseHas('users', ['id' => $buyer->id, 'is_verified' => false]);
    }

    public function test_overview_separates_commission_accrual_from_cod_debt_collections(): void
    {
        $owner = $this->createUser('SELLER', 'owner@example.com');
        AdminAccount::create(['user_id' => $owner->id, 'role' => 'OWNER']);
        $seller = $this->createUser('SELLER', 'seller@example.com');
        $buyer = $this->createUser('BUYER', 'buyer@example.com');
        $order = Order::create([
            'vendor_id' => $seller->id,
            'buyer_id' => $buyer->id,
            'customer_name' => 'Buyer',
            'phone_number' => '0240000011',
            'delivery_to' => 'Accra',
            'additional_notes' => '',
            'status' => 'PENDING',
            'subtotal_amount' => 100,
            'commission_amount' => 5,
            'total_amount' => 105,
            'payment_method' => 'MOMO',
        ]);
        Payment::create([
            'order_id' => $order->id,
            'vendor_id' => $seller->id,
            'amount' => 105,
            'payment_method' => 'MOMO',
            'payment_purpose' => 'ORDER_TOTAL',
            'reference' => 'PAY-'.Str::random(12),
            'payment_status' => 'PAID',
        ]);
        Payment::create([
            'order_id' => null,
            'vendor_id' => $seller->id,
            'amount' => 2,
            'payment_method' => 'MOMO',
            'payment_purpose' => 'COD_DEBT_PAYMENT',
            'reference' => 'DEBT-'.Str::random(12),
            'payment_status' => 'PAID',
        ]);
        CodDebtTransaction::create([
            'vendor_id' => $seller->id,
            'order_id' => null,
            'payment_id' => null,
            'transaction_type' => 'COD_COMMISSION',
            'amount' => 7,
            'balance_after' => 7,
            'reference' => 'COD-'.Str::random(12),
        ]);
        Payout::create([
            'vendor_id' => $seller->id,
            'ledger_id' => 1,
            'payout_amount' => 100,
            'service_fee' => 3,
            'transfer_amount' => 97,
            'receiver' => 'Seller',
            'account_number' => '0240000011',
            'channel' => '1',
            'payout_status' => 'RELEASED',
            'reference' => 'OUT-'.Str::random(12),
            'idempotency_key' => Str::random(20),
        ]);
        PlatformVisit::create([
            'visitor_id' => 'same-visitor',
            'path' => '/',
        ]);
        PlatformVisit::create([
            'visitor_id' => 'same-visitor',
            'path' => '/marketplace',
        ]);

        $token = $owner->createToken('admin-dashboard', ['admin'])->plainTextToken;
        $response = $this->withToken($token)->getJson('/api/admin/overview?days=30')->assertOk();

        $response->assertJsonPath('visitors.unique', 1)
            ->assertJsonPath('visitors.all_time_unique', 1)
            ->assertJsonPath('visitors.events', 2)
            ->assertJsonPath('fees.online_buyer_fees_collected', 5)
            ->assertJsonPath('fees.payment_on_delivery_commissions_accrued', 7)
            ->assertJsonPath('fees.payout_fees_collected', 3)
            ->assertJsonPath('fees.cod_debt_payments_collected', 2)
            ->assertJsonPath('fees.commission_revenue', 15)
            ->assertJsonPath('fees.all_time_commission_revenue', 15);
    }

    public function test_platform_visit_tracking_records_safe_routes_and_deduplicates_reloads(): void
    {
        $payload = ['visitor_id' => 'visitor-1', 'path' => '/confirm-order/:token'];

        $this->postJson('/api/platform-visits', $payload)->assertNoContent();
        $this->postJson('/api/platform-visits', $payload)->assertNoContent();
        $this->postJson('/api/platform-visits', [
            'visitor_id' => 'visitor-1',
            'path' => '/confirm-order/private-token?secret=value',
        ])->assertUnprocessable();
        $this->postJson('/api/platform-visits', [
            'visitor_id' => 'visitor-1',
            'path' => '/confirm-order/private-token',
        ])->assertUnprocessable();

        $this->assertDatabaseCount('platform_visits', 1);
        $this->assertDatabaseHas('platform_visits', ['visitor_id' => 'visitor-1', 'path' => '/confirm-order/:token']);
    }

    public function test_admin_order_and_report_views_include_product_details(): void
    {
        $owner = $this->createUser('SELLER', 'owner@example.com');
        AdminAccount::create(['user_id' => $owner->id, 'role' => 'OWNER']);
        $seller = $this->createUser('SELLER', 'seller@example.com');
        $buyer = $this->createUser('BUYER', 'buyer@example.com');
        $product = Product::create([
            'vendor_id' => $seller->id,
            'product_name' => 'Kente Scarf',
            'description' => 'Handwoven scarf',
            'category' => 'Others',
            'price' => 100,
            'quantity' => 2,
            'img' => 'https://images.example.com/scarf.jpg',
            'status' => 'AVAILABLE',
        ]);
        $order = Order::create([
            'vendor_id' => $seller->id,
            'buyer_id' => $buyer->id,
            'customer_name' => 'Buyer',
            'phone_number' => '0240000011',
            'delivery_to' => 'Accra',
            'additional_notes' => '',
            'status' => 'PENDING',
            'total_amount' => 100,
            'payment_method' => 'MOMO',
        ]);
        OrderItem::create([
            'product_id' => $product->id,
            'order_id' => $order->id,
            'unit_price' => 100,
            'subtotal' => 100,
            'quantity' => 1,
        ]);
        StoreReport::create([
            'vendor_id' => $seller->id,
            'product_id' => $product->id,
            'type' => 'report',
            'reason' => 'other',
            'message' => 'Please review this listing.',
            'status' => 'open',
        ]);

        $this->withToken($owner->createToken('admin-dashboard', ['admin'])->plainTextToken)
            ->getJson('/api/admin/orders')
            ->assertOk()
            ->assertJsonPath('data.0.items.0.product.product_name', 'Kente Scarf')
            ->assertJsonMissingPath('data.0.order_confirmation_token');
        $this->getJson('/api/admin/reports')
            ->assertOk()
            ->assertJsonPath('data.0.product', 'Kente Scarf');
    }

    public function test_suspended_seller_storefronts_are_hidden_and_cannot_accept_orders(): void
    {
        $seller = $this->createUser('SELLER', 'seller@example.com');
        $seller->forceFill(['link' => 'suspended-store', 'suspended_at' => now()])->save();
        $buyer = $this->createUser('BUYER', 'buyer@example.com');
        $product = Product::create([
            'vendor_id' => $seller->id,
            'product_name' => 'Unavailable item',
            'description' => 'Not for sale',
            'category' => 'Others',
            'price' => 100,
            'quantity' => 1,
            'img' => 'https://images.example.com/item.jpg',
            'status' => 'AVAILABLE',
        ]);

        $this->getJson('/api/show-products?link=suspended-store')->assertNotFound();
        $this->getJson('/api/market-products')->assertJsonMissing(['product_name' => 'Unavailable item']);
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(OrderPlacement::class)->create([
            'customer_name' => 'Buyer',
            'phone_number' => '0240000011',
            'delivery_to' => 'Accra',
            'payment_method' => 'MOMO',
        ], [['product_id' => $product->id, 'quantity' => 1]], $buyer);
    }

    private function createUser(string $role, string $email = 'admin@example.com'): User
    {
        return User::create([
            'first_name' => 'Admin',
            'last_name' => 'User',
            'business_name' => 'Admin Store',
            'phone_number' => '024'.substr(hash('sha256', $email), 0, 7),
            'email' => $email,
            'role' => $role,
            'password' => Hash::make('correct-password'),
        ]);
    }

}
