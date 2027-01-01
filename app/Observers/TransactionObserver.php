<?php

namespace App\Observers;

use App\Models\Asset;
use App\Models\Transaction;
use App\Services\AssetDisposalPostingService;
use App\Services\LedgerLockService;
use App\Services\TransactionPostingService;

class TransactionObserver
{
    public function __construct(
        private TransactionPostingService $postingService,
        private LedgerLockService $ledgerLock,
        private AssetDisposalPostingService $disposalPosting,
    ) {}

    public function creating(Transaction $transaction): void
    {
        if (! $transaction->isDirty('expense_gst_on_clearing')) {
            $transaction->expense_gst_on_clearing = true;
        }
    }

    public function saving(Transaction $transaction): void
    {
        $this->ledgerLock->assertTransactionSaveAllowed($transaction);
    }

    public function deleting(Transaction $transaction): void
    {
        $this->ledgerLock->assertTransactionDeleteAllowed($transaction);
    }

    public function created(Transaction $transaction): void
    {
        $transaction->loadMissing('lines');
        $this->postingService->post($transaction);
        $this->syncAssetDisposal($transaction);
    }

    public function updated(Transaction $transaction): void
    {
        $transaction->loadMissing('lines');

        // If changed to draft or unpaid, remove any existing journal entry
        if (! $transaction->postsToLedger()) {
            $this->postingService->unpost($transaction);
            $this->syncAssetDisposal($transaction);

            return;
        }

        $postingFields = [
            'amount', 'gst_amount', 'gst_status', 'gst_basis',
            'transaction_type', 'business_entity_id', 'related_entity_id',
            'asset_id', 'bank_account_id', 'chart_of_account_id',
            'tracking_category_id', 'tracking_sub_category_id',
            'date', 'payment_status', 'payment_channel', 'paid_by', 'paid_at',
            'counterpart_bank_account_id',
        ];

        if ($transaction->wasChanged($postingFields)) {
            $this->postingService->post($transaction);
        }

        $this->syncAssetDisposal($transaction);
    }

    public function deleted(Transaction $transaction): void
    {
        $this->postingService->unpost($transaction);
        $this->syncAssetDisposal($transaction);
    }

    private function syncAssetDisposal(Transaction $transaction): void
    {
        $assetId = (int) ($transaction->asset_id ?: $transaction->getOriginal('asset_id'));
        if ($assetId < 1) {
            return;
        }

        $asset = Asset::query()->find($assetId);
        if ($asset) {
            $this->disposalPosting->sync($asset);
        }
    }
}
