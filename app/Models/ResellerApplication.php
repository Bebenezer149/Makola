<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ResellerApplication extends Model
{
    protected $fillable = ['enterprise_id', 'reseller_id', 'status', 'message'];

    public function enterprise()
    {
        return $this->belongsTo(User::class, 'enterprise_id');
    }

    public function reseller()
    {
        return $this->belongsTo(User::class, 'reseller_id');
    }
}
