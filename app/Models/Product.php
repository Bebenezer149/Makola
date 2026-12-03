<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $product_name
 */
class Product extends Model
{
    //
    protected $fillable=[
        'vendor_id',
        'product_name',
        'description',
        'category',
        'price',
        'quantity',
        'img',
        'status'
    ];

    protected function casts(): array
    {
        return ['price' => 'decimal:2'];
    }
    public function user(){
       return $this->belongsTo(User::class,'vendor_id');
    }
    public function orderitem(){
       return $this->hasMany(OrderItem::class,'product_id');
        
    }
    public function product_image(){
        return $this->hasMany(Product_image::class, 'product_id');
    }

    public function reviews()
    {
        return $this->hasMany(ProductReview::class);
    }
}
