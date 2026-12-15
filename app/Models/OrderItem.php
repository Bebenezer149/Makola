<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class OrderItem extends Model
{
    //
    protected $fillable=[
        'product_id',
        'source_vendor_id',
        'wholesale_unit_price',
        'reseller_margin',
        'order_id',
        'unit_price',
        'subtotal',
        'quantity'
    ];

    protected $table='orderitems';

    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'wholesale_unit_price' => 'decimal:2',
            'reseller_margin' => 'decimal:2',
        ];
    }
    public function order(){
       return $this->belongsTo(Order::class, 'order_id');
    }
    public function product(){
       return $this->belongsTo(Product::class,'product_id');
    }
}
