<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LedgerTransaction extends Model
{
    public $incrementing = false;

    public $timestamps = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'merchant_id',
        'reference_type',
        'reference_id',
        'idempotency_key',
        'description',
        'currency',
        'posted_at',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'posted_at' => 'datetime',
            'created_at' => 'datetime',
        ];
    }

    public function entries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class, 'ledger_transaction_id');
    }
}
