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
        if (! Schema::hasColumn('orders', 'is_token_expired')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->boolean('is_token_expired')->default(false)->nullable()->after('payment_method');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('orders', 'is_token_expired')) {
            Schema::table('orders', function (Blueprint $table) {
                $table->dropColumn('is_token_expired');
            });
        }
    }
};
