<?php

namespace App\Models;

use Database\Factories\BankStatementLastCodingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BankStatementLastCoding extends Model
{
    /** @use HasFactory<BankStatementLastCodingFactory> */
    use HasFactory;

    protected $fillable = [
        'business_entity_id',
        'bank_account_id',
        'description_key',
        'transaction_type',
        'chart_account_id',
        'asset_id',
    ];

    public function businessEntity(): BelongsTo
    {
        return $this->belongsTo(BusinessEntity::class);
    }

    public function bankAccount(): BelongsTo
    {
        return $this->belongsTo(BankAccount::class);
    }

    public function chartAccount(): BelongsTo
    {
        return $this->belongsTo(ChartOfAccount::class, 'chart_account_id');
    }

    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }
}
