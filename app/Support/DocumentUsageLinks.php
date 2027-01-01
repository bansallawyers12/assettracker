<?php

namespace App\Support;

use App\Models\BankStatementEntry;
use App\Models\BusinessEntity;
use App\Models\Document;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Transaction;

class DocumentUsageLinks
{
    /**
     * @return list<array{label: string, url: string}>
     */
    public function for(Document $document, ?BusinessEntity $entity = null): array
    {
        $entity ??= $document->relationLoaded('businessEntity')
            ? $document->businessEntity
            : $document->businessEntity()->first();

        if (! $entity instanceof BusinessEntity) {
            return [];
        }

        $links = [];
        $seen = [];

        foreach ($this->invoices($document) as $invoice) {
            $key = 'invoice:'.$invoice->id;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $number = trim((string) ($invoice->invoice_number ?: ''));
            $links[] = [
                'label' => $number !== '' ? 'Invoice '.$number : 'Invoice #'.$invoice->id,
                'url' => route('business-entities.invoices.show', [$entity, $invoice]),
            ];
        }

        foreach ($this->transactions($document) as $transaction) {
            $key = 'transaction:'.$transaction->id;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $description = trim((string) ($transaction->description ?: ''));
            $links[] = [
                'label' => $description !== ''
                    ? 'Transaction · '.$description
                    : 'Transaction #'.$transaction->id,
                'url' => route('business-entities.transactions.edit', [$entity, $transaction]),
            ];
        }

        foreach ($this->journals($document) as $journal) {
            $key = 'journal:'.$journal->id;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $reference = trim((string) ($journal->reference_number ?: ''));
            $links[] = [
                'label' => $reference !== '' ? 'Journal '.$reference : 'Journal #'.$journal->id,
                'url' => route('business-entities.financial-reports.journal-entries.show', [$entity, $journal]),
            ];
        }

        foreach ($this->statementEntries($document) as $entry) {
            $key = 'statement:'.$entry->id;
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $links[] = [
                'label' => 'Unmatched bank line',
                'url' => route('bank-accounts.unmatched-lines.page', [
                    'bankAccount' => $entry->bank_account_id,
                    'business_entity_id' => $entity->id,
                ]),
            ];
        }

        return $links;
    }

    /**
     * @return iterable<int, Invoice>
     */
    private function invoices(Document $document): iterable
    {
        if ($document->relationLoaded('invoices')) {
            return $document->invoices;
        }

        return $document->invoices()->get();
    }

    /**
     * @return iterable<int, Transaction>
     */
    private function transactions(Document $document): iterable
    {
        if ($document->relationLoaded('linkedTransactions')) {
            return $document->linkedTransactions;
        }

        return $document->linkedTransactions()->get();
    }

    /**
     * @return iterable<int, JournalEntry>
     */
    private function journals(Document $document): iterable
    {
        if ($document->relationLoaded('journalEntries')) {
            return $document->journalEntries;
        }

        return $document->journalEntries()->get();
    }

    /**
     * @return iterable<int, BankStatementEntry>
     */
    private function statementEntries(Document $document): iterable
    {
        $entries = $document->relationLoaded('bankStatementEntries')
            ? $document->bankStatementEntries
            : $document->bankStatementEntries()->get();

        return $entries->filter(fn (BankStatementEntry $entry) => $entry->transaction_id === null);
    }
}
