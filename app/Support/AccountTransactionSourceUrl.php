<?php

namespace App\Support;

class AccountTransactionSourceUrl
{
    /**
     * Resolve the source page for an account-transactions line.
     *
     * @param  array<string, mixed>  $line
     * @param  array<string, mixed>  $report
     */
    public static function forLine(array $line, array $report = []): ?string
    {
        $sourceType = $line['source_type'] ?? null;
        $sourceId = isset($line['source_id']) ? (int) $line['source_id'] : 0;
        $sourceEntityId = isset($line['source_entity_id']) ? (int) $line['source_entity_id'] : 0;

        if (! is_string($sourceType) || $sourceId < 1) {
            return null;
        }

        return match ($sourceType) {
            'transaction' => route('transactions.show', $sourceId),
            'invoice' => $sourceEntityId > 0
                ? route('business-entities.invoices.show', [$sourceEntityId, $sourceId])
                : null,
            'journal' => route(
                'financial-reports.journal-entries.show',
                array_merge(
                    ['journalEntry' => $sourceId],
                    ReportScopeQuery::build(
                        (string) ($report['forms_scope'] ?? 'all'),
                        array_map('intval', $report['forms_entity_ids'] ?? [])
                    )
                )
            ),
            'asset' => $sourceEntityId > 0
                ? route('business-entities.assets.show', [$sourceEntityId, $sourceId])
                : null,
            default => null,
        };
    }
}
