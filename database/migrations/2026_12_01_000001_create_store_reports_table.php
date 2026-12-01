<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Support requests and abuse reports sent from storefronts to the Blue Space team.
        Schema::create('store_reports', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('vendor_id');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->string('type', 16);
            $table->string('reason', 40);
            $table->text('message');
            $table->string('contact')->nullable();
            $table->string('status', 16)->default('open');
            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index('vendor_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_reports');
    }
};
