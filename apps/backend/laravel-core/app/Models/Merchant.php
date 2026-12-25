<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Merchant extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'code',
        'business_name',
        'legal_name',
        'email',
        'status',
        'kyc_status',
        'currency',
        'settlement_cycle',
    ];

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'merchant_users')
            ->withPivot('role')
            ->withTimestamps();
    }

    public function apiKeys(): HasMany
    {
        return $this->hasMany(ApiKey::class, 'merchant_id');
    }

    public function orders(): HasMany
    {
        return $this->hasMany(Order::class, 'merchant_id');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class, 'merchant_id');
    }

    public function settlements(): HasMany
    {
        return $this->hasMany(Settlement::class, 'merchant_id');
    }

    public function webhookEndpoint(): HasOne
    {
        return $this->hasOne(MerchantWebhookEndpoint::class, 'merchant_id');
    }
}
