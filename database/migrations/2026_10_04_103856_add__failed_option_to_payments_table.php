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
        $this->replacePaymentStatusConstraint(['PENDING', 'PAID', 'FAILED', 'REFUNDED', 'DISPUTED']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('payments')
            ->where('payment_status', 'FAILED')
            ->update(['payment_status' => 'PENDING']);

        $this->replacePaymentStatusConstraint(['PENDING', 'PAID', 'REFUNDED', 'DISPUTED']);
    }

    /**
     * PostgreSQL enums are represented as varchar columns with check constraints.
     * Replacing the constraint avoids Laravel emitting invalid ALTER COLUMN SQL.
     */
    private function replacePaymentStatusConstraint(array $statuses): void
    {
        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE payments DROP CONSTRAINT IF EXISTS payments_payment_status_check');

            $allowedStatuses = implode(', ', array_map(
                static fn (string $status): string => "'" . str_replace("'", "''", $status) . "'",
                $statuses
            ));

            DB::statement(
                'ALTER TABLE payments ADD CONSTRAINT payments_payment_status_check '
                . 'CHECK (payment_status IN (' . $allowedStatuses . '))'
            );

            return;
        }

        Schema::table('payments', function (Blueprint $table) use ($statuses) {
            $table->enum('payment_status', $statuses)
                ->default('PENDING')
                ->change();
        });
    }
};
