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
       
       

        Schema::table('orders', function (Blueprint $table) {
            $table->string('status')->default('PENDING')->change();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::connection()->getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE orders ALTER COLUMN status DROP DEFAULT');
            DB::statement('ALTER TABLE orders DROP CONSTRAINT IF EXISTS orders_status_check');
            DB::statement(
                "ALTER TABLE orders ADD CONSTRAINT orders_status_check "
                . "CHECK (status IN ('AVAILABLE', 'OUT_OF_STOCK'))"
            );

            return;
        }

        Schema::table('orders', function (Blueprint $table) {
            $table->enum('status', [
                'AVAILABLE',
                'OUT_OF_STOCK',
            ])->change();
        });
    }
};
