<?php

namespace Tests\Feature;

use App\Models\AdminAccount;
use App\Models\StoreReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SellerReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_seller_report_is_saved_and_sms_is_sent_to_active_administrators(): void
    {
        Http::fake(['*' => Http::response(['status' => 'success'], 200)]);
        $seller = $this->createUser('SELLER', 'seller@example.com', '0240000001');
        $activeAdminOne = $this->createUser('ADMIN', 'admin-one@example.com', '0240000002');
        $activeAdminTwo = $this->createUser('ADMIN', 'admin-two@example.com', '0240000003');
        $inactiveAdmin = $this->createUser('ADMIN', 'inactive@example.com', '0240000004');

        AdminAccount::create(['user_id' => $activeAdminOne->id, 'role' => 'ADMIN', 'is_active' => true]);
        AdminAccount::create(['user_id' => $activeAdminTwo->id, 'role' => 'SUPPORT', 'is_active' => true]);
        AdminAccount::create(['user_id' => $inactiveAdmin->id, 'role' => 'ADMIN', 'is_active' => false]);

        $this->actingAs($seller, 'sanctum')
            ->postJson('/api/seller/reports', [
                'reason' => 'payments',
                'message' => 'My payout has not arrived and I need help.',
            ])
            ->assertCreated()
            ->assertJsonPath('reference', 'BS-R-00001');

        $this->assertDatabaseHas('store_reports', [
            'vendor_id' => $seller->id,
            'type' => 'seller_report',
            'reason' => 'payments',
            'contact' => '0240000001',
            'status' => 'open',
        ]);

        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => $request['messages'][0]['recipient'] === '0240000002');
        Http::assertSent(fn ($request) => $request['messages'][0]['recipient'] === '0240000003');
        Http::assertNotSent(fn ($request) => $request['messages'][0]['recipient'] === '0240000004');
    }

    public function test_seller_report_endpoint_requires_a_seller_and_valid_details(): void
    {
        $this->postJson('/api/seller/reports', [
            'reason' => 'payments',
            'message' => 'My payout has not arrived.',
        ])->assertUnauthorized();

        $buyer = $this->createUser('BUYER', 'buyer@example.com', '0240000005');
        $this->actingAs($buyer, 'sanctum')
            ->postJson('/api/seller/reports', [
                'reason' => 'payments',
                'message' => 'My payout has not arrived.',
            ])
            ->assertForbidden();

        $seller = $this->createUser('SELLER', 'seller-two@example.com', '0240000006');
        $this->actingAs($seller, 'sanctum')
            ->postJson('/api/seller/reports', [
                'reason' => 'invalid',
                'message' => 'Too short',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['reason', 'message']);

        $this->assertSame(0, StoreReport::count());
    }

    private function createUser(string $role, string $email, string $phone): User
    {
        return User::create([
            'first_name' => 'Test',
            'last_name' => $role,
            'business_name' => 'Test '.$role,
            'phone_number' => $phone,
            'role' => $role,
            'email' => $email,
            'password' => Hash::make('password'),
        ]);
    }
}
