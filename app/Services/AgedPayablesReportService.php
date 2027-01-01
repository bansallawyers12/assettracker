<?php

namespace App\Services;

use App\Models\Transaction;
use Carbon\Carbon;

class AgedPayablesReportService
{
    public const TIMEZONE = 'Australia/Melbourne';

    /**
     * Current unpaid approved expense bills, grouped by vendor and aged by due date.
     *
     * @param  list<int>  $entityIds
     * @return array{
     *     as_of: string,
     *     as_of_label: string,
     *     is_consolidated: bool,
     *     rows: list<array<string, mixed>>,
     *     totals: array{current: float, days_1_30: float, days_31_60: float, days_61_90: float, older: float, total: float, bill_count: int, overdue: float}
     * }
     */
    public function report(array $entityIds, ?Carbon $asOf = null, ?int $vendorId = null): array
    {
        $asOf = ($asOf ?? Carbon::now(self::TIMEZONE))->copy()->timezone(self::TIMEZONE)->startOfDay();
        $ids = array_values(array_unique(array_filter(array_map('intval', $entityIds))));

        $bills = $ids === []
            ? collect()
            : Transaction::query()
                ->awaitingPayment()
                ->whereIn('business_entity_id', $ids)
                ->when($vendorId, fn ($query) => $query->where('vendor_id', $vendorId))
                ->with(['businessEntity', 'vendor', 'lines'])
                ->orderBy('due_date')
                ->orderBy('id')
                ->get()
                ->filter(fn (Transaction $transaction): bool => $transaction->direction === 'expense');

        $groups = [];

        foreach ($bills as $bill) {
            $amount = round((float) $bill->amount, 2);
            if ($amount <= 0.005) {
                continue;
            }

            $bucket = $this->bucket($bill, $asOf);
            $group = $this->groupIdentity($bill);
            $key = $group['key'];

            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'key' => $key,
                    'name' => $group['name'],
                    'entity_id' => (int) $bill->business_entity_id,
                    'entity_name' => $bill->businessEntity?->legal_name ?? 'Unknown entity',
                    'current' => 0.0,
                    'days_1_30' => 0.0,
                    'days_31_60' => 0.0,
                    'days_61_90' => 0.0,
                    'older' => 0.0,
                    'total' => 0.0,
                    'bill_count' => 0,
                    'bills' => [],
                ];
            }

