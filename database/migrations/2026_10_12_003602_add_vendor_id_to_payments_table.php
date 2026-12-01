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
        if (! Schema::hasColumn('payments', 'vendor_id')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->integer('vendor_id')->nullable()->after('order_id');
            });
        }

        DB::table('payments')
            ->whereNull('vendor_id')
            ->update([
                'vendor_id' => DB::raw('(SELECT vendor_id FROM orders WHERE orders.id = payments.order_id)'),
            ]);

        if (DB::table('payments')->whereNull('vendor_id')->exists()) {
            throw new \RuntimeException('Cannot populate payments.vendor_id for payments without a matching order.');
        }

        Schema::table('payments', function (Blueprint $table) {
            $table->integer('vendor_id')->nullable(false)->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('payments', 'vendor_id')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->dropColumn('vendor_id');
            });
        }
    }
};
