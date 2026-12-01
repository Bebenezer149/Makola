<?php

namespace Tests\Feature;

use App\Models\Ledger;
use App\Models\Payout;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PayoutReconcileTest extends TestCase
{
    use RefreshDatabase;

    public function test_pending_transfer_is_not_refunded_and_is_later_released_by_the_scheduled_job(): void
    {
        Http::fake([
            '*/open/transact/transfer' => Http::response(['status' => 1, 'data' => ['txstatus' => 0]], 200),
            '*/open/transact/status' => Http::response(['status' => 1, 'code' => 'SS01', 'data' => ['txstatus' => 1]], 200),
        ]);
        [$vendor, $ledger] = $this->createVendorWithLedger(100);

        $this->actingAs($vendor, 'sanctum')->postJson('/api/transfer', [
            'amount' => 40,
            'receiver' => '0240000007',
            'channel' => 1,
            'idempotency_key' => 'pending-then-released',
        ])->assertStatus(202)->assertJsonPath('payout_status', 'PENDING');

        // Funds stay reserved while Moolre reports the transfer as pending.
        $this->assertDatabaseHas('ledgers', ['id' => $ledger->id, 'available_balance' => '60.00']);

        $this->travel(3)->minutes();
        $this->artisan('payouts:reconcile')->assertSuccessful();

        $this->assertDatabaseHas('payouts', ['vendor_id' => $vendor->id, 'payout_status' => 'RELEASED']);
        $this->assertDatabaseHas('ledgers', ['id' => $ledger->id, 'available_balance' => '60.00']);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/open/transact/status')
            && $request->hasHeader('X-API-KEY')
        );
    }

    public function test_scheduled_job_refunds_failed_transfers_and_leaves_unknown_ones_pending(): void
    {
        Http::fake([
            '*/open/transact/status' => Http::sequence()
                ->push(['status' => 1, 'code' => 'SS02', 'data' => ['txstatus' => 2]], 200)
                ->push(['status' => 0, 'code' => 'SS07', 'message' => 'Transaction not found', 'data' => null], 200),
        ]);
        [$vendor, $ledger] = $this->createVendorWithLedger(0);
        $failed = $this->createPendingPayout($vendor, $ledger, 'BS-FAILED', 30);
        $unknown = $this->createPendingPayout($vendor, $ledger, 'BS-UNKNOWN', 20);

        $this->travel(3)->minutes();
        $this->artisan('payouts:reconcile')->assertSuccessful();

        $this->assertSame('REFUNDED', $failed->fresh()->payout_status);
        $this->assertSame('PENDING', $unknown->fresh()->payout_status);
        $this->assertDatabaseHas('ledgers', ['id' => $ledger->id, 'available_balance' => '30.00']);
    }

    public function test_scheduled_job_skips_payouts_that_may_still_be_in_flight(): void
    {
        Http::fake();
        [$vendor, $ledger] = $this->createVendorWithLedger(0);
        $payout = $this->createPendingPayout($vendor, $ledger, 'BS-FRESH', 10);

        $this->artisan('payouts:reconcile')->assertSuccessful();

        Http::assertNothingSent();
        $this->assertSame('PENDING', $payout->fresh()->payout_status);
    }

    public function test_transfer_rejected_by_moolre_is_refunded_but_unknown_outcome_codes_stay_pending(): void
    {
        Http::fake([
            '*/open/transact/transfer' => Http::sequence()
                ->push(['status' => 0, 'code' => 'APY21', 'message' => 'Insufficient balance', 'data' => null], 200)
                ->push(['status' => 0, 'code' => 'TR01', 'message' => 'Processing', 'data' => null], 200),
        ]);
        [$vendor, $ledger] = $this->createVendorWithLedger(100);
        $this->actingAs($vendor, 'sanctum');

        $this->postJson('/api/transfer', [
            'amount' => 50, 'receiver' => '0240000007', 'channel' => 1, 'idempotency_key' => 'rejected',
        ])->assertUnprocessable()->assertJsonPath('payout_status', 'REFUNDED');

        $this->postJson('/api/transfer', [
            'amount' => 50, 'receiver' => '0240000007', 'channel' => 1, 'idempotency_key' => 'unknown-outcome',
        ])->assertStatus(202)->assertJsonPath('payout_status', 'PENDING');

        $this->assertDatabaseHas('ledgers', ['id' => $ledger->id, 'available_balance' => '50.00']);
    }

    private function createVendorWithLedger(float $balance): array
    {
        $vendor = User::create([
            'first_name' => 'Payout',
            'last_name' => 'Vendor',
            'link' => 'payout-vendor',
            'business_name' => 'Payout Vendor',
            'phone_number' => '233200000001',
            'email' => 'payout-vendor@example.com',
            'password' => Hash::make('password'),
            'role' => 'SELLER',
        ]);

        $ledger = Ledger::create([
            'vendor_id' => $vendor->id,
            'available_balance' => $balance,
            'payout_amount' => 0,
            'status' => 'live',
        ]);

        return [$vendor, $ledger];
    }

    private function createPendingPayout(User $vendor, Ledger $ledger, string $reference, float $amount): Payout
    {
        return Payout::create([
            'vendor_id' => $vendor->id,
            'ledger_id' => $ledger->id,
            'payout_amount' => $amount,
            'service_fee' => 0,
            'transfer_amount' => $amount,
            'receiver' => '0240000007',
            'account_number' => '0240000007',
            'channel' => '1',
            'payout_status' => 'PENDING',
            'reference' => $reference,
            'idempotency_key' => $reference,
        ]);
    }
}
