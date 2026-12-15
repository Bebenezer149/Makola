<?php

namespace App\Models;
use App\Models\Product;
use App\Models\Order;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Laravel\Sanctum\HasApiTokens;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

/**
 * @property int $id
 * @property string $first_name
 * @property string $last_name
 * @property string $business_name
 * @property string $phone_number
 * @property string $email
 * @property string $password
 * @property string $role
 * @property bool $id_verified
 * @property \Illuminate\Support\Carbon|null $suspended_at
 * @property string|null $suspension_reason
 * @property AdminAccount|null $adminAccount
 */
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, HasApiTokens;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'first_name',
        'last_name',
        'business_name',
        'store_type',
        'business_location',
        'business_latitude',
        'business_longitude',
        'profile_picture',
        'banner',
        'phone_number',
        'role',
        'is_verified',
        'id_verified',
        'cod_enabled',
        'cod_debt_balance',
        'cod_reserved_commission',
        'cod_debt_payment_reserved',
        'link',
        'email',
        'password',
        'suspension_reason',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'id_verified' => 'boolean',
            'cod_enabled' => 'boolean',
            'cod_debt_balance' => 'decimal:2',
            'cod_reserved_commission' => 'decimal:2',
            'cod_debt_payment_reserved' => 'decimal:2',
            'suspended_at' => 'datetime',
            'business_latitude' => 'decimal:7',
            'business_longitude' => 'decimal:7',
        ];
    }

    public function products()
    {
       return $this->hasMany(Product::class, 'vendor_id');
    }

    public function orders()
    {
      return  $this->hasMany(Order::class, 'vendor_id');
    }

    public function payments(){
        return $this->hasMany(Payment::class, 'vendor_id');
    }

    public function ledger(){
        return $this->hasOne(Ledger::class,'vendor_id');
    }
    public function reviews()
    {
        return $this->hasMany(StoreReview::class, 'vendor_id');
    }

    public function payouts(){
        return $this->hasMany(Payout::class, 'vendor_id');
    }

    public function codDebtTransactions()
    {
        return $this->hasMany(CodDebtTransaction::class, 'vendor_id');
    }

    public function adminAccount()
    {
        return $this->hasOne(AdminAccount::class);
    }
    
}
