<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $vendor_id
 * @property int|null $product_id
 * @property string $type
 * @property string $reason
 * @property string $message
 * @property string|null $contact
 * @property string $status
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property User|null $vendor
 * @property Product|null $product
 */
class StoreReport extends Model
{
    public const REPORT_REASONS = ['scam', 'counterfeit', 'prohibited_item', 'offensive', 'not_delivered', 'other'];

    public const SUPPORT_TOPICS = ['order', 'payment', 'delivery', 'refund', 'other'];

    protected $fillable = [
        'vendor_id',
        'product_id',
        'type',
        'reason',
        'message',
        'contact',
        'status',
    ];

    public function vendor()
    {
        return $this->belongsTo(User::class, 'vendor_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class, 'product_id');
    }

    public function reference(): string
    {
        return sprintf('BS-%s-%05d', $this->type === 'report' ? 'R' : 'S', $this->id);
    }
}
