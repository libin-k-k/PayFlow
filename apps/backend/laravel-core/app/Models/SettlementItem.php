<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SettlementItem extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'settlement_id',
        'merchant_id',
        'payment_id',
        'gross_amount_minor',
        'fee_amount_minor',
        'refunded_amount_minor',
        'net_amount_minor',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'gross_amount_minor' => 'integer',
            'fee_amount_minor' => 'integer',
            'refunded_amount_minor' => 'integer',
            'net_amount_minor' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function settlement(): BelongsTo
    {
        return $this->belongsTo(Settlement::class, 'settlement_id');
    }
}
