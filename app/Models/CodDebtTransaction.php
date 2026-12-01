<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class CodDebtTransaction extends Model
{
    protected $fillable = [
        'vendor_id',
        'order_id',
        'payment_id',
        'transaction_type',
        'amount',
        'balance_after',
        'reference',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'balance_after' => 'decimal:2',
        ];
    }

    public function vendor()
    {
        return $this->belongsTo(User::class, 'vendor_id');
    }

    public function order()
    {
        return $this->belongsTo(Order::class);
    }

    public function payment()
    {
        return $this->belongsTo(Payment::class);
    }
}
