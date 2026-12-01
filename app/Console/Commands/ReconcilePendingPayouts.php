<?php

namespace App\Console\Commands;

use App\Models\Payout;
use App\Services\PayoutReconciler;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class ReconcilePendingPayouts extends Command
{
    protected $signature = 'payouts:reconcile
        {--min-age=2 : Minutes a payout must have been pending before it is checked}
        {--limit=100 : Maximum number of payouts to check per run}';

    protected $description = 'Check pending Moolre payouts and settle them as released or refunded';

    public function handle(PayoutReconciler $reconciler): int
    {
        // The min-age gap keeps us from racing a transfer request that is still in flight.
        $payouts = Payout::where('payout_status', 'PENDING')
            ->whereNotNull('reference')
            ->where('created_at', '<=', now()->subMinutes((int) $this->option('min-age')))
            ->orderBy('id')
            ->limit((int) $this->option('limit'))
            ->get();

        $counts = ['RELEASED' => 0, 'REFUNDED' => 0, 'PENDING' => 0];

        foreach ($payouts as $payout) {
            $status = $reconciler->reconcile($payout);
            $counts[$status] = ($counts[$status] ?? 0) + 1;
        }

        $this->info(sprintf(
            'Checked %d payout(s): %d released, %d refunded, %d still pending.',
            $payouts->count(),
            $counts['RELEASED'],
            $counts['REFUNDED'],
            $counts['PENDING'],
        ));

        $stuck = Payout::where('payout_status', 'PENDING')
            ->where('created_at', '<=', now()->subDay())
            ->pluck('id');

        if ($stuck->isNotEmpty()) {
            Log::warning('Payouts pending for over a day need manual reconciliation.', [
                'payout_ids' => $stuck->all(),
            ]);
            $this->warn('Pending for over a day (needs manual review): '.$stuck->implode(', '));
        }

        return self::SUCCESS;
    }
}
