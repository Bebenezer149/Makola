<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('id_verified')->default(false);
            $table->boolean('cod_enabled')->default(false);
            $table->decimal('cod_debt_balance', 10, 2)->default(0);
            $table->decimal('cod_reserved_commission', 10, 2)->default(0);
            $table->decimal('cod_debt_payment_reserved', 10, 2)->default(0);
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->decimal('cod_commission_owed', 10, 2)->default(0);
            $table->decimal('cod_amount_due_at_handoff', 10, 2)->default(0);
            $table->boolean('cod_commission_reserved')->default(false);
            $table->string('handoff_code_hash')->nullable();
            $table->text('handoff_code_encrypted')->nullable();
            $table->timestamp('handoff_code_expires_at')->nullable();
            $table->timestamp('handoff_code_sms_sent_at')->nullable();
            $table->timestamp('cod_completed_at')->nullable();
        });

        Schema::table('payments', function (Blueprint $table) {
            $table->integer('order_id')->nullable()->change();
            $table->string('payment_purpose')->default('ORDER_TOTAL');
            $table->index(
                ['vendor_id', 'payment_purpose', 'payment_status'],
                'payments_vendor_id_payment_purpose_payment_status_index',
            );
        });

        Schema::create('cod_debt_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('vendor_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('order_id')->nullable()->constrained('orders')->nullOnDelete();
            $table->foreignId('payment_id')->nullable()->constrained('payments')->nullOnDelete();
            $table->string('transaction_type');
            $table->decimal('amount', 10, 2);
            $table->decimal('balance_after', 10, 2);
            $table->string('reference')->unique();
            $table->timestamps();
            $table->index(['vendor_id', 'created_at']);
        });
    }

    public function down(): void
    {
        if (DB::table('payments')->whereNull('order_id')->exists()) {
            throw new \RuntimeException(
                'Cannot roll back COD debt tracking while orderless payment records still exist.',
            );
        }

        Schema::dropIfExists('cod_debt_transactions');

        Schema::table('payments', function (Blueprint $table) {
            $table->dropIndex('payments_vendor_id_payment_purpose_payment_status_index');
            $table->dropColumn('payment_purpose');
            $table->integer('order_id')->nullable(false)->change();
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropColumn([
                'cod_commission_owed',
                'cod_amount_due_at_handoff',
                'cod_commission_reserved',
                'handoff_code_hash',
                'handoff_code_encrypted',
                'handoff_code_expires_at',
                'handoff_code_sms_sent_at',
                'cod_completed_at',
            ]);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'id_verified',
                'cod_enabled',
                'cod_debt_balance',
                'cod_reserved_commission',
                'cod_debt_payment_reserved',
            ]);
        });
    }
};
