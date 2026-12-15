<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orderitems', function (Blueprint $table) {
            $table->foreignId('source_vendor_id')->nullable()->after('product_id')->constrained('users')->nullOnDelete();
            $table->decimal('wholesale_unit_price', 10, 2)->nullable();
            $table->decimal('reseller_margin', 10, 2)->default(0);
        });
        Schema::create('reseller_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('enterprise_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('reseller_id')->constrained('users')->cascadeOnDelete();
            $table->string('status')->default('PENDING');
            $table->text('message')->nullable();
            $table->timestamps();
            $table->unique(['enterprise_id', 'reseller_id']);
            $table->index(['enterprise_id', 'status']);
            $table->index(['reseller_id', 'status']);
        });

        Schema::create('reseller_product_listings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('reseller_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->decimal('reseller_price', 10, 2);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['reseller_id', 'product_id']);
            $table->index(['product_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reseller_product_listings');
        Schema::dropIfExists('reseller_applications');
        Schema::table('orderitems', function (Blueprint $table) {
            $table->dropConstrainedForeignId('source_vendor_id');
            $table->dropColumn(['wholesale_unit_price', 'reseller_margin']);
        });
    }
};
