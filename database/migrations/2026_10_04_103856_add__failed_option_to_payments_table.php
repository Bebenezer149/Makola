<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $this->replacePaymentStatusColumn('payment_status_unconstrained');
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('payments', 'payment_status')) {
            DB::table('payments')
                ->where('payment_status', 'FAILED')
                ->update(['payment_status' => 'PENDING']);
        }

        $this->replacePaymentStatusColumn(
            'payment_status_legacy',
            ['PENDING', 'PAID', 'REFUNDED', 'DISPUTED']
        );
    }

    /**
     * Rebuilding the column removes driver-specific enum constraints without raw SQL.
     */
    private function replacePaymentStatusColumn(string $temporaryColumn, ?array $enumValues = null): void
    {
        $hasStatus = Schema::hasColumn('payments', 'payment_status');
        $hasTemporaryStatus = Schema::hasColumn('payments', $temporaryColumn);

        if (! $hasStatus && ! $hasTemporaryStatus) {
            throw new \RuntimeException('The payments.payment_status column is missing.');
        }

        if (! $hasTemporaryStatus) {
            Schema::table('payments', function (Blueprint $table) use ($temporaryColumn, $enumValues) {
                if ($enumValues === null) {
                    $table->string($temporaryColumn)->default('PENDING');
                } else {
                    $table->enum($temporaryColumn, $enumValues)->default('PENDING');
                }
            });
        }

        if ($hasStatus) {
            DB::table('payments')->update([
                $temporaryColumn => DB::raw('payment_status'),
            ]);

            Schema::table('payments', function (Blueprint $table) {
                $table->dropColumn('payment_status');
            });
        }

        Schema::table('payments', function (Blueprint $table) use ($temporaryColumn) {
            $table->renameColumn($temporaryColumn, 'payment_status');
        });
    }
};
