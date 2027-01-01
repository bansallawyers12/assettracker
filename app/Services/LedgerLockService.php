<?php

namespace App\Services;

use App\Enums\AppRole;
use App\Exceptions\LedgerLockedException;
use App\Models\BusinessEntity;
use App\Models\ComplianceDocumentFile;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\LedgerLockChange;
use App\Models\Transaction;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LedgerLockService
{
    /**
     * Fields that change a posted transaction's journals.
     *
     * @var list<string>
     */
    public const TRANSACTION_LEDGER_FIELDS = [
        'amount', 'gst_amount', 'gst_status', 'gst_basis',
        'transaction_type', 'business_entity_id', 'related_entity_id',
        'asset_id', 'bank_account_id', 'chart_of_account_id',
        'tracking_category_id', 'tracking_sub_category_id',
        'date', 'payment_status', 'payment_channel', 'paid_by', 'paid_at',
        'counterpart_bank_account_id',
    ];

    public function lockDate(BusinessEntity|int|null $entity): ?string
    {
        if ($entity === null) {
            return null;
        }

        if (is_int($entity)) {
            $entity = BusinessEntity::query()->find($entity);
        }

        $date = $entity?->ledger_lock_date;

        return $date ? Carbon::parse($date)->toDateString() : null;
    }

    public function isLocked(BusinessEntity|int|null $entity, mixed $ledgerDate): bool
    {
        $lockDate = $this->lockDate($entity);
        $date = $this->dateString($ledgerDate);

        return $lockDate !== null && $date !== null && $date <= $lockDate;
    }

    public function assertDateOpen(BusinessEntity|int|null $entity, mixed $ledgerDate): void
    {
        if (! $this->isLocked($entity, $ledgerDate)) {
            return;
        }

        $model = $entity instanceof BusinessEntity
            ? $entity
            : BusinessEntity::query()->find((int) $entity);

        throw LedgerLockedException::forDate(
            (string) ($model?->legal_name ?? 'This entity'),
            (string) $this->lockDate($entity),
            (string) $this->dateString($ledgerDate)
        );
    }

    public function assertTransactionSaveAllowed(Transaction $transaction): void
    {
        $originalStatus = $transaction->exists
            ? (string) ($transaction->getOriginal('payment_status') ?? Transaction::PAYMENT_STATUS_PAID)
            : null;
        $originalPosted = $originalStatus === Transaction::PAYMENT_STATUS_PAID;
        $newPosted = $transaction->postsToLedger();

        $ledgerChanged = ! $transaction->exists || $transaction->isDirty(self::TRANSACTION_LEDGER_FIELDS);

        if ($originalPosted && $ledgerChanged) {
            $this->assertTransactionEntitiesOpen($transaction, original: true);
        }

        if ($newPosted && $ledgerChanged) {
            $this->assertTransactionEntitiesOpen($transaction, original: false);
        }
    }

    public function assertTransactionDeleteAllowed(Transaction $transaction): void
    {
        if (! $transaction->postsToLedger()) {
            return;
        }

        $this->assertTransactionEntitiesOpen($transaction, original: true);
    }

    public function assertTransactionPostingAllowed(Transaction $transaction): void
    {
        if (! $transaction->postsToLedger()) {
            return;
        }

        $this->assertTransactionEntitiesOpen($transaction, original: false);
    }

    public function assertTransactionUnpostAllowed(Transaction $transaction): void
    {
        $entries = JournalEntry::query()
            ->where('source_type', Transaction::class)
            ->where('source_id', $transaction->id)
            ->get(['business_entity_id', 'entry_date']);

        foreach ($entries as $entry) {
            $this->assertDateOpen((int) $entry->business_entity_id, $entry->entry_date);
        }
    }

    public function assertInvoicePostingAllowed(Invoice $invoice): void
    {
        $this->assertDateOpen((int) $invoice->business_entity_id, $invoice->issue_date);
    }

    public function assertJournalDateOpen(BusinessEntity|int $entity, mixed $entryDate): void
    {
        $this->assertDateOpen($entity, $entryDate);
    }

    public function assertJournalChangeAllowed(JournalEntry $entry, mixed $newDate = null): void
    {
        $this->assertDateOpen((int) $entry->business_entity_id, $entry->entry_date);

        if ($newDate !== null) {
            $this->assertDateOpen((int) $entry->business_entity_id, $newDate);
        }
    }

    /**
     * @param  list<int>  $journalEntryIds
     */
    public function journalsIncludeLockedDate(array $journalEntryIds): bool
    {
        if ($journalEntryIds === []) {
            return false;
        }

        $entries = JournalEntry::query()
            ->whereIn('id', $journalEntryIds)
            ->get(['id', 'business_entity_id', 'entry_date']);

        foreach ($entries as $entry) {
            if ($this->isLocked((int) $entry->business_entity_id, $entry->entry_date)) {
                return true;
            }
        }

        return false;
    }

    public function applyLock(BusinessEntity $entity, User $user, ?string $newLockDate, ?string $reason = null): BusinessEntity
    {
        $previous = $this->lockDate($entity);
        $next = $newLockDate !== null && $newLockDate !== ''
            ? Carbon::parse($newLockDate)->toDateString()
            : null;

        if ($previous === $next) {
            return $entity;
        }

        $movingEarlierOrClearing = $next === null
            || ($previous !== null && $next < $previous);

        if ($movingEarlierOrClearing && $user->appRole() !== AppRole::Administrator) {
            throw ValidationException::withMessages([
                'ledger_lock_date' => 'Only the administrator can move the lock date earlier or remove it.',
            ]);
        }

        if (! $user->canMutatePortfolio()) {
            throw ValidationException::withMessages([
                'ledger_lock_date' => 'You cannot change the lock date.',
            ]);
        }

        return DB::transaction(function () use ($entity, $user, $previous, $next, $reason) {
            $entity->ledger_lock_date = $next;
            $entity->save();

            LedgerLockChange::query()->create([
                'business_entity_id' => $entity->id,
                'user_id' => $user->id,
                'previous_lock_date' => $previous,
                'new_lock_date' => $next,
                'reason' => $reason,
            ]);

            return $entity->refresh();
        });
    }

    public function suggestedLockDateForComplianceFile(ComplianceDocumentFile $file): ?string
    {
        $file->loadMissing(['type', 'yearRecord']);
        $code = (string) ($file->type?->code ?? '');
        $year = $file->yearRecord;
        if ($year === null) {
            return null;
        }

        $fyStart = Carbon::parse($year->fy_start_date);

        return match ($code) {
            'bas_q1' => $fyStart->copy()->month(9)->endOfMonth()->toDateString(),
            'bas_q2' => $fyStart->copy()->month(12)->endOfMonth()->toDateString(),
            'bas_q3' => $fyStart->copy()->addYear()->month(3)->endOfMonth()->toDateString(),
            'bas_q4', 'bas_annual', 'itr' => Carbon::parse($year->fy_end_date)->toDateString(),
            default => null,
        };
    }

    private function assertTransactionEntitiesOpen(Transaction $transaction, bool $original): void
    {
        $entityId = $original
            ? (int) ($transaction->getOriginal('business_entity_id') ?? $transaction->business_entity_id)
            : (int) $transaction->business_entity_id;
        $date = $original
            ? ($transaction->getOriginal('paid_at') ?? $transaction->getOriginal('date') ?? $transaction->paid_at ?? $transaction->date)
            : ($transaction->paid_at ?? $transaction->date);

        $this->assertDateOpen($entityId, $date);

        $paidBy = $original
            ? (string) ($transaction->getOriginal('paid_by') ?? $transaction->paid_by)
            : (string) $transaction->paid_by;

        if (preg_match('/^be:(\d+)$/', $paidBy, $matches)) {
            $this->assertDateOpen((int) $matches[1], $date);
        }
    }

    private function dateString(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Carbon::parse($value)->toDateString();
    }
}