            $groups[$key][$bucket] = round($groups[$key][$bucket] + $amount, 2);
            $groups[$key]['total'] = round($groups[$key]['total'] + $amount, 2);
            $groups[$key]['bill_count']++;
            $groups[$key]['bills'][] = [
                'id' => (int) $bill->id,
                'label' => $bill->invoice_number ?: ($bill->description ?: 'Bill'),
                'due_date' => $bill->due_date?->toDateString(),
                'due_label' => $bill->due_date?->format('d/m/Y') ?? 'No due date',
                'amount' => $amount,
                'bucket' => $bucket,
                'status' => $bill->payment_status,
                'url' => route('business-entities.transactions.edit', [$bill->business_entity_id, $bill]),
            ];
        }

        $rows = collect($groups)
            ->sortBy([
                ['name', 'asc'],
                ['entity_name', 'asc'],
            ])
            ->values()
            ->all();

        return [
            'as_of' => $asOf->toDateString(),
            'as_of_label' => $asOf->format('j M Y'),
            'is_consolidated' => count($ids) > 1,
            'rows' => $rows,
            'totals' => $this->totals($rows),
        ];
    }

    /**
     * @return 'current'|'days_1_30'|'days_31_60'|'days_61_90'|'older'
     */
    public function bucket(Transaction $bill, Carbon $asOf): string
    {
        if ($bill->due_date === null) {
            return 'current';
        }

        $dueDate = $bill->due_date->toDateString();
        $asOfDate = $asOf->toDateString();
        if ($dueDate >= $asOfDate) {
            return 'current';
        }

        $daysOverdue = (int) Carbon::parse($dueDate)->diffInDays(Carbon::parse($asOfDate));

        return match (true) {
            $daysOverdue <= 30 => 'days_1_30',
            $daysOverdue <= 60 => 'days_31_60',
            $daysOverdue <= 90 => 'days_61_90',
            default => 'older',
        };
    }

    /**
     * @return array{key: string, name: string}
     */
    private function groupIdentity(Transaction $bill): array
    {
        if ($bill->vendor_id) {
            $name = trim((string) ($bill->vendor?->name ?? $bill->vendor_name));

            return [
                'key' => $bill->business_entity_id.'|vendor|'.$bill->vendor_id,
                'name' => $name !== '' ? $name : 'Unnamed vendor',
            ];
        }

        $vendor = trim((string) ($bill->vendor_display ?? ''));
        $name = $vendor !== '' ? $vendor : 'No vendor';

        return [
            'key' => $bill->business_entity_id.'|name|'.mb_strtolower($name),
            'name' => $name,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{current: float, days_1_30: float, days_31_60: float, days_61_90: float, older: float, total: float, bill_count: int, overdue: float}
     */
    private function totals(array $rows): array
    {
        $totals = [
            'current' => 0.0,
            'days_1_30' => 0.0,
            'days_31_60' => 0.0,
            'days_61_90' => 0.0,
            'older' => 0.0,
            'total' => 0.0,
            'bill_count' => 0,
            'overdue' => 0.0,
        ];

        foreach ($rows as $row) {
            foreach (['current', 'days_1_30', 'days_31_60', 'days_61_90', 'older', 'total'] as $column) {
                $totals[$column] = round($totals[$column] + (float) $row[$column], 2);
            }
            $totals['bill_count'] += (int) $row['bill_count'];
        }

        $totals['overdue'] = round($totals['total'] - $totals['current'], 2);

        return $totals;
    }

    /**
     * @param  array<string, mixed>  $report
     */
    public function csv(array $report, string $scopeLabel): string
    {
        $handle = fopen('php://temp', 'r+');
        if ($handle === false) {
            return '';
        }

        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, ['Report', 'Aged payables']);
        fputcsv($handle, ['As of', $report['as_of']]);
        fputcsv($handle, ['Entity scope', $scopeLabel]);
        fputcsv($handle, ['Note', 'Amounts are unpaid approved expense bills, aged by due date. Drafts are left out.']);
        fputcsv($handle, []);

        $headers = ['Vendor'];
        if (! empty($report['is_consolidated'])) {
            $headers[] = 'Entity';
        }
        $headers = array_merge($headers, ['Current', '1-30', '31-60', '61-90', 'Older', 'Total', 'Bills']);
        fputcsv($handle, $headers);

        foreach ($report['rows'] as $row) {
            $line = [$row['name']];
            if (! empty($report['is_consolidated'])) {
                $line[] = $row['entity_name'];
            }
            fputcsv($handle, array_merge($line, [
                number_format((float) $row['current'], 2, '.', ''),
                number_format((float) $row['days_1_30'], 2, '.', ''),
                number_format((float) $row['days_31_60'], 2, '.', ''),
                number_format((float) $row['days_61_90'], 2, '.', ''),
                number_format((float) $row['older'], 2, '.', ''),
                number_format((float) $row['total'], 2, '.', ''),
                (string) $row['bill_count'],
            ]));
        }

        $totalLine = ['Total'];
        if (! empty($report['is_consolidated'])) {
            $totalLine[] = '';
        }
        fputcsv($handle, array_merge($totalLine, [
            number_format((float) $report['totals']['current'], 2, '.', ''),
            number_format((float) $report['totals']['days_1_30'], 2, '.', ''),
            number_format((float) $report['totals']['days_31_60'], 2, '.', ''),
            number_format((float) $report['totals']['days_61_90'], 2, '.', ''),
            number_format((float) $report['totals']['older'], 2, '.', ''),
            number_format((float) $report['totals']['total'], 2, '.', ''),
            (string) $report['totals']['bill_count'],
        ]));

        rewind($handle);
        $csv = stream_get_contents($handle) ?: '';
        fclose($handle);

        return $csv;
    }
}
