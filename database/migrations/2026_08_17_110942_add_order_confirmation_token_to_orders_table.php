<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (! Schema::hasColumn('orders', 'order_confirmation_token')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->string('order_confirmation_token')->nullable()->after('payment_method');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('orders', 'order_confirmation_token')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropColumn('order_confirmation_token');
            });
        }
    }
};
