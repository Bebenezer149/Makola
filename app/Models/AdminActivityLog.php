<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int|null $admin_account_id
 * @property string $action
 * @property string|null $subject_type
 * @property int|null $subject_id
 * @property array|null $details
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property AdminAccount|null $adminAccount
 */
class AdminActivityLog extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'admin_account_id',
        'action',
        'subject_type',
        'subject_id',
        'details',
    ];

    protected function casts(): array
    {
        return ['details' => 'array'];
    }

    public function adminAccount()
    {
        return $this->belongsTo(AdminAccount::class);
    }
}
