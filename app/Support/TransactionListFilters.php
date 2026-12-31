<?php

namespace App\Support;

use App\Models\Transaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class TransactionListFilters
{
    /**
     * @return array{
     *     q: ?string,
     *     date_from: ?string,
     *     date_to: ?string,
     *     entity_id: ?int,
     *     entity_ids: list<int>,
     *     scope: ?string,
     *     type: ?string,
     *     direction: ?string,
     *     payment_status: ?string,
     *     match_status: ?string,
     *     subject_to_bas: ?string,
     *     is_flagged: ?string,
     *     cash_dated: ?string,
     *     vendor_id: ?int
     * }
     */
    public static function empty(): array
    {
        return [
            'q' => null,
            'date_from' => null,
            'date_to' => null,
            'entity_id' => null,
            'entity_ids' => [],
            'scope' => null,
            'type' => null,
            'direction' => null,
            'payment_status' => null,
            'match_status' => null,
            'subject_to_bas' => null,
            'is_flagged' => null,
            'cash_dated' => null,
            'vendor_id' => null,
        ];
    }

    /**
     * @return array{
     *     q: ?string,
     *     date_from: ?string,
     *     date_to: ?string,
     *     entity_id: ?int,
     *     entity_ids: list<int>,
     *     scope: ?string,
     *     type: ?string,
     *     direction: ?string,
     *     payment_status: ?string,
     *     match_status: ?string,
     *     subject_to_bas: ?string,
     *     is_flagged: ?string,
     *     cash_dated: ?string,
     *     gst_activity: ?string,
     *     gst_component: ?string,
     *     vendor_id: ?int
     * }
     */
    public static function fromRequest(Request $request): array
    {
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:255'],
            'date_from' => ['nullable', 'date'],
            'date_to' => ['nullable', 'date', 'after_or_equal:date_from'],
            'entity_id' => ['nullable', 'integer'],
            'entity_ids' => ['nullable', 'array'],
            'entity_ids.*' => ['integer'],
            'scope' => ['nullable', 'in:all,selected'],
            'vendor_id' => ['nullable', 'integer', Rule::exists('vendors', 'id')],
            'type' => ['nullable', 'string', Rule::in(array_keys(Transaction::allTypes()))],
            'direction' => ['nullable', Rule::in(['income', 'expense'])],
            'payment_status' => ['nullable', Rule::in(Transaction::paymentStatuses())],
            'match_status' => ['nullable', Rule::in(['matched', 'unmatched'])],
            'subject_to_bas' => ['nullable', Rule::in(['yes', 'no'])],
            'is_flagged' => ['nullable', Rule::in(['yes', 'no'])],
            'cash_dated' => ['nullable', 'boolean'],
            'gst_activity' => ['nullable', 'boolean'],
            'gst_component' => ['nullable', Rule::in(['credits', 'expenses'])],
        ]);

        $q = isset($validated['q']) ? trim((string) $validated['q']) : '';
        $entityIds = self::normalizeEntityIds($validated['entity_ids'] ?? []);
        $scope = $validated['scope'] ?? null;

        if ($scope === 'selected' && $entityIds === []) {
            $scope = null;
        }

        if ($scope !== 'selected') {
            $entityIds = [];
        }

        return [
            'q' => $q !== '' ? $q : null,
            'date_from' => $validated['date_from'] ?? null,
            'date_to' => $validated['date_to'] ?? null,
            'entity_id' => isset($validated['entity_id']) ? (int) $validated['entity_id'] : null,
            'entity_ids' => $entityIds,
            'scope' => $scope,
            'vendor_id' => isset($validated['vendor_id']) ? (int) $validated['vendor_id'] : null,
            'type' => $validated['type'] ?? null,
            'direction' => $validated['direction'] ?? null,
            'payment_status' => $validated['payment_status'] ?? null,
            'match_status' => $validated['match_status'] ?? null,
            'subject_to_bas' => $validated['subject_to_bas'] ?? null,
            'is_flagged' => $validated['is_flagged'] ?? null,
            'cash_dated' => $request->boolean('cash_dated') ? '1' : null,
            'gst_activity' => $request->boolean('gst_activity') ? '1' : null,
            'gst_component' => $validated['gst_component'] ?? null,
        ];
    }

    /**
     * @param  Builder<Transaction>|Relation<Transaction>  $query
     * @param  array{
     *     q: ?string,
     *     date_from: ?string,
     *     date_to: ?string,
     *     entity_id: ?int,
     *     entity_ids?: list<int>,
     *     type: ?string,
     *     direction: ?string,
     *     payment_status: ?string,
     *     match_status: ?string,
     *     subject_to_bas: ?string,
     *     is_flagged: ?string,
     *     cash_dated?: ?string,
     *     gst_activity?: ?string,
     *     gst_component?: ?string,
     *     vendor_id?: ?int
     * }  $filters
     */
    public static function apply(Builder|Relation $query, array $filters, ?int $contextEntityId = null): void
    {
        // Qualify columns so filters stay valid when callers join related tables
        // (e.g. global index sort by entity/asset — those tables also have description / business_entity_id).
        $table = self::table($query);

        if ($filters['q']) {
            $like = '%'.$filters['q'].'%';
            $query->where(function ($w) use ($like, $table) {
                $w->where($table.'.description', 'like', $like)
                    ->orWhere($table.'.comments', 'like', $like)
                    ->orWhere($table.'.invoice_number', 'like', $like)
                    ->orWhere($table.'.vendor_name', 'like', $like)
                    ->orWhereHas('vendor', fn ($vq) => $vq->where('name', 'like', $like))
                    ->orWhereHas('lines', function ($lq) use ($like) {
                        $lq->where('description', 'like', $like)
                            ->orWhere('vendor_name', 'like', $like);
                    });
            });
        }

        if (! empty($filters['cash_dated'])) {
            $cashDate = 'COALESCE('.$table.'.paid_at, '.$table.'.date)';
            if ($filters['date_from']) {
                $query->whereRaw($cashDate.' >= ?', [$filters['date_from']]);
            }
            if ($filters['date_to']) {
                $query->whereRaw($cashDate.' <= ?', [$filters['date_to']]);
            }
        } else {
            if ($filters['date_from']) {
                $query->whereDate($table.'.date', '>=', $filters['date_from']);
            }

            if ($filters['date_to']) {
                $query->whereDate($table.'.date', '<=', $filters['date_to']);
            }
        }

        if ($contextEntityId === null && ! empty($filters['entity_ids'])) {
            $query->whereIn($table.'.business_entity_id', $filters['entity_ids']);
        } elseif ($contextEntityId === null && $filters['entity_id']) {
            $query->where($table.'.business_entity_id', $filters['entity_id']);
        }

        if (! empty($filters['vendor_id'])) {
            $vendorId = (int) $filters['vendor_id'];
            $query->where(function ($vendorQuery) use ($vendorId, $table) {
                $vendorQuery->where($table.'.vendor_id', $vendorId)
                    ->orWhereHas('lines', fn ($lines) => $lines->where('vendor_id', $vendorId));
            });
        }

        if ($filters['type']) {
            $type = $filters['type'];
            $query->where(function ($q) use ($type, $table) {
                $q->where($table.'.transaction_type', $type)
                    ->orWhereHas('lines', fn ($lq) => $lq->where('transaction_type', $type));
            });
        }

        if ($filters['direction']) {
            $typeKeys = $filters['direction'] === 'income'
                ? array_keys(Transaction::$incomeTypes)
                : array_keys(Transaction::$expenseTypes);
            // Internal transfers can be money in or out; include them in either direction filter.
            $typeKeys[] = Transaction::TYPE_INTERNAL_TRANSFER;
            $query->where(function ($q) use ($typeKeys, $table) {
                $q->whereIn($table.'.transaction_type', $typeKeys)
                    ->orWhere(function ($q2) use ($typeKeys, $table) {
                        $q2->where($table.'.transaction_type', Transaction::TYPE_SPLIT)
                            ->whereHas('lines', fn ($lq) => $lq->whereIn('transaction_type', $typeKeys));
                    });
            });
        }

        if ($filters['payment_status']) {
            $query->where($table.'.payment_status', $filters['payment_status']);
        }

        if ($filters['match_status'] === 'matched') {
            $query->whereHas('bankStatementEntries');
        } elseif ($filters['match_status'] === 'unmatched') {
            $query->whereDoesntHave('bankStatementEntries');
        }

        if ($filters['subject_to_bas']) {
            $query->where($table.'.subject_to_bas', $filters['subject_to_bas'] === 'yes');
        }

        if ($filters['is_flagged']) {
            $query->where($table.'.is_flagged', $filters['is_flagged'] === 'yes');
        }

        if (! empty($filters['gst_activity'])) {
            $excluded = array_values(array_unique(array_merge(
                Transaction::paygPaymentTypes(),
                Transaction::gstRemittanceTypes(),
                Transaction::gstWorksheetExcludedTypes(),
            )));
            $direction = $filters['direction'] ?? null;
            $query->where(function ($q) use ($excluded, $table, $direction) {
                $q->where(function ($header) use ($excluded, $table) {
                    $header->where($table.'.transaction_type', '!=', Transaction::TYPE_SPLIT)
                        ->whereNotIn($table.'.transaction_type', $excluded);
                })->orWhere(function ($split) use ($excluded, $table, $direction) {
                    $split->where($table.'.transaction_type', Transaction::TYPE_SPLIT)
                        ->whereHas('lines', function ($lq) use ($excluded, $direction) {
                            $lq->whereNotIn('transaction_type', $excluded);
                            if ($direction === 'income') {
                                $lq->whereIn('transaction_type', array_keys(Transaction::$incomeTypes));
                            } elseif ($direction === 'expense') {
                                $lq->whereIn('transaction_type', array_keys(Transaction::$expenseTypes));
                            }
                        });
                });
            });
        }
    }

    /**
     * @param  Builder<Transaction>|Relation<Transaction>  $query
     */
    private static function table(Builder|Relation $query): string
    {
        if ($query instanceof Relation) {
            return $query->getRelated()->getTable();
        }

        return $query->getModel()->getTable();
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public static function isActive(array $filters): bool
    {
        return collect($filters)->contains(function ($value): bool {
            if (is_array($value)) {
                return $value !== [];
            }

            return $value !== null && $value !== '';
        });
    }

    /**
     * A report can open this list for several entities, or for every entity.
     * That scope stays on this page and does not change the header choice.
     *
     * @param  array<string, mixed>  $filters
     */
    public static function usesReportEntityScope(array $filters): bool
    {
        return ($filters['scope'] ?? null) === 'all' || ! empty($filters['entity_ids']);
    }

    /**
     * @return list<int>
     */
    public static function normalizeEntityIds(mixed $entityIds): array
    {
        if (! is_array($entityIds)) {
            return [];
        }

        return collect($entityIds)
            ->filter(fn ($id) => is_numeric($id) && (int) $id > 0)
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  array{
     *     q: ?string,
     *     date_from: ?string,
     *     date_to: ?string,
     *     entity_id: ?int,
     *     entity_ids?: list<int>,
     *     scope?: ?string,
     *     type: ?string,
     *     direction: ?string,
     *     payment_status: ?string,
     *     match_status: ?string,
     *     subject_to_bas: ?string,
     *     is_flagged: ?string,
     *     cash_dated?: ?string,
     *     gst_activity?: ?string,
     *     gst_component?: ?string,
     *     vendor_id?: ?int
     * }  $filters
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    public static function queryParams(array $filters, array $extra = [], bool $includeEntityId = true): array
    {
        $entityIds = self::normalizeEntityIds($filters['entity_ids'] ?? []);
        $scope = $filters['scope'] ?? null;

        $params = array_merge($extra, [
            'q' => $filters['q'] ?? null,
            'date_from' => $filters['date_from'] ?? null,
            'date_to' => $filters['date_to'] ?? null,
            'entity_id' => $includeEntityId ? ($filters['entity_id'] ?? null) : null,
            'scope' => in_array($scope, ['all', 'selected'], true) ? $scope : null,
            'entity_ids' => $scope === 'selected' && $entityIds !== [] ? $entityIds : null,
            'vendor_id' => $filters['vendor_id'] ?? null,
            'type' => $filters['type'] ?? null,
            'direction' => $filters['direction'] ?? null,
            'payment_status' => $filters['payment_status'] ?? null,
            'match_status' => $filters['match_status'] ?? null,
            'subject_to_bas' => $filters['subject_to_bas'] ?? null,
            'is_flagged' => $filters['is_flagged'] ?? null,
            'cash_dated' => $filters['cash_dated'] ?? null,
            'gst_activity' => $filters['gst_activity'] ?? null,
            'gst_component' => $filters['gst_component'] ?? null,
        ]);

        return array_filter(
            $params,
            fn ($value) => $value !== null && $value !== '' && $value !== []
        );
    }

    /**
     * Rebuild a safe All Transactions query from a return_query string.
     *
     * @return array<string, mixed>
     */
    public static function returnParamsFromQuery(mixed $query): array
    {
        if (! is_string($query) || $query === '') {
            return [];
        }

        parse_str($query, $parsed);

        if (! is_array($parsed)) {
            return [];
        }

        $allowed = [
            'q',
            'date_from',
            'date_to',
            'entity_id',
            'scope',
            'vendor_id',
            'type',
            'direction',
            'payment_status',
            'match_status',
            'subject_to_bas',
            'is_flagged',
            'cash_dated',
            'gst_activity',
            'gst_component',
            'sort',
            'order',
            'page',
            'all_dates',
        ];

        $params = [];

        foreach ($allowed as $key) {
            if (! array_key_exists($key, $parsed)) {
                continue;
            }

            $value = $parsed[$key];

            if (! is_scalar($value) || $value === '') {
                continue;
            }

            $params[$key] = $value;
        }

        $entityIds = self::normalizeEntityIds($parsed['entity_ids'] ?? []);
        if (($params['scope'] ?? null) === 'selected' && $entityIds !== []) {
            $params['entity_ids'] = $entityIds;
        }

        return $params;
    }
}
