<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $visitor_id
 * @property string $path
 * @property \Illuminate\Support\Carbon|null $created_at
 */
class PlatformVisit extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['visitor_id', 'path'];
}
