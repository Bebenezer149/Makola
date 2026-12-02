<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $vendor_id
 * @property float|string $payout_amount
 * @property float|string $service_fee
 * @property float|string $transfer_amount
 * @property string $account_number
 * @property string $channel
 * @property string $payout_status
 * @property string|null $reference
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property User|null $user
 */
class Payout extends Model
{
    //
    protected $fillable=[
        'vendor_id',
        'ledger_id',
        'payout_amount',
        'service_fee',
        'transfer_amount',
        'receiver',
        'account_number',
        'channel',
        'payout_status',
        'reference',
        'idempotency_key'

    ];

    protected function casts(): array
    {
        return [
            'payout_amount' => 'decimal:2',
            'service_fee' => 'decimal:2',
            'transfer_amount' => 'decimal:2',
        ];
    }

    public function user(){
        return $this->belongsTo(User::class,'vendor_id');
    }
    public function ledger(){
        return $this->belongsTo(Ledger::class, 'ledger_id');
    }
}
