<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LedgerLockChange extends Model
{
    protected $fillable = [
        'business_entity_id',
        'user_id',
        'previous_lock_date',
        'new_lock_date',
        'reason',
    ];

    protected function casts(): array
    {
        return [
            'previous_lock_date' => 'date',
            'new_lock_date' => 'date',
        ];
    }

    public function businessEntity(): BelongsTo
    {
        return $this->belongsTo(BusinessEntity::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
