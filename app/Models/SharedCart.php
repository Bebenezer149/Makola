<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SharedCart extends Model
{
    public const LIFETIME_DAYS = 7;

    protected $fillable = [
        'token',
        'vendor_id',
        'items',
        'customer_name',
        'phone_number',
        'delivery_to',
        'additional_notes',
        'message',
        'payer_name',
        'order_id',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'items' => 'array',
            'expires_at' => 'datetime',
        ];
    }

    public function vendor()
    {
        return $this->belongsTo(User::class, 'vendor_id');
    }

    public function order()
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function isPaid(): bool
    {
        return $this->order_id !== null && Order::paid()->whereKey($this->order_id)->exists();
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }
}
