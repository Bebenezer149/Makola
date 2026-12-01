<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class StoreEvent extends Model
{
    public const UPDATED_AT = null;

    public const TYPES = ['store_view', 'product_view', 'add_to_cart', 'checkout_started'];

    protected $fillable = [
        'vendor_id',
        'product_id',
        'event_type',
        'visitor_id',
        'source',
    ];

    public function vendor()
    {
        return $this->belongsTo(User::class, 'vendor_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class, 'product_id');
    }
}
