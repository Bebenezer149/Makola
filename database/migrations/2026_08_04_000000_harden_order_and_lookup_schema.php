<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orderitems', function (Blueprint $table) {
            $table->decimal('subtotal', 10, 2)->change();
        });

        $this->ensureIndex('orderitems', ['order_id']);
        $this->ensureIndex('orderitems', ['product_id']);
        $this->ensureIndex('products', ['vendor_id']);
        $this->ensureIndex('orders', ['vendor_id', 'created_at']);
        $this->ensureIndex('orders', ['vendor_id', 'status']);
        $this->ensureIndex('users', ['link']);
    }

    private function ensureIndex(string $tableName, array $columns): void
    {
        if (! Schema::hasIndex($tableName, $columns)) {
            Schema::table($tableName, function (Blueprint $table) use ($columns) {
                $table->index($columns);
            });
        }
    }

    private function dropIndexIfPresent(string $tableName, array $columns): void
    {
        if (Schema::hasIndex($tableName, $columns)) {
            Schema::table($tableName, function (Blueprint $table) use ($columns) {
                $table->dropIndex($columns);
            });
        }
    }

    public function down(): void
    {
        $this->dropIndexIfPresent('orderitems', ['order_id']);
        $this->dropIndexIfPresent('orderitems', ['product_id']);

        Schema::table('orderitems', function (Blueprint $table) {
            $table->integer('subtotal')->change();
        });

        $this->dropIndexIfPresent('products', ['vendor_id']);
        $this->dropIndexIfPresent('orders', ['vendor_id', 'created_at']);
        $this->dropIndexIfPresent('orders', ['vendor_id', 'status']);
        $this->dropIndexIfPresent('users', ['link']);
    }
};
