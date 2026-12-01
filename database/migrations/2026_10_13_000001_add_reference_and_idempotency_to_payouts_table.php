<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('payouts', 'reference')) {
            Schema::table('payouts', function (Blueprint $table) {
                $table->string('reference')->nullable();
            });
        }

        if (! Schema::hasColumn('payouts', 'idempotency_key')) {
            Schema::table('payouts', function (Blueprint $table) {
                $table->string('idempotency_key', 100)->nullable();
            });
        }

        if (! Schema::hasIndex('payouts', ['reference'], 'unique')) {
            Schema::table('payouts', function (Blueprint $table) {
                $table->unique('reference');
            });
        }

        if (! Schema::hasIndex('payouts', ['vendor_id', 'idempotency_key'], 'unique')) {
            Schema::table('payouts', function (Blueprint $table) {
                $table->unique(['vendor_id', 'idempotency_key'], 'payouts_vendor_idempotency_unique');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('payouts', 'payouts_vendor_idempotency_unique', 'unique')) {
            Schema::table('payouts', function (Blueprint $table) {
                $table->dropUnique('payouts_vendor_idempotency_unique');
            });
        }

        if (Schema::hasIndex('payouts', 'payouts_reference_unique', 'unique')) {
            Schema::table('payouts', function (Blueprint $table) {
                $table->dropUnique(['reference']);
            });
        }

        $columns = array_values(array_filter(
            ['reference', 'idempotency_key'],
            static fn (string $column): bool => Schema::hasColumn('payouts', $column)
        ));

        if ($columns !== []) {
            Schema::table('payouts', function (Blueprint $table) use ($columns) {
                $table->dropColumn($columns);
            });
        }
    }
};
