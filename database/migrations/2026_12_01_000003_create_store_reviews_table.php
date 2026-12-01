<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('store_reviews')) {
            Schema::create('store_reviews', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('vendor_id');
                $table->unsignedBigInteger('order_id')->unique();
                $table->unsignedTinyInteger('rating');
                $table->text('comment')->nullable();
                $table->string('reviewer_name');
                $table->boolean('is_hidden')->default(false);
                $table->timestamps();

                $table->index(['vendor_id', 'is_hidden', 'created_at']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('store_reviews');
    }
};
