<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ReconciliationRun extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'merchant_id',
        'provider_name',
        'matched_count',
        'mismatched_count',
        'missing_in_provider_count',
        'missing_in_payflow_count',
        'discrepancies',
        'status',
        'executed_at',
    ];

    protected function casts(): array
    {
        return [
            'matched_count' => 'integer',
            'mismatched_count' => 'integer',
            'missing_in_provider_count' => 'integer',
            'missing_in_payflow_count' => 'integer',
            'discrepancies' => 'array',
            'executed_at' => 'datetime',
        ];
    }
}
