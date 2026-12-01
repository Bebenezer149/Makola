<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class StoreReview extends Model
{
    protected $fillable = [
        'vendor_id',
        'order_id',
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

    public function order()
    {
        return $this->belongsTo(Order::class, 'order_id');
    }

    public function scopeVisible(Builder $query): Builder
    {
        return $query->where('is_hidden', false);
    }

    /**
     * Public display name: first name and last initial, e.g. "Akosua O.".
     */
    public static function displayName(string $fullName): string
    {
        $parts = preg_split('/\s+/', trim($fullName)) ?: [];
        $first = $parts[0] ?? '';
        $last = count($parts) > 1 ? mb_strtoupper(mb_substr(end($parts), 0, 1)).'.' : '';

        return trim(($first !== '' ? $first : 'Verified buyer').' '.$last);
    }

    /**
     * Average, count and 1–5 star breakdown of a seller's visible reviews.
     */
    public static function summaryFor(int $vendorId): array
    {
        $counts = static::visible()
            ->where('vendor_id', $vendorId)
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
