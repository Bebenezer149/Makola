<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $addSubtotalAmount = ! Schema::hasColumn('orders', 'subtotal_amount');
        $addCommissionAmount = ! Schema::hasColumn('orders', 'commission_amount');

        if ($addSubtotalAmount || $addCommissionAmount) {
            Schema::table('orders', function (Blueprint $table) use ($addSubtotalAmount, $addCommissionAmount) {
                if ($addSubtotalAmount) {
                    $table->decimal('subtotal_amount', 10, 2)->nullable();
                }

                if ($addCommissionAmount) {
                    $table->decimal('commission_amount', 10, 2)->nullable();
                }
            });
        }

        DB::table('orders')
            ->whereNull('subtotal_amount')
            ->update(['subtotal_amount' => DB::raw('COALESCE(total_amount, 0)')]);

        DB::table('orders')
            ->whereNull('commission_amount')
            ->update(['commission_amount' => 0]);

        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('subtotal_amount', 10, 2)->default(0)->nullable(false)->change();
            $table->decimal('commission_amount', 10, 2)->default(0)->nullable(false)->change();
        });

        $addServiceFee = ! Schema::hasColumn('payouts', 'service_fee');
        $addTransferAmount = ! Schema::hasColumn('payouts', 'transfer_amount');

        if ($addServiceFee || $addTransferAmount) {
            Schema::table('payouts', function (Blueprint $table) use ($addServiceFee, $addTransferAmount) {
                if ($addServiceFee) {
                    $table->decimal('service_fee', 10, 2)->nullable();
                }

                if ($addTransferAmount) {
                    $table->decimal('transfer_amount', 10, 2)->nullable();
                }
            });
        }

        DB::table('payouts')
            ->whereNull('transfer_amount')
            ->update(['transfer_amount' => DB::raw('COALESCE(payout_amount, 0)')]);

        DB::table('payouts')
            ->whereNull('service_fee')
            ->update(['service_fee' => 0]);

        Schema::table('payouts', function (Blueprint $table) {
            $table->decimal('service_fee', 10, 2)->default(0)->nullable(false)->change();
            $table->decimal('transfer_amount', 10, 2)->default(0)->nullable(false)->change();
        });
    }

    public function down(): void
    {
        $orderColumns = array_values(array_filter(
            ['subtotal_amount', 'commission_amount'],
            static fn (string $column): bool => Schema::hasColumn('orders', $column)
        ));

        if ($orderColumns !== []) {
            Schema::table('orders', function (Blueprint $table) use ($orderColumns) {
                $table->dropColumn($orderColumns);
            });
        }

        $payoutColumns = array_values(array_filter(
            ['service_fee', 'transfer_amount'],
            static fn (string $column): bool => Schema::hasColumn('payouts', $column)
        ));

        if ($payoutColumns !== []) {
            Schema::table('payouts', function (Blueprint $table) use ($payoutColumns) {
                $table->dropColumn($payoutColumns);
            });
        }
    }
};
