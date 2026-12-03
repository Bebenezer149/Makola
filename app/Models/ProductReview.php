<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class ProductReview extends Model
{
    protected $fillable = [
        'order_item_id',
        'product_id',
        'rating',
        'comment',
        'reviewer_name',
        'is_hidden',
    ];

    protected $hidden = ['is_hidden'];

    protected function casts(): array
    {
        return [
            'rating' => 'integer',
            'is_hidden' => 'boolean',
        ];
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function orderItem()
    {
        return $this->belongsTo(OrderItem::class);
    }

    public function scopeVisible(Builder $query): Builder
    {
        return $query->where('is_hidden', false);
    }

    public static function summaryFor(int $productId): array
    {
        $counts = static::visible()
            ->where('product_id', $productId)
            ->selectRaw('rating, count(*) as total')
            ->groupBy('rating')
            ->pluck('total', 'rating');

        $count = (int) $counts->sum();
        $sum = $counts->reduce(fn ($carry, $total, $rating) => $carry + $rating * $total, 0);

        return [
            'average' => $count > 0 ? round($sum / $count, 1) : null,
            'count' => $count,
            'breakdown' => collect([5, 4, 3, 2, 1])->mapWithKeys(fn ($star) => [$star => (int) ($counts[$star] ?? 0)]),
        ];
    }
}
