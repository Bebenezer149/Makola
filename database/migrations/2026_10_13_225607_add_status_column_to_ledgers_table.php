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
        if (! Schema::hasColumn('ledgers', 'status')) {
            Schema::table('ledgers', function (Blueprint $table) {
                $table->enum('status', ['live', 'Inactive'])->default('Inactive')->after('payout_amount');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('ledgers', 'status')) {
            Schema::table('ledgers', function (Blueprint $table) {
                $table->dropColumn('status');
            });
        }
    }
};
