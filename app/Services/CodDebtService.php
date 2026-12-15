<?php

namespace App\Services;

use App\Models\CodDebtTransaction;
use App\Models\Ledger;
use App\Models\Order;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class CodDebtService
{
    public const DEBT_CAP = 100.00;
    public const COD_PAUSE_THRESHOLD = 50.00;

    public function completedOnlineOrders(User $seller): int
    {
        return Order::where('vendor_id', $seller->id)
            ->where('payment_method', 'MOMO')
            ->where('status', 'DELIVERED')
            ->whereHas('payments', fn ($query) => $query
                ->where('payment_status', 'PAID')
                ->where('payment_purpose', 'ORDER_TOTAL'))
            ->count();
    }

    public function isEligible(User $seller): bool
    {
        return (bool) $seller->id_verified || $this->completedOnlineOrders($seller) >= 3;
    }

    public function refreshEnabledState(User $seller): void
    {
        $exposure = abs(min(0, (float) $seller->cod_debt_balance))
            + (float) $seller->cod_reserved_commission;

        $seller->update([
            'cod_enabled' => $this->isEligible($seller)
                && $exposure < self::COD_PAUSE_THRESHOLD
                && $exposure < self::DEBT_CAP,
        ]);
    }

    public function recordCodCompletion(Order $order): void
    {
        if ((float) $order->cod_commission_owed <= 0 || ! $order->cod_commission_reserved) {
            return;
        }

        $seller = User::whereKey($order->vendor_id)->lockForUpdate()->firstOrFail();
        $reference = 'COD-ORDER-'.$order->id;

        if (CodDebtTransaction::where('reference', $reference)->exists()) {
            return;
        }

        $owed = round((float) $order->cod_commission_owed, 2);
        $seller->update([
            'cod_reserved_commission' => max(0, round((float) $seller->cod_reserved_commission - $owed, 2)),
            'cod_debt_balance' => round((float) $seller->cod_debt_balance - $owed, 2),
        ]);

        CodDebtTransaction::create([
            'vendor_id' => $seller->id,
            'order_id' => $order->id,
            'transaction_type' => 'COD_COMMISSION',
            'amount' => $owed,
            'balance_after' => $seller->cod_debt_balance,
            'reference' => $reference,
        ]);

        $order->update(['cod_commission_reserved' => false]);
        $this->refreshEnabledState($seller);
    }

    public function releaseCodReservation(Order $order): void
    {
        if (! $order->cod_commission_reserved || (float) $order->cod_commission_owed <= 0) {
            return;
        }

        $seller = User::whereKey($order->vendor_id)->lockForUpdate()->firstOrFail();
        $reference = 'COD-RELEASE-'.$order->id;

        if (! CodDebtTransaction::where('reference', $reference)->exists()) {
            $seller->update([
                'cod_reserved_commission' => max(
                    0,
                    round((float) $seller->cod_reserved_commission - (float) $order->cod_commission_owed, 2),
                ),
            ]);

            CodDebtTransaction::create([
                'vendor_id' => $seller->id,
                'order_id' => $order->id,
                'transaction_type' => 'COD_RESERVATION_RELEASE',
                'amount' => $order->cod_commission_owed,
                'balance_after' => $seller->cod_debt_balance,
                'reference' => $reference,
            ]);
        }

        $order->update(['cod_commission_reserved' => false]);
        $this->refreshEnabledState($seller);
    }

    public function applyOnlineEarnings(int $sellerId, float $earnings, int $orderId, string $referenceSuffix = ''): void
    {
        $seller = User::whereKey($sellerId)->lockForUpdate()->firstOrFail();
        $ledger = Ledger::where('vendor_id', $sellerId)->lockForUpdate()->first();

        if (! $ledger) {
            $ledger = Ledger::create([
                'vendor_id' => $sellerId,
                'available_balance' => 0,
                'payout_amount' => 0,
                'status' => 'live',
            ]);
        }

        $debt = max(0, round(
            abs((float) $seller->cod_debt_balance) - (float) $seller->cod_debt_payment_reserved,
            2,
        ));
        $offset = min($debt, round($earnings, 2));
        $sellerCredit = round($earnings - $offset, 2);

        if ($offset > 0) {
            $seller->update(['cod_debt_balance' => round((float) $seller->cod_debt_balance + $offset, 2)]);
            CodDebtTransaction::create([
                'vendor_id' => $sellerId,
                'order_id' => $orderId,
                'transaction_type' => 'ONLINE_EARNINGS_OFFSET',
                'amount' => $offset,
                'balance_after' => $seller->cod_debt_balance,
                'reference' => 'COD-OFFSET-'.$orderId.$referenceSuffix,
            ]);
        }

        if ($sellerCredit > 0) {
            $ledger->increment('available_balance', $sellerCredit);
        }

        $this->refreshEnabledState($seller);
    }

    public function settleDebtPayment(int $paymentId): void
    {
        DB::transaction(function () use ($paymentId) {
            $payment = \App\Models\Payment::whereKey($paymentId)->lockForUpdate()->firstOrFail();
            $seller = User::whereKey($payment->vendor_id)->lockForUpdate()->firstOrFail();
            $reference = 'COD-PAYMENT-'.$payment->id;

            if (CodDebtTransaction::where('reference', $reference)->exists()) {
                return;
            }

            $paymentAmount = round((float) $payment->amount, 2);
            $debt = max(0, round(abs((float) $seller->cod_debt_balance), 2));
            $settled = min($paymentAmount, $debt);

            $seller->update([
                'cod_debt_payment_reserved' => max(
                    0,
                    round((float) $seller->cod_debt_payment_reserved - $paymentAmount, 2),
                ),
                'cod_debt_balance' => round((float) $seller->cod_debt_balance + $settled, 2),
            ]);
            CodDebtTransaction::create([
                'vendor_id' => $seller->id,
                'payment_id' => $payment->id,
                'transaction_type' => 'COD_DEBT_PAYMENT',
                'amount' => $settled,
                'balance_after' => $seller->cod_debt_balance,
                'reference' => $reference,
            ]);

            $this->refreshEnabledState($seller);
        });
    }

    public function releaseDebtPaymentReservation(int $paymentId): void
    {
        DB::transaction(function () use ($paymentId) {
            $payment = \App\Models\Payment::whereKey($paymentId)->lockForUpdate()->firstOrFail();
            $seller = User::whereKey($payment->vendor_id)->lockForUpdate()->firstOrFail();
            $reference = 'COD-PAYMENT-RELEASE-'.$payment->id;

            if (CodDebtTransaction::where('reference', $reference)->exists()) {
                return;
            }

            $seller->update([
                'cod_debt_payment_reserved' => max(
                    0,
                    round((float) $seller->cod_debt_payment_reserved - (float) $payment->amount, 2),
                ),
            ]);
            CodDebtTransaction::create([
                'vendor_id' => $seller->id,
                'payment_id' => $payment->id,
                'transaction_type' => 'COD_DEBT_PAYMENT_RELEASE',
                'amount' => $payment->amount,
                'balance_after' => $seller->cod_debt_balance,
                'reference' => $reference,
            ]);
            $this->refreshEnabledState($seller);
        });
    }

    public function reserveDebtPayment(User $seller, float $amount): void
    {
        DB::transaction(function () use ($seller, $amount) {
            $lockedSeller = User::whereKey($seller->id)->lockForUpdate()->firstOrFail();
            $hasPendingPayment = \App\Models\Payment::where('vendor_id', $seller->id)
                ->where('payment_purpose', 'COD_DEBT_PAYMENT')
                ->where('payment_status', 'PENDING')
                ->exists();
            if ($hasPendingPayment || (float) $lockedSeller->cod_debt_payment_reserved > 0) {
                throw new \RuntimeException('A COD debt payment is already in progress.');
            }

            $debt = max(0, round(abs((float) $lockedSeller->cod_debt_balance), 2));
            if ($amount <= 0 || $amount > $debt) {
                throw new \RuntimeException('COD commission debt changed. Refresh and try again.');
            }

            $lockedSeller->increment('cod_debt_payment_reserved', $amount);
        });
    }
}
