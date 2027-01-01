<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

class BankStatementEntry extends Model
{
    protected $fillable = [
        'bank_account_id',
        'date',
        'amount',
        'description',
        'notes',
        'discuss_with_accountant',
        'transaction_type',
        'transaction_id',
        'meta',
    ];

    protected $casts = [
        'date' => 'date',
        'amount' => 'decimal:2',
        'discuss_with_accountant' => 'boolean',
        'meta' => 'array',
    ];

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function documents(): BelongsToMany
    {
        return $this->belongsToMany(Document::class, 'bank_statement_entry_document')->withTimestamps();
    }

    public function metaValue(string $key, mixed $default = null): mixed
    {
        $meta = is_array($this->meta) ? $this->meta : [];

        return $meta[$key] ?? $default;
    }
}
