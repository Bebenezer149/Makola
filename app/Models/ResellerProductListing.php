<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ResellerProductListing extends Model
{
    protected $fillable = ['reseller_id', 'product_id', 'reseller_price', 'is_active'];

    protected function casts(): array
    {
        return ['reseller_price' => 'decimal:2', 'is_active' => 'boolean'];
    }

    public function reseller()
    {
        return $this->belongsTo(User::class, 'reseller_id');
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }
}
