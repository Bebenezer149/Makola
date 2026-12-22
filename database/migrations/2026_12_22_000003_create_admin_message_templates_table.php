<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('admin_message_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100)->default('Default SMS');
            $table->text('message')->default('');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('admin_message_templates');
    }
};
