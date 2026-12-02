<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int|null $order_id
 * @property int $vendor_id
 * @property float|string $amount
 * @property string $payment_method
 * @property string $payment_purpose
 * @property string $payment_status
 * @property string $reference
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property Order|null $order
 * @property User|null $user
 */
class Payment extends Model
{
    //
    protected $fillable = [
        'order_id',
        'vendor_id',
        'amount',
        'payment_method',
        'payment_purpose',
        'reference',
        'payment_status'
    ];

    public function order(){
        return $this->belongsTo(Order::class, 'order_id');
    }
    public function user(){
        return $this->belongsTo(User::class, 'vendor_id');
    }
}
