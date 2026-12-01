<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasIndex('payments', ['reference'], 'unique')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->unique('reference');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasIndex('payments', ['reference'], 'unique')) {
            Schema::table('payments', function (Blueprint $table) {
                $table->dropUnique(['reference']);
            });
        }
    }
};