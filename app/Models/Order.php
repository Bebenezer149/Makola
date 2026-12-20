<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Builder;

/**
 * @property int $id
 * @property string $customer_name
 * @property string $status
 * @property float|string $total_amount
 */
class Order extends Model
{
    //
    protected $fillable = [
        'vendor_id',
        'buyer_id',
        'guest_access_token_hash',
        'estimated_ready_time',
        'customer_name',
        'phone_number',
        'delivery_to',
        'additional_notes',
        'status',
        'subtotal_amount',
        'commission_amount',
        'is_token_expired',
        'total_amount',
        'payment_method',
        'order_confirmation_token',
        'cod_commission_owed',
        'cod_amount_due_at_handoff',
        'cod_commission_reserved',
        'handoff_code_hash',
        'handoff_code_encrypted',
        'handoff_code_expires_at',
        'handoff_code_sms_sent_at',
        'cod_completed_at',
    ];

    protected function casts(): array
    {
        return [
            'subtotal_amount' => 'decimal:2',
            'commission_amount' => 'decimal:2',
            'total_amount' => 'decimal:2',
            'cod_commission_owed' => 'decimal:2',
            'cod_amount_due_at_handoff' => 'decimal:2',
            'cod_commission_reserved' => 'boolean',
            'handoff_code_expires_at' => 'datetime',
            'handoff_code_sms_sent_at' => 'datetime',
            'cod_completed_at' => 'datetime',
        ];
    }

    protected $hidden = [
        'handoff_code_hash',
        'handoff_code_encrypted',
    ];

    public function vendor()
    {
        return $this->belongsTo(User::class, 'vendor_id');
    }

    public function buyer()
    {
        return $this->belongsTo(User::class, 'buyer_id');
    }

    public function Items()
    {
        return $this->hasMany(OrderItem::class, 'order_id');
    }

    public function payments(){
        return $this->hasMany(Payment::class, "order_id");
    }

    public function codDebtTransactions()
    {
        return $this->hasMany(CodDebtTransaction::class);
    }

    public function scopePaid(Builder $query): Builder
    {
        return $query->whereHas('payments', fn (Builder $payments) => $payments->where('payment_status', 'PAID'));
    }

    public function scopeSellerVisible(Builder $query): Builder
    {
        return $query->where(function (Builder $orders) {
            $orders->whereHas('payments', fn (Builder $payments) => $payments->where('payment_status', 'PAID'))
                ->orWhere(function (Builder $codOrders) {
                    $codOrders->where('payment_method', 'CASH')
                        ->whereHas('payments', fn (Builder $payments) => $payments
                            ->where('payment_purpose', 'COD_ORDER')
                            ->where('payment_status', 'PENDING'));
                });
        });
    }

    // public function payouts(){
    //     return $this->hasMany(Payout::class,'order_id');
    // }
}
