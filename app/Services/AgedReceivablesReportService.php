<?php

namespace App\Services;

use App\Models\Invoice;
use Carbon\Carbon;

class AgedReceivablesReportService
{
    public const TIMEZONE = 'Australia/Melbourne';

    /**
     * Current unpaid posted invoices, grouped by tenant or customer and aged by due date.
     *
     * @param  list<int>  $entityIds
     * @return array{
     *     as_of: string,
     *     as_of_label: string,
     *     is_consolidated: bool,
     *     rows: list<array<string, mixed>>,
     *     totals: array{current: float, days_1_30: float, days_31_60: float, days_61_90: float, older: float, total: float, invoice_count: int, overdue: float}
     * }
     */
    public function report(array $entityIds, ?Carbon $asOf = null): array
    {
        $asOf = ($asOf ?? Carbon::now(self::TIMEZONE))->copy()->timezone(self::TIMEZONE)->startOfDay();
        $ids = array_values(array_unique(array_filter(array_map('intval', $entityIds))));

        $invoices = $ids === []
            ? collect()
            : Invoice::query()
                ->unpaidPosted()
                ->whereIn('business_entity_id', $ids)
                ->with(['businessEntity', 'lease.tenant', 'paymentAllocations'])
                ->orderBy('due_date')
                ->orderBy('id')
                ->get();

        $groups = [];

        foreach ($invoices as $invoice) {
            $remaining = $invoice->amountDue();
            if ($remaining <= 0.005) {
                continue;
            }

            $bucket = $this->bucket($invoice, $asOf);
            $group = $this->groupIdentity($invoice);
            $key = $group['key'];

            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'key' => $key,
                    'name' => $group['name'],
                    'entity_id' => (int) $invoice->business_entity_id,
                    'entity_name' => $invoice->businessEntity?->legal_name ?? 'Unknown entity',
                    'current' => 0.0,
                    'days_1_30' => 0.0,
                    'days_31_60' => 0.0,
                    'days_61_90' => 0.0,
                    'older' => 0.0,
                    'total' => 0.0,
                    'invoice_count' => 0,
                    'invoices' => [],
                ];
            }

            $groups[$key][$bucket] = round($groups[$key][$bucket] + $remaining, 2);
            $groups[$key]['total'] = round($groups[$key]['total'] + $remaining, 2);
            $groups[$key]['invoice_count']++;
            $groups[$key]['invoices'][] = [
                'id' => (int) $invoice->id,
                'invoice_number' => $invoice->invoice_number,
                'due_date' => $invoice->due_date?->toDateString(),
                'due_label' => $invoice->due_date?->format('d/m/Y') ?? 'No due date',
                'remaining' => $remaining,
                'bucket' => $bucket,
                'status' => $invoice->status,
                'url' => route('business-entities.invoices.show', [$invoice->business_entity_id, $invoice]),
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
    public function bucket(Invoice $invoice, Carbon $asOf): string
    {
        if ($invoice->due_date === null) {
            return 'current';
        }

        $dueDate = $invoice->due_date->toDateString();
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
    private function groupIdentity(Invoice $invoice): array
    {
        $tenant = $invoice->lease?->tenant;
        if ($tenant !== null) {
            return [
                'key' => $invoice->business_entity_id.'|tenant|'.$tenant->id,
                'name' => trim((string) $tenant->name) !== '' ? (string) $tenant->name : 'Unnamed tenant',
            ];
        }

        $customer = trim((string) $invoice->customer_name);
        $name = $customer !== '' ? $customer : 'No customer';

        return [
            'key' => $invoice->business_entity_id.'|customer|'.mb_strtolower($name),
            'name' => $name,
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array{current: float, days_1_30: float, days_31_60: float, days_61_90: float, older: float, total: float, invoice_count: int, overdue: float}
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
            'invoice_count' => 0,
            'overdue' => 0.0,
        ];

        foreach ($rows as $row) {
            foreach (['current', 'days_1_30', 'days_31_60', 'days_61_90', 'older', 'total'] as $column) {
                $totals[$column] = round($totals[$column] + (float) $row[$column], 2);
            }
            $totals['invoice_count'] += (int) $row['invoice_count'];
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
        fputcsv($handle, ['Report', 'Aged receivables']);
        fputcsv($handle, ['As of', $report['as_of']]);
        fputcsv($handle, ['Entity scope', $scopeLabel]);
        fputcsv($handle, ['Note', 'Amounts are remaining balances on posted unpaid invoices, aged by due date.']);
        fputcsv($handle, []);

        $headers = ['Customer'];
        if (! empty($report['is_consolidated'])) {
            $headers[] = 'Entity';
        }
        $headers = array_merge($headers, ['Current', '1-30', '31-60', '61-90', 'Older', 'Total', 'Invoices']);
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
                (string) $row['invoice_count'],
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
            (string) $report['totals']['invoice_count'],
        ]));

        rewind($handle);
        $csv = stream_get_contents($handle) ?: '';
        fclose($handle);

        return $csv;
    }
}
