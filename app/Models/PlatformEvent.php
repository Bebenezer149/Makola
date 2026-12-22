<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlatformEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['event_type', 'visitor_id', 'user_id', 'properties'];

    public static function record(string $event, ?int $userId = null, ?string $visitorId = null): void
    {
        static::create(['event_type' => $event, 'user_id' => $userId, 'visitor_id' => $visitorId ?: ($userId ? 'user-'.$userId : 'anonymous')]);
    }

    protected function casts(): array
    {
        return ['properties' => 'array'];
    }
}
