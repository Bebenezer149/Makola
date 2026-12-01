<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('shared_carts')) {
            Schema::create('shared_carts', function (Blueprint $table) {
                $table->id();
                $table->string('token', 40)->unique();
                $table->unsignedBigInteger('vendor_id');
                $table->json('items');
                $table->string('customer_name');
                $table->string('phone_number');
                $table->string('delivery_to');
                $table->text('additional_notes')->nullable();
                $table->string('message', 300)->nullable();
                $table->string('payer_name')->nullable();
                $table->unsignedBigInteger('order_id')->nullable();
                $table->timestamp('expires_at');
                $table->timestamps();

                $table->index('vendor_id');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('shared_carts');
    }
};
