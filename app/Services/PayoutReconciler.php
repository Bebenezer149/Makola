<?php

namespace App\Services;

use App\Models\Ledger;
use App\Models\Payout;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Maps Moolre transfer outcomes onto payouts.
 *
 * Moolre data.txstatus: 0 = pending, 1 = succeeded, 2 = failed. Only 2 (or a
 * transfer request Moolre rejected before starting it) may refund the ledger;
 * anything else stays PENDING until a later status check settles it.
 */
class PayoutReconciler
{
    // Moolre codes whose outcome is unknown and may still succeed (docs: "treat as pending, never resend").
    private const UNKNOWN_OUTCOME_CODES = [
        'PY01', 'PY02', 'TR01', 'TR02', 'TP11', 'TP18', 'APY10', 'APY16', 'ASL06', 'IS30', 'SYS500',
    ];

    public function __construct(private PaymentService $payments)
    {
    }

    public function outcomeFromResponse(Response $response, bool $isInitiation = false): string
    {
        if (! $response->successful()) {
            return 'PENDING';
        }

        $txstatus = $response->json('data.txstatus');
        $txstatus = is_int($txstatus) || is_string($txstatus) ? (string) $txstatus : null;

        if ($txstatus === '1') {
            return 'RELEASED';
        }

        if ($txstatus === '2') {
            return 'REFUNDED';
        }

        // A transfer request Moolre rejected outright (validation, insufficient float, ...)
        // was never sent, so its reserved funds can be returned.
        if ($isInitiation
            && (string) $response->json('status') === '0'
            && ! in_array($response->json('code'), self::UNKNOWN_OUTCOME_CODES, true)) {
            return 'REFUNDED';
        }

        return 'PENDING';
    }

    /**
     * Ask Moolre for the payout's current status and apply it.
     */
    public function reconcile(Payout $payout): string
    {
        if ($payout->payout_status !== 'PENDING' || ! $payout->reference) {
            return $payout->payout_status;
        }

        try {
            $response = $this->payments->checkTransferStatus($payout->reference);
        } catch (ConnectionException $exception) {
            Log::warning('Moolre payout status check failed.', [
                'payout_id' => $payout->id,
                'reference' => $payout->reference,
                'exception' => $exception->getMessage(),
            ]);

            return 'PENDING';
        }

        return $this->apply($payout->id, $this->outcomeFromResponse($response));
    }

    /**
     * Move a PENDING payout to its final status, returning reserved funds on failure.
     * Safe to call repeatedly: payouts that are already settled are left untouched.
     */
    public function apply(int $payoutId, string $outcome): string
    {
        return DB::transaction(function () use ($payoutId, $outcome) {
            $payout = Payout::whereKey($payoutId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($payout->payout_status !== 'PENDING') {
                return $payout->payout_status;
            }

            if ($outcome === 'RELEASED') {
                $payout->update(['payout_status' => 'RELEASED']);
                return 'RELEASED';
            }

            if ($outcome === 'REFUNDED') {
                $ledger = Ledger::whereKey($payout->ledger_id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $ledger->increment('available_balance', $payout->payout_amount);
                $payout->update(['payout_status' => 'REFUNDED']);
                return 'REFUNDED';
            }

            return 'PENDING';
        });
    }
}
