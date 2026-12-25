<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Dispute extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'id',
        'merchant_id',
        'payment_id',
        'dispute_reference',
        'amount_minor',
        'currency',
        'reason',
        'status',
        'evidence_notes',
        'resolved_at',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'resolved_at' => 'datetime',
        ];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class, 'payment_id');
    }
}
