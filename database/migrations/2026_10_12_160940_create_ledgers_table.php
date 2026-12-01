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
        if (! Schema::hasTable('ledgers')) {
            Schema::create('ledgers', function (Blueprint $table) {
                $table->id();
                $table->integer('vendor_id');
                $table->decimal('available_balance', 10, 2);
                $table->decimal('payout_amount', 10, 2);

                $table->timestamps();
            });
        }

        if (! Schema::hasIndex('ledgers', ['vendor_id'], 'unique')) {
            Schema::table('ledgers', function (Blueprint $table) {
                $table->unique('vendor_id');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('ledgers');
    }
};
