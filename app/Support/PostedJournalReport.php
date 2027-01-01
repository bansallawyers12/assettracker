<?php

namespace App\Support;

use App\Models\Asset;
use App\Models\BusinessEntity;
use App\Models\Invoice;
use App\Models\JournalEntry;
use App\Models\Transaction;
use Carbon\Carbon;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class PostedJournalReport
{
    public const SOURCE_ALL = 'all';

    public const SOURCE_INVOICE = 'invoice';

    public const SOURCE_TRANSACTION = 'transaction';

    public const SOURCE_DEPRECIATION = 'depreciation';

    public const SOURCE_DISPOSAL = 'disposal';

    public const SOURCE_MANUAL = 'manual';

    public const SOURCE_OPENING = 'opening_balance';

    public const PER_PAGE = 50;

    /**
     * @param  array<int>  $entityIds
     * @return array{
     *     entries: LengthAwarePaginator<int, JournalEntry>,
     *     period: array{start_date: string, end_date: string},
     *     source_filter: string,
     *     entry_count: int
     * }
     */
    public function paginateForEntities(
        array $entityIds,
        string $startDate,
        string $endDate,
        string $sourceFilter = self::SOURCE_ALL
    ): array {
        $query = $this->baseQuery($entityIds, $startDate, $endDate, $sourceFilter);
        $entryCount = (clone $query)->count();

        $entries = $query
            ->with(['businessEntity', 'journalLines.chartOfAccount', 'source'])
            ->withCount('journalLines')
            ->orderBy('entry_date')
            ->orderBy('id')
            ->paginate(self::PER_PAGE)
            ->withQueryString();

        return [
            'entries' => $entries,
            'period' => [
                'start_date' => Carbon::parse($startDate)->toDateString(),
                'end_date' => Carbon::parse($endDate)->toDateString(),
            ],
            'source_filter' => $this->normalizeSourceFilter($sourceFilter),
            'entry_count' => $entryCount,
        ];
    }

    /**
     * @param  array<int>  $entityIds
     * @return Collection<int, JournalEntry>
     */
    public function entriesForExport(
        array $entityIds,
        string $startDate,
        string $endDate,
        string $sourceFilter = self::SOURCE_ALL
    ): Collection {
        return $this->baseQuery($entityIds, $startDate, $endDate, $sourceFilter)
            ->with(['businessEntity', 'journalLines.chartOfAccount', 'source'])
            ->orderBy('entry_date')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  array<int>  $entityIds
     * @return array<string, mixed>
     */
    public function buildReport(
        array $entityIds,
        string $startDate,
        string $endDate,
        string $sourceFilter,
        string $formsScope
    ): array {
        $entities = BusinessEntity::query()
            ->whereIn('id', $entityIds)
            ->orderBy('legal_name')
            ->get();

        $list = $this->paginateForEntities($entityIds, $startDate, $endDate, $sourceFilter);

        return array_merge($list, [
            'business_entity' => $entities->count() === 1 ? $entities->first() : null,
            'business_entities' => $entities,
            'is_consolidated' => $entities->count() > 1,
            'forms_scope' => $formsScope,
            'forms_entity_ids' => array_values(array_map('intval', $entityIds)),
        ]);
    }

    public function sourceKey(JournalEntry $entry): string
    {
        if ($entry->source_type === null) {
            return $entry->isOpeningBalance() ? self::SOURCE_OPENING : self::SOURCE_MANUAL;
        }

        return match ($entry->source_type) {
            Invoice::class => self::SOURCE_INVOICE,
            Transaction::class => self::SOURCE_TRANSACTION,
            Asset::class => $this->assetSourceKey($entry),
            default => self::SOURCE_ALL,
        };
    }

    public function sourceLabel(JournalEntry $entry): string
    {
        return match ($this->sourceKey($entry)) {
            self::SOURCE_INVOICE => 'Invoice',
            self::SOURCE_TRANSACTION => 'Transaction',
            self::SOURCE_DEPRECIATION => 'Depreciation',
            self::SOURCE_DISPOSAL => 'Disposal',
            self::SOURCE_OPENING => 'Opening balance',
            self::SOURCE_MANUAL => 'Manual',
            default => 'Journal',
        };
    }

    /**
     * @param  array<string, mixed>  $report
     */
    public function sourceUrl(JournalEntry $entry, array $report = []): ?string
    {
        $sourceKey = $this->sourceKey($entry);
        $sourceId = (int) ($entry->source_id ?? 0);
        $entityId = (int) ($entry->source?->business_entity_id ?? $entry->business_entity_id);

        if ($sourceKey === self::SOURCE_MANUAL || $sourceKey === self::SOURCE_OPENING) {
            return route(
                'financial-reports.journal-entries.show',
                array_merge(
                    ['journalEntry' => $entry->id],
                    ReportScopeQuery::build(
                        (string) ($report['forms_scope'] ?? 'all'),
                        array_map('intval', $report['forms_entity_ids'] ?? [])
                    )
                )
            );
        }

        if ($sourceId < 1) {
            return null;
        }

        return match ($sourceKey) {
            self::SOURCE_TRANSACTION => route('transactions.show', $sourceId),
            self::SOURCE_INVOICE => $entityId > 0
                ? route('business-entities.invoices.show', [$entityId, $sourceId])
                : null,
            self::SOURCE_DEPRECIATION, self::SOURCE_DISPOSAL => $entityId > 0
                ? route('business-entities.assets.show', [$entityId, $sourceId])
                : null,
            default => null,
        };
    }

    /**
     * @return array<string, string>
     */
    public static function sourceFilterOptions(): array
    {
        return [
            self::SOURCE_ALL => 'All sources',
            self::SOURCE_INVOICE => 'Invoices',
            self::SOURCE_TRANSACTION => 'Transactions',
            self::SOURCE_DEPRECIATION => 'Depreciation',
            self::SOURCE_DISPOSAL => 'Disposals',
            self::SOURCE_MANUAL => 'Manual journals',
            self::SOURCE_OPENING => 'Opening balances',
        ];
    }

    /**
     * @param  array<int>  $entityIds
     * @return Builder<JournalEntry>
     */
    private function baseQuery(
        array $entityIds,
        string $startDate,
        string $endDate,
        string $sourceFilter
    ): Builder {
        $start = Carbon::parse($startDate)->toDateString();
        $end = Carbon::parse($endDate)->toDateString();
        $sourceFilter = $this->normalizeSourceFilter($sourceFilter);

        $query = JournalEntry::query()
            ->where('is_posted', true)
            ->whereColumn('total_debit', 'total_credit')
            ->whereIn('business_entity_id', $entityIds)
            ->whereDate('entry_date', '>=', $start)
            ->whereDate('entry_date', '<=', $end);

        return $this->applySourceFilter($query, $sourceFilter);
    }

    /**
     * @param  Builder<JournalEntry>  $query
     * @return Builder<JournalEntry>
     */
    private function applySourceFilter(Builder $query, string $sourceFilter): Builder
    {
        return match ($sourceFilter) {
            self::SOURCE_INVOICE => $query->where('source_type', Invoice::class),
            self::SOURCE_TRANSACTION => $query->where('source_type', Transaction::class),
            self::SOURCE_DEPRECIATION => $query->where('source_type', Asset::class)
                ->where('reference_number', 'not like', 'DISP-%')
                ->where('reference_number', 'not like', 'REV-DISP-%'),
            self::SOURCE_DISPOSAL => $query->where('source_type', Asset::class)
                ->where(function ($disposalQuery) {
                    $disposalQuery->where('reference_number', 'like', 'DISP-%')
                        ->orWhere('reference_number', 'like', 'REV-DISP-%');
                }),
            self::SOURCE_MANUAL => $query->whereNull('source_type')
                ->where('reference_number', 'not like', 'OPEN-%'),
            self::SOURCE_OPENING => $query->whereNull('source_type')
                ->where('reference_number', 'like', 'OPEN-%'),
            default => $query,
        };
    }

    private function assetSourceKey(JournalEntry $entry): string
    {
        $reference = (string) ($entry->reference_number ?? '');

        if (str_starts_with($reference, 'DISP-') || str_starts_with($reference, 'REV-DISP-')) {
            return self::SOURCE_DISPOSAL;
        }

        return self::SOURCE_DEPRECIATION;
    }

    private function normalizeSourceFilter(string $sourceFilter): string
    {
        return array_key_exists($sourceFilter, self::sourceFilterOptions())
            ? $sourceFilter
            : self::SOURCE_ALL;
    }
}
