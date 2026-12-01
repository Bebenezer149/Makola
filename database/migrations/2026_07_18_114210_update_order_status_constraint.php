<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Replace the legacy enum column with a portable string column.
     */
    public function up(): void
    {
        $temporaryColumn = 'status_without_enum_check';
        $hasStatus = Schema::hasColumn('orders', 'status');
        $hasTemporaryStatus = Schema::hasColumn('orders', $temporaryColumn);

        if (! $hasStatus && ! $hasTemporaryStatus) {
            throw new \RuntimeException('The orders.status column is missing.');
        }

        if (! $hasTemporaryStatus) {
            Schema::table('orders', function (Blueprint $table) use ($temporaryColumn) {
                $table->string($temporaryColumn)->default('PENDING');
            });
        }

        if ($hasStatus) {
            DB::table('orders')->update([
                $temporaryColumn => DB::raw('status'),
            ]);

            Schema::table('orders', function (Blueprint $table) {
                $table->dropColumn('status');
            });
        }

        Schema::table('orders', function (Blueprint $table) use ($temporaryColumn) {
            $table->renameColumn($temporaryColumn, 'status');
        });
    }

    /**
     * Order-state validation is handled by the application so the column stays portable.
     */
    public function down(): void
    {
    }
};
