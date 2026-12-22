<?php

namespace App\Models;

use App\Services\VendorSyncService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Vendor extends Model
{
    /** @use HasFactory<\Database\Factories\VendorFactory> */
    use HasFactory;

    protected $fillable = [
        'name',
        'contact_name',
        'email',
        'phone',
        'abn',
        'notes',
    ];

    protected static function booted(): void
    {
        static::updated(function (Vendor $vendor) {
            if ($vendor->wasChanged('name')) {
                app(VendorSyncService::class)->syncLinkedTransactionNames($vendor);
            }
        });
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function transactionLines(): HasMany
    {
        return $this->hasMany(TransactionLine::class);
    }

    public function formattedAbn(): string
    {
        return BusinessEntity::formatAbn($this->abn);
    }

    /**
     * @return Collection<int, static>
     */
    public static function orderedForSelect()
    {
        return static::query()->orderBy('name')->get();
    }
}
