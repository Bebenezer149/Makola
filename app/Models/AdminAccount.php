<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $user_id
 * @property string $role
 * @property bool $is_active
 * @property int|null $created_by
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property User|null $user
 */
class AdminAccount extends Model
{
    public const ROLES = ['OWNER', 'ADMIN', 'SUPPORT', 'ANALYST'];

    protected $fillable = ['user_id', 'role', 'is_active', 'created_by'];

    protected function casts(): array
    {
        return ['is_active' => 'boolean'];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function creator()
    {
        return $this->belongsTo(self::class, 'created_by');
    }
}
