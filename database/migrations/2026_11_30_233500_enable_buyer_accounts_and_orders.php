<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('business_name')->nullable()->change();
            $table->string('link')->nullable()->change();
            $table->string('email')->nullable()->change();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->foreignId('buyer_id')->nullable()->after('vendor_id');
            $table->foreign('buyer_id')->references('id')->on('users')->nullOnDelete();
            $table->index('buyer_id');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('buyer_id');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->string('email')->nullable(false)->change();
            $table->string('link')->nullable(false)->change();
            $table->string('business_name')->nullable(false)->change();
        });
    }
};
