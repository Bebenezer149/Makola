<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Anonymous storefront activity used for seller insights. No IPs or personal data:
        // visitor_id is a random id generated in the shopper's browser.
        if (! Schema::hasTable('store_events')) {
            Schema::create('store_events', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('vendor_id');
                $table->unsignedBigInteger('product_id')->nullable();
                $table->string('event_type', 32);
                $table->string('visitor_id', 64);
                $table->string('source', 32)->default('direct');
                $table->timestamp('created_at')->useCurrent();

                $table->index(['vendor_id', 'created_at']);
                $table->index(['vendor_id', 'event_type', 'visitor_id', 'created_at'], 'store_events_dedupe_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('store_events');
    }
};
