<?php

namespace App\Support;

use App\Services\FinancialReportService;
use Carbon\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FinancialReportCsvExporter
{
    public const SUPPORTING_ENTRIES_EPOCH = '1970-01-01';

    public function __construct(private FinancialReportService $financialReportService) {}

    /**
     * @param  array<string, mixed>  $report
     */
    public function accountTransactions(array $report): StreamedResponse
    {
        $start = Carbon::parse($report['period']['start_date'])->toDateString();
        $end = Carbon::parse($report['period']['end_date'])->toDateString();
        $filename = 'account-transactions-'.$start.'-to-'.$end.'.csv';
        $consolidated = (bool) ($report['is_consolidated'] ?? false);

        return $this->streamDownload($filename, function ($out) use ($report, $start, $end, $consolidated) {
            $this->writeMeta($out, 'Account Transactions', $report, [
                'Period' => $start.' to '.$end,
            ], 'Lines match the Account Transactions report, including opening and closing balances for each account.');

            $this->writeBlank($out);
            $headers = ['Account code', 'Account name', 'Payment date'];
            if ($consolidated) {
                $headers[] = 'Entity';
            }
            $this->writeRow($out, array_merge($headers, [
                'Reference',
                'Description',
                'Paid by',
                'Received by',
                'Bank account',
                'Type',
                'Asset',
                'Debit',
                'Credit',
                'Gross',
                'GST',
                'Balance',
            ]));

            $accounts = $report['accounts'] ?? [];
            if ($accounts === []) {
                $this->writeRow($out, ['(No transactions found for this period)']);

                return;
            }

            foreach ($accounts as $block) {
                $account = $block['account'] ?? null;
                if ($account === null) {
                    continue;
                }

                $this->writeAccountTransactionBalanceRow(
                    $out,
                    $account,
                    $start,
                    'Opening balance',
                    (float) ($block['opening_balance'] ?? 0),
                    $consolidated
                );

                $lines = $block['lines'] ?? [];
                if ($lines === []) {
                    $this->writeRow($out, array_merge(
                        [(string) $account->account_code, (string) $account->account_name],
                        $consolidated ? ['', ''] : [''],
                        ['', 'No transactions in this period']
                    ));
                }

                foreach ($lines as $line) {
                    $cells = [
                        (string) $account->account_code,
                        (string) $account->account_name,
                        $this->formatLineDate($line['date'] ?? null),
                    ];
                    if ($consolidated) {
                        $cells[] = $this->blankDash($line['booking_entity_name'] ?? $line['entity_name'] ?? '');
                    }
                    $debit = $line['debit'] ?? null;
                    $credit = $line['credit'] ?? null;
                    $gross = $line['gross'] ?? null;
                    $gst = $line['gst'] ?? null;
                    $this->writeRow($out, array_merge($cells, [
                        $this->blankDash($line['reference'] ?? ''),
                        $this->blankDash($line['description'] ?? ''),
                        $this->blankDash($line['paid_by'] ?? ''),
                        $this->blankDash($line['received_by'] ?? ''),
                        $this->blankDash($line['bank_account'] ?? ''),
                        $this->blankDash($line['transaction_type'] ?? ''),
                        $this->blankDash($line['asset_name'] ?? ''),
                        $debit !== null ? number_format((float) $debit, 2, '.', '') : '',
                        $credit !== null ? number_format((float) $credit, 2, '.', '') : '',
                        $gross !== null ? number_format((float) $gross, 2, '.', '') : '',
                        $gst !== null ? number_format((float) $gst, 2, '.', '') : '',
                        number_format((float) ($line['running_balance'] ?? 0), 2, '.', ''),
                    ]));
                }

                $this->writeAccountTransactionBalanceRow(
                    $out,
                    $account,
                    $end,
                    'Closing balance',
                    (float) ($block['closing_balance'] ?? 0),
                    $consolidated
                );
            }
        });
    }

    /**
     * @param  resource  $out
     * @param  object{account_code: string, account_name: string}  $account
     */
    private function writeAccountTransactionBalanceRow(
        $out,
        object $account,
        string $date,
        string $label,
        float $balance,
        bool $consolidated
    ): void {
        $cells = [
            (string) $account->account_code,
            (string) $account->account_name,
            $date,
        ];
        if ($consolidated) {
            $cells[] = '';
        }

        $this->writeRow($out, array_merge($cells, [
            '',
            $label,
            '',
            '',
            '',
            '',
            '',
            '',
            '',
            '',
            '',
            number_format($balance, 2, '.', ''),
        ]));
    }

    private function blankDash(mixed $value): string
    {
        $text = trim((string) $value);

        return in_array($text, ['', '—', '–'], true) ? '' : $text;
    }

    /**
     * @param  array<string, mixed>  $report
     */
    public function profitLoss(array $report): StreamedResponse
    {
        $start = Carbon::parse($report['period']['start_date'])->toDateString();
        $end = Carbon::parse($report['period']['end_date'])->toDateString();
        $filename = 'profit-loss-'.$start.'-to-'.$end.'.csv';
        $comparing = ComparativeFinancialReport::isEnabled($report['compare'] ?? null);
        $monthly = ($report['columns'] ?? 'total') === 'month';
        $monthColumns = $monthly ? ($report['month_columns'] ?? []) : [];

        return $this->streamDownload($filename, function ($out) use ($report, $start, $end, $comparing, $monthly, $monthColumns) {
            $this->writeMeta($out, 'Profit & Loss', $report, [
                'Period' => ComparativeFinancialReport::periodColumnLabel($start, $end),
            ]);

            if ($comparing) {
                $this->writeRow($out, ['Compare', $report['comparison']['prior_label'] ?? 'Prior year']);
            }
            if ($monthly) {
                $this->writeRow($out, ['Columns', 'By month']);
            }

            $this->writeBlank($out);
            $this->writeSection($out, 'Statement');

            if ($comparing) {
                $this->writeRow($out, [
                    'Section',
                    'Category',
                    'Account code',
                    'Account name',
                    $report['comparison']['current_label'] ?? 'Current',
                    $report['comparison']['prior_label'] ?? 'Prior',
                    '$ Change',
                ]);
            } elseif ($monthly) {
                $headers = ['Section', 'Category', 'Account code', 'Account name'];
                foreach ($monthColumns as $column) {
                    $headers[] = $column['label'];
                }
                $headers[] = 'Total';
                $this->writeRow($out, $headers);
            } else {
                $this->writeRow($out, ['Section', 'Category', 'Account code', 'Account name', 'Amount']);
            }

            $this->writeProfitLossSection($out, 'Income', $report['income'] ?? [], true, $comparing, $monthly, $monthColumns);
            $this->writeProfitLossTotals($out, 'Total Income', $report['income'] ?? [], true, $comparing, $monthly, $monthColumns);

            $this->writeProfitLossSection($out, 'Expenses', $report['expenses'] ?? [], false, $comparing, $monthly, $monthColumns);
            $this->writeProfitLossTotals($out, 'Total Expenses', $report['expenses'] ?? [], false, $comparing, $monthly, $monthColumns);

            $net = (float) ($report['net_profit'] ?? 0);
            $priorNet = (float) ($report['prior_net_profit'] ?? 0);
            $variance = (float) ($report['net_profit_variance'] ?? ($net - $priorNet));
            $label = $net >= 0 ? 'Net Profit' : 'Net Loss';

            if ($comparing) {
                $this->writeRow($out, [
                    $label,
                    '',
                    '',
                    '',
                    $this->formatMoney($net, parenthesesForNegative: true),
                    $this->formatMoney($priorNet, parenthesesForNegative: true),
                    ComparativeFinancialReport::formatVariance($variance, true),
                ]);
            } elseif ($monthly) {
                $cells = [$label, '', '', ''];
                foreach ($monthColumns as $column) {
                    $monthNet = (float) ($report['month_net_profits'][$column['key']] ?? 0);
                    $cells[] = $this->formatMoney($monthNet, parenthesesForNegative: true);
                }
                $cells[] = $this->formatMoney($net, parenthesesForNegative: true);
                $this->writeRow($out, $cells);
            } else {
                $this->writeRow($out, [$label, '', '', '', $this->formatMoney($net, parenthesesForNegative: true)]);
            }

            $this->writeEntityBreakdownProfitLoss($out, $report);

            $accountIds = $this->profitLossAccountIds($report);
            $this->writeSupportingEntries(
                $out,
                $report,
                $start,
                $end,
                $accountIds,
                'Supporting entries (current period)'
            );

            if ($comparing) {
                [$priorStart, $priorEnd] = isset($report['comparison']['prior_period']['start_date'], $report['comparison']['prior_period']['end_date'])
                    ? [
                        Carbon::parse($report['comparison']['prior_period']['start_date'])->toDateString(),
                        Carbon::parse($report['comparison']['prior_period']['end_date'])->toDateString(),
                    ]
                    : ComparativeFinancialReport::priorYearPeriod($start, $end);

                $this->writeSupportingEntries(
                    $out,
                    $report,
                    $priorStart,
                    $priorEnd,
                    $accountIds,
                    'Supporting entries (prior period)'
                );
            }
        });
    }

    /**
     * @param  array<string, mixed>  $report
     */
    public function trialBalance(array $report): StreamedResponse
    {
        $asOf = Carbon::parse($report['as_of_date'])->toDateString();
        $filename = 'trial-balance-as-at-'.$asOf.'.csv';

        return $this->streamDownload($filename, function ($out) use ($report, $asOf) {
            $this->writeMeta($out, 'Trial Balance', $report, [
                'As at' => Carbon::parse($asOf)->format('j M Y'),
                'Income and expenses from' => Carbon::parse($report['financial_year_start'])->format('j M Y'),
            ], 'Posted journals only. Income and expenses are the current financial year; earlier years are in Prior years\' earnings. Bank/Cash is the raw ledger total and can differ from the balance sheet after cross-entity payments.');

            $this->writeBlank($out);
            $this->writeRow($out, ['Account code', 'Account name', 'Debit', 'Credit']);

            foreach ($report['rows'] ?? [] as $row) {
                $this->writeRow($out, [
                    (string) ($row['account_code'] ?? ''),
                    (string) ($row['account_name'] ?? ''),
                    ((float) ($row['debit'] ?? 0)) > 0 ? number_format((float) $row['debit'], 2, '.', '') : '',
                    ((float) ($row['credit'] ?? 0)) > 0 ? number_format((float) $row['credit'], 2, '.', '') : '',
                ]);
            }

            $this->writeRow($out, [
                '',
                'Total',
                number_format((float) ($report['total_debit'] ?? 0), 2, '.', ''),
                number_format((float) ($report['total_credit'] ?? 0), 2, '.', ''),
            ]);
        });
    }

    public function balanceSheet(array $report): StreamedResponse
    {
        $asOf = Carbon::parse($report['as_of_date'])->toDateString();
        $filename = 'balance-sheet-as-at-'.$asOf.'.csv';
        $comparing = ComparativeFinancialReport::isEnabled($report['compare'] ?? null);

        return $this->streamDownload($filename, function ($out) use ($report, $asOf, $comparing) {
            $this->writeMeta($out, 'Balance Sheet', $report, [
                'As at' => Carbon::parse($asOf)->format('j M Y'),
            ]);

            if ($comparing) {
                $compareLabel = ($report['compare'] ?? '') === ComparativeFinancialReport::COMPARE_PRIOR_MONTH
                    ? 'Prior month'
                    : 'Prior year';
                $this->writeRow($out, ['Compare', $report['comparison']['prior_label'] ?? $compareLabel]);
            }

            $this->writeBlank($out);
            $this->writeSection($out, 'Statement');

            if ($comparing) {
                $this->writeRow($out, [
                    'Section',
                    'Category',
                    'Account code',
                    'Account name',
                    $report['comparison']['current_label'] ?? 'Current',
                    $report['comparison']['prior_label'] ?? 'Prior',
                    'Movement',
                ]);
            } else {
                $this->writeRow($out, ['Section', 'Category', 'Account code', 'Account name', 'Amount (debit - credit)']);
            }

            $this->writeBalanceSheetSection($out, 'Assets', $report['assets'] ?? [], $comparing);
            $this->writeBalanceSheetTotalRow($out, 'Total Assets', (float) ($report['total_assets'] ?? 0), (float) ($report['prior_total_assets'] ?? 0), (float) ($report['total_assets_variance'] ?? 0), $comparing);

            $this->writeBalanceSheetSection($out, 'Liabilities', $report['liabilities'] ?? [], $comparing);
            $this->writeBalanceSheetTotalRow(
                $out,
                'Total Liabilities',
                (float) (($report['liabilities']['total'] ?? 0)),
                (float) (($report['liabilities']['prior_total'] ?? 0)),
                (float) (($report['liabilities']['total_variance'] ?? 0)),
                $comparing
            );

            $this->writeBalanceSheetSection($out, 'Equity', $report['equity'] ?? [], $comparing);
            $this->writeBalanceSheetTotalRow(
                $out,
                'Total Equity',
                (float) (($report['equity']['total'] ?? 0)),
                (float) (($report['equity']['prior_total'] ?? 0)),
                (float) (($report['equity']['total_variance'] ?? 0)),
                $comparing
            );

            $this->writeBalanceSheetTotalRow(
                $out,
                'Total Liabilities & Equity',
                (float) ($report['total_liabilities_equity'] ?? 0),
                (float) ($report['prior_total_liabilities_equity'] ?? 0),
                (float) ($report['total_liabilities_equity_variance'] ?? 0),
                $comparing
            );

            $this->writeEntityBreakdownBalanceSheet($out, $report);

            $accountIds = $this->balanceSheetAccountIds($report);
            $this->writeSupportingEntries(
                $out,
                $report,
                self::SUPPORTING_ENTRIES_EPOCH,
                $asOf,
                $accountIds,
                'Supporting entries (all posted lines through as-at date)'
            );

            if ($comparing) {
                $priorAsOf = Carbon::parse(
                    $report['comparison']['prior_as_of_date']
                        ?? ComparativeFinancialReport::priorYearAsOf($asOf)
                )->toDateString();
                $this->writeSupportingEntries(
                    $out,
                    $report,
                    self::SUPPORTING_ENTRIES_EPOCH,
                    $priorAsOf,
                    $accountIds,
                    'Supporting entries (all posted lines through prior as-at date)'
                );
            }
        });
    }

    /**
     * @param  array<string, mixed>  $report
     */
    public function journalReport(array $report): StreamedResponse
    {
        $start = Carbon::parse($report['period']['start_date'])->toDateString();
        $end = Carbon::parse($report['period']['end_date'])->toDateString();
        $filename = 'journal-report-'.$start.'-to-'.$end.'.csv';
        $postedJournalReport = app(PostedJournalReport::class);
        $consolidated = (bool) ($report['is_consolidated'] ?? false);

        return $this->streamDownload($filename, function ($out) use ($report, $start, $end, $postedJournalReport, $consolidated) {
            $this->writeMeta($out, 'Journal Report', $report, [
                'Period' => $start.' to '.$end,
            ], 'Every posted, balanced journal in date order, including invoices, transactions, depreciation, and manual journals.');

            $this->writeBlank($out);
            $headers = ['Date', 'Reference', 'Description', 'Source'];
            if ($consolidated) {
                $headers[] = 'Entity';
            }
            $this->writeRow($out, array_merge($headers, [
                'Account code',
                'Account name',
                'Line description',
                'Debit',
                'Credit',
            ]));

            $entries = $report['export_entries'] ?? [];
            if ($entries === [] || (is_countable($entries) && count($entries) === 0)) {
                $this->writeRow($out, ['(No posted journals found for this period)']);

                return;
            }

            foreach ($entries as $entry) {
                $lines = $entry->journalLines;
                if ($lines->isEmpty()) {
                    $cells = [
                        $this->formatLineDate($entry->entry_date),
                        $this->blankDash($entry->reference_number ?? ''),
                        $this->blankDash($entry->description ?? ''),
                        $postedJournalReport->sourceLabel($entry),
                    ];
                    if ($consolidated) {
                        $cells[] = $this->blankDash($entry->businessEntity?->legal_name ?? '');
                    }
                    $this->writeRow($out, array_merge($cells, ['', '', '', '', '']));

                    continue;
                }

                foreach ($lines as $line) {
                    $account = $line->chartOfAccount;
                    $cells = [
                        $this->formatLineDate($entry->entry_date),
                        $this->blankDash($entry->reference_number ?? ''),
                        $this->blankDash($entry->description ?? ''),
                        $postedJournalReport->sourceLabel($entry),
                    ];
                    if ($consolidated) {
                        $cells[] = $this->blankDash($entry->businessEntity?->legal_name ?? '');
                    }
                    $debit = (float) $line->debit_amount;
                    $credit = (float) $line->credit_amount;
                    $this->writeRow($out, array_merge($cells, [
                        $this->blankDash($account?->account_code ?? ''),
                        $this->blankDash($account?->account_name ?? ''),
                        $this->blankDash($line->description ?? ''),
                        $debit > 0 ? number_format($debit, 2, '.', '') : '',
                        $credit > 0 ? number_format($credit, 2, '.', '') : '',
                    ]));
                }
            }
        });
    }

    /**
     * @param  array<string, mixed>  $report
     */
    public function gst(array $report): StreamedResponse
    {
        $fyLabel = (string) ($report['financial_year']['label'] ?? 'year');
        $layout = (string) ($report['layout'] ?? 'quarterly');
        $filename = 'gst-worksheet-'.$fyLabel.'.csv';
        $visible = array_values(array_filter(
            $report['periods'] ?? [],
            fn (array $period): bool => in_array($period['key'], $report['visible_period_keys'] ?? [], true)
        ));

        return $this->streamDownload($filename, function ($out) use ($report, $fyLabel, $layout, $visible) {
            $this->writeRow($out, ['Report', 'GST worksheet']);
            $this->writeRow($out, ['Generated', now()->toDateTimeString()]);
            $this->writeRow($out, ['Entity scope', $this->entityScopeLabel($report)]);
            $this->writeRow($out, ['Financial year', $fyLabel]);
            $this->writeRow($out, ['Layout', $layout === 'annual' ? 'Annual' : 'Quarterly']);
            $this->writeRow($out, [
                'GST registration',
                ($report['include_unregistered'] ?? false)
                    ? 'Including entities not registered for GST'
                    : 'GST-registered entities only',
            ]);
            $this->writeRow($out, [
                'Basis',
                'Cash basis. Paid transactions, dated by the payment date, or the transaction date when the payment date is empty. A positive net is payable; a negative net is a refund. Director loans, equity, loan drawdowns, loan principal, loan interest and fees, and transfers between accounts are left out. An invoice receipt uses the invoice’s GST, shared in proportion to the amount paid.',
            ]);
            $this->writeRow($out, [
                'Note',
                'G1 Total sales is GST-inclusive sales for the BAS. GST collected, GST credits, net GST, and Total BAS exclude entities that are not GST registered. GST recorded on transactions is a data warning, not a BAS figure. An em dash means the figure is not a BAS amount.',
            ]);

            $this->writeBlank($out);
            $this->writeSection($out, 'Worksheet');

            $header = ['Entity', 'Lodgement', 'GST registered', 'Row'];
            foreach ($visible as $period) {
                $header[] = $this->gstPeriodHeading($period, $layout, $fyLabel);
            }
            $this->writeRow($out, $header);

            foreach ($report['entities'] ?? [] as $entityRow) {
                $this->writeGstEntityRows($out, $entityRow, $report['rows'] ?? [], $visible);
            }

            if (is_array($report['portfolio'] ?? null)) {
                $this->writeGstFigureRows(
                    $out,
                    'Portfolio total',
                    'GST-registered entities only',
                    '',
                    $report['portfolio']['periods'] ?? [],
                    $report['rows'] ?? [],
                    $visible,
                );
            }

            $this->writeGstLodgeChecks($out, $report, $layout, $fyLabel);
            $this->writeGstSupportingTransactions($out, $report, $layout, $fyLabel);
        });
    }

    /**
     * @param  resource  $out
     * @param  array<string, mixed>  $report
     */
    private function writeGstLodgeChecks($out, array $report, string $layout, string $fyLabel): void
    {
        $lodgePeriods = $report['lodge_periods'] ?? [];
        if ($lodgePeriods === []) {
            return;
        }

        $this->writeBlank($out);
        $this->writeSection($out, 'Pre-lodge checklist');
        $this->writeRow($out, ['Note', 'Counts of unmatched statement lines, draft invoices, draft bills, and unpaid bills that can still change the BAS.']);
        $this->writeRow($out, ['Entity', 'Period', 'Unmatched statement lines', 'Draft invoices', 'Draft bills', 'Unpaid bills', 'Ready']);

        foreach ($report['entities'] ?? [] as $entityRow) {
            $name = $entityRow['entity']->trading_name ?: $entityRow['entity']->legal_name;
            foreach ($lodgePeriods as $period) {
                $checklist = $entityRow['checklist'][$period['key']] ?? null;
                if (! is_array($checklist)) {
                    continue;
                }

                $this->writeRow($out, [
                    $name,
                    $this->gstPeriodHeading($period, $layout, $fyLabel),
                    (string) ($checklist['unmatched_statement_lines']['count'] ?? 0),
                    (string) ($checklist['draft_invoices']['count'] ?? 0),
                    (string) ($checklist['draft_bills']['count'] ?? 0),
                    (string) ($checklist['unpaid_bills']['count'] ?? 0),
                    ! empty($checklist['ready']) ? 'Yes' : 'No',
                ]);
            }
        }

        $this->writeBlank($out);
        $this->writeSection($out, 'GST account check');
        $this->writeRow($out, ['Note', 'Worksheet 1A minus 1B compared with GST clearing account 2100. A leftover difference after BAS payments, invoice timing, and 1140 usually means a journal or payment hit 2100 by mistake.']);
        $this->writeRow($out, [
            'Entity',
            'Period',
            'Worksheet 1A-1B',
            'GST clearing 2100',
            'Difference',
            'Invoice GST',
            'Cash GST',
            'BAS payments',
            'Manual journals',
            'Other',
            'GST receivable 1140',
            'After timing items',
            'Agrees',
        ]);

        foreach ($report['entities'] ?? [] as $entityRow) {
            if (! ($entityRow['gst_registered'] ?? false)) {
                continue;
            }

            $name = $entityRow['entity']->trading_name ?: $entityRow['entity']->legal_name;
            foreach ($lodgePeriods as $period) {
                $check = $entityRow['clearing_check'][$period['key']] ?? null;
                if (! is_array($check)) {
                    continue;
                }

                $this->writeRow($out, [
                    $name,
                    $this->gstPeriodHeading($period, $layout, $fyLabel),
                    $this->formatMoney((float) $check['worksheet_net']),
                    $this->formatMoney((float) $check['clearing_movement']),
                    $this->formatMoney((float) $check['difference']),
                    $this->formatMoney((float) $check['invoice_gst']),
                    $this->formatMoney((float) $check['cash_gst']),
                    $this->formatMoney((float) $check['bas_payments']),
                    $this->formatMoney((float) $check['manual_journals']),
                    $this->formatMoney((float) $check['other']),
                    $this->formatMoney((float) $check['receivable_movement']),
                    $this->formatMoney((float) $check['unexplained_difference']),
                    ! empty($check['matches']) ? 'Yes' : 'No',
                ]);
            }
        }
    }

    /**
     * @param  resource  $out
     * @param  array<string, mixed>  $report
     */
    private function writeGstSupportingTransactions($out, array $report, string $layout, string $fyLabel): void
    {
        $detailPeriods = array_values(array_filter(
            $report['periods'] ?? [],
            function (array $period) use ($layout): bool {
                if ($layout === 'annual') {
                    return ($period['key'] ?? '') === 'fy';
                }

                return ($period['key'] ?? '') !== 'fy';
            }
        ));

        $entities = $report['entities'] ?? [];
        $showGstRecorded = collect($entities)->contains(
            fn (array $entityRow): bool => ! ($entityRow['gst_registered'] ?? false)
        );

        $note = 'Paid transactions behind the worksheet, dated by the payment date, or the transaction date when the payment date is empty. ';
        $note .= $layout === 'annual'
            ? 'The financial year is listed once. '
            : 'Each quarter is listed once; the FY total is the sum of those quarters. ';
        $note .= 'PAYG payments and GST remittances are left out because they are not part of these figures.';
        if ($showGstRecorded) {
            $note .= ' GST collected and GST credits are blank for entities that are not GST registered; that GST is shown as GST recorded.';
        }

        $this->writeBlank($out);
        $this->writeSection($out, 'Supporting transactions');
        $this->writeRow($out, ['Note', $note]);

        $headers = [
            'Entity',
            'Period',
            'Payment date',
            'Transaction date',
            'Reference',
            'Description',
            'Bank account',
            'Type',
            'Gross Amount',
            'Amount',
            'GST',
            'Sales',
            'Expenses',
            'GST collected',
            'GST credits',
        ];
        if ($showGstRecorded) {
            $headers[] = 'GST recorded';
        }
        $this->writeRow($out, $headers);

        if ($entities === [] || $detailPeriods === []) {
            $this->writeRow($out, ['(No paid transactions for this worksheet)']);

            return;
        }

        foreach ($entities as $entityRow) {
            $entity = $entityRow['entity'];
            $name = $this->gstExportEntityName($entityRow);
            $registered = (bool) ($entityRow['gst_registered'] ?? false);
            $wroteAny = false;

            foreach ($detailPeriods as $period) {
                $lines = $this->financialReportService->paidTransactionGstLines(
                    (int) $entity->id,
                    (string) $period['start'],
                    (string) $period['end'],
                );

                if ($lines === []) {
                    continue;
                }

                $wroteAny = true;
                $totals = [
                    'sales' => 0.0,
                    'purchases' => 0.0,
                    'gst_collected' => 0.0,
                    'gst_credits' => 0.0,
                    'gst_recorded' => 0.0,
                ];
                $periodLabel = $this->gstPeriodHeading($period, $layout, $fyLabel);

                foreach ($lines as $line) {
                    $recorded = $line['gst_collected'] + $line['gst_credits'];
                    $sales = $this->gstInclusiveAmount($line['sales_ex_gst'], $line['gst_collected'], $registered);
                    $purchases = $this->gstInclusiveAmount($line['purchases_ex_gst'], $line['purchase_gst_credits'], $registered);
                    $totals['sales'] += $sales;
                    $totals['purchases'] += $purchases;
                    $totals['gst_collected'] += $line['gst_collected'];
                    $totals['gst_credits'] += $line['gst_credits'];
                    $totals['gst_recorded'] += $recorded;

                    $cells = [
                        $name,
                        $periodLabel,
                        $line['payment_date'],
                        $line['transaction_date'],
                        $this->blankDash($line['reference']),
                        $this->blankDash($line['description']),
                        $this->blankDash($line['bank_account']),
                        $this->blankDash($line['type']),
                        $this->formatPlainMoney($line['gross']),
                        $this->formatPlainMoney($line['amount']),
                        $this->formatPlainMoney($line['gst']),
                        $this->formatContribution($sales),
                        $this->formatContribution($purchases),
                        $registered ? $this->formatContribution($line['gst_collected']) : '',
                        $registered ? $this->formatContribution($line['gst_credits']) : '',
                    ];
                    if ($showGstRecorded) {
                        $cells[] = $registered ? '' : $this->formatContribution($recorded);
                    }
                    $this->writeRow($out, $cells);
                }

                $totalCells = [
                    $name,
                    $periodLabel,
                    '',
                    '',
                    '',
                    'Total',
                    '',
                    '',
                    '',
                    '',
                    '',
                    $this->formatPlainMoney($totals['sales']),
                    $this->formatPlainMoney($totals['purchases']),
                    $registered ? $this->formatPlainMoney($totals['gst_collected']) : '',
                    $registered ? $this->formatPlainMoney($totals['gst_credits']) : '',
                ];
                if ($showGstRecorded) {
                    $recordedTotal = round($totals['gst_recorded'], 2);
                    $totalCells[] = $registered || abs($recordedTotal) < 0.00001
                        ? ''
                        : $this->formatPlainMoney($recordedTotal);
                }
                $this->writeRow($out, $totalCells);
            }

            if (! $wroteAny) {
                $this->writeRow($out, [$name, '', '', '', '', '(No paid transactions in this period)']);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $entityRow
     */
    private function gstExportEntityName(array $entityRow): string
    {
        $entity = $entityRow['entity'];
        $name = $entity->trading_name ?: $entity->legal_name;
        if (! ($entityRow['gst_registered'] ?? false)) {
            $name .= ' (Not GST registered)';
        }

        return (string) $name;
    }

    /**
     * Sales and Expenses on the CSV include GST, matching the worksheet page.
     * Expense GST is the credit on expense rows and on invoice expense lines.
     * Invoice-receipt credits stay in GST credits.
     * An entity that is not GST registered keeps the ex-GST amount, because that
     * sheet does not treat its GST as collected or credited.
     */
    private function gstInclusiveAmount(float $exGst, float $gst, bool $registered): float
    {
        if (! $registered) {
            return round($exGst, 2);
        }

        return round($exGst + $gst, 2);
    }

    private function formatContribution(float $value): string
    {
        if (abs($value) < 0.00001) {
            return '';
        }

        return $this->formatPlainMoney($value);
    }

    private function formatPlainMoney(float $value): string
    {
        return number_format(round($value, 2), 2, '.', '');
    }

    /**
     * @param  resource  $out
     * @param  array<string, mixed>  $entityRow
     * @param  list<array{key: string, label: string}>  $rows
     * @param  list<array{key: string, label: string}>  $visible
     */
    private function writeGstEntityRows($out, array $entityRow, array $rows, array $visible): void
    {
        $entity = $entityRow['entity'];
        $name = $entity->trading_name ?: $entity->legal_name;
        if (! ($entityRow['gst_registered'] ?? false)) {
            $name .= ' (Not GST registered)';
        }

        $this->writeGstFigureRows(
            $out,
            $name,
            (string) ($entityRow['lodgement_label'] ?? ''),
            ($entityRow['gst_registered'] ?? false) ? 'Yes' : 'No',
            $entityRow['periods'] ?? [],
            $rows,
            $visible,
        );
    }

    /**
     * @param  resource  $out
     * @param  array<string, array<string, float|null>>  $figuresByPeriod
     * @param  list<array{key: string, label: string}>  $rows
     * @param  list<array{key: string, label: string}>  $visible
     */
    private function writeGstFigureRows(
        $out,
        string $name,
        string $lodgement,
        string $registered,
        array $figuresByPeriod,
        array $rows,
        array $visible,
    ): void {
        foreach ($rows as $row) {
            $label = match ($row['key']) {
                'purchases_ex_gst' => 'Expenses',
                default => $row['label'],
            };
            $cells = [$name, $lodgement, $registered, $label];
            foreach ($visible as $period) {
                $periodFigures = $figuresByPeriod[$period['key']] ?? [];
                $value = $periodFigures[$row['key']] ?? null;
                if ($row['key'] === 'purchases_ex_gst' && is_numeric($value) && is_numeric($periodFigures['purchase_gst_credits'] ?? null)) {
                    $value = round((float) $value + (float) $periodFigures['purchase_gst_credits'], 2);
                }
                $cells[] = $value === null ? '—' : $this->formatMoney((float) $value);
            }
            $this->writeRow($out, $cells);
            $name = '';
            $lodgement = '';
            $registered = '';
        }
    }

    /**
     * @param  array{key: string, label: string}  $period
     */
    private function gstPeriodHeading(array $period, string $layout, string $fyLabel): string
    {
        if (($period['key'] ?? '') === 'fy' && $layout === 'annual') {
            return 'FY '.$fyLabel;
        }

        return (string) $period['label'];
    }

    /**
     * @param  callable(resource): void  $callback
     */
    private function streamDownload(string $filename, callable $callback): StreamedResponse
    {
        return response()->streamDownload(function () use ($callback) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            // UTF-8 BOM helps Excel open CSV correctly.
            fwrite($out, "\xEF\xBB\xBF");
            $callback($out);
            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @param  resource  $out
     * @param  array<string, mixed>  $report
     * @param  array<string, string>  $extra
     */
    private function writeMeta($out, string $title, array $report, array $extra = [], ?string $note = null): void
    {
        $this->writeRow($out, ['Report', $title]);
        $this->writeRow($out, ['Generated', now()->toDateTimeString()]);
        $this->writeRow($out, ['Entity scope', $this->entityScopeLabel($report)]);

        foreach ($extra as $key => $value) {
            $this->writeRow($out, [$key, $value]);
        }

        $this->writeRow($out, [
            'Note',
            $note ?? 'Amounts come from posted journal entries. Supporting entries list the journal lines behind each statement account (including bank account and type when known). Balance sheet supporting entries include all history through the as-at date. When Compare is enabled, both current and prior periods are included.',
        ]);
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function entityScopeLabel(array $report): string
    {
        $entities = collect($report['business_entities'] ?? []);
        $count = $entities->count();

        if (($report['is_consolidated'] ?? false) || $count > 1) {
            // Avoid enormous CSV cells when exporting many entities.
            if ($count > 8) {
                return 'Consolidated — '.$count.' reporting entities';
            }

            return 'Consolidated — '.$entities->pluck('legal_name')->implode(', ');
        }

        $entity = $report['business_entity'] ?? $entities->first();

        return $entity?->legal_name ?? 'Unknown';
    }

    /**
     * @param  resource  $out
     * @param  array<string, mixed>  $section
     */
    private function writeProfitLossSection(
        $out,
        string $sectionLabel,
        array $section,
        bool $isIncome,
        bool $comparing,
        bool $monthly = false,
        array $monthColumns = []
    ): void {
        foreach ($section['by_category'] ?? [] as $catGroup) {
            foreach ($catGroup['accounts'] ?? [] as $row) {
                $account = $row['account'];
                $current = ComparativeFinancialReport::profitLossDisplayAmount((float) ($row['balance'] ?? 0), $isIncome);
                $prior = ComparativeFinancialReport::profitLossDisplayAmount((float) ($row['prior_balance'] ?? 0), $isIncome);
                $variance = (float) ($row['variance'] ?? ($current - $prior));

                if ($comparing) {
                    $this->writeRow($out, [
                        $sectionLabel,
                        $catGroup['label'] ?? '',
                        $account->account_code,
                        $account->account_name,
                        number_format($current, 2, '.', ''),
                        number_format($prior, 2, '.', ''),
                        ComparativeFinancialReport::formatVariance($variance),
                    ]);
                } elseif ($monthly) {
                    $cells = [
                        $sectionLabel,
                        $catGroup['label'] ?? '',
                        $account->account_code,
                        $account->account_name,
                    ];
                    foreach ($monthColumns as $column) {
                        $monthAmount = ComparativeFinancialReport::profitLossDisplayAmount(
                            (float) ($row['month_balances'][$column['key']] ?? 0),
                            $isIncome
                        );
                        $cells[] = number_format($monthAmount, 2, '.', '');
                    }
                    $cells[] = number_format($current, 2, '.', '');
                    $this->writeRow($out, $cells);
                } else {
                    $this->writeRow($out, [
                        $sectionLabel,
                        $catGroup['label'] ?? '',
                        $account->account_code,
                        $account->account_name,
                        number_format($current, 2, '.', ''),
                    ]);
                }
            }

            $subCurrent = ComparativeFinancialReport::profitLossDisplayAmount((float) ($catGroup['subtotal'] ?? 0), $isIncome);
            $subPrior = ComparativeFinancialReport::profitLossDisplayAmount((float) ($catGroup['prior_subtotal'] ?? 0), $isIncome);
            $subVariance = (float) ($catGroup['subtotal_variance'] ?? ($subCurrent - $subPrior));

            if ($comparing) {
                $this->writeRow($out, [
                    $sectionLabel,
                    'Total '.($catGroup['label'] ?? ''),
                    '',
                    '',
                    number_format($subCurrent, 2, '.', ''),
                    number_format($subPrior, 2, '.', ''),
                    ComparativeFinancialReport::formatVariance($subVariance),
                ]);
            } elseif ($monthly) {
                $cells = [
                    $sectionLabel,
                    'Total '.($catGroup['label'] ?? ''),
                    '',
                    '',
                ];
                foreach ($monthColumns as $column) {
                    $monthAmount = ComparativeFinancialReport::profitLossDisplayAmount(
                        (float) ($catGroup['month_subtotals'][$column['key']] ?? 0),
                        $isIncome
                    );
                    $cells[] = number_format($monthAmount, 2, '.', '');
                }
                $cells[] = number_format($subCurrent, 2, '.', '');
                $this->writeRow($out, $cells);
            } else {
                $this->writeRow($out, [
                    $sectionLabel,
                    'Total '.($catGroup['label'] ?? ''),
                    '',
                    '',
                    number_format($subCurrent, 2, '.', ''),
                ]);
            }
        }
    }

    /**
     * @param  resource  $out
     * @param  array<string, mixed>  $section
     */
    private function writeProfitLossTotals(
        $out,
        string $label,
        array $section,
        bool $isIncome,
        bool $comparing,
        bool $monthly = false,
        array $monthColumns = []
    ): void {
        $current = ComparativeFinancialReport::profitLossDisplayAmount((float) ($section['total'] ?? 0), $isIncome);
        $prior = ComparativeFinancialReport::profitLossDisplayAmount((float) ($section['prior_total'] ?? 0), $isIncome);
        $variance = (float) ($section['total_variance'] ?? ($current - $prior));

        if ($comparing) {
            $this->writeRow($out, [
                $label,
                '',
                '',
                '',
                number_format($current, 2, '.', ''),
                number_format($prior, 2, '.', ''),
                ComparativeFinancialReport::formatVariance($variance),
            ]);
        } elseif ($monthly) {
            $cells = [$label, '', '', ''];
            foreach ($monthColumns as $column) {
                $monthAmount = ComparativeFinancialReport::profitLossDisplayAmount(
                    (float) ($section['month_totals'][$column['key']] ?? 0),
                    $isIncome
                );
                $cells[] = number_format($monthAmount, 2, '.', '');
            }
            $cells[] = number_format($current, 2, '.', '');
            $this->writeRow($out, $cells);
        } else {
            $this->writeRow($out, [$label, '', '', '', number_format($current, 2, '.', '')]);
        }
    }

    /**
     * @param  resource  $out
     * @param  array<string, mixed>  $section
     */
    private function writeBalanceSheetSection($out, string $sectionLabel, array $section, bool $comparing): void
    {
        foreach ($section['by_category'] ?? [] as $catGroup) {
            foreach ($catGroup['accounts'] ?? [] as $row) {
                $isComputed = (bool) ($row['is_computed'] ?? false);
                $code = $isComputed ? '' : (string) ($row['account']->account_code ?? '');
                $name = $isComputed
                    ? (string) ($row['label'] ?? 'Computed')
                    : (string) ($row['account']->account_name ?? '');
                $current = (float) ($row['balance'] ?? 0);
                $prior = (float) ($row['prior_balance'] ?? 0);
                $variance = (float) ($row['variance'] ?? ($current - $prior));

                if ($comparing) {
                    $this->writeRow($out, [
                        $sectionLabel,
                        $catGroup['label'] ?? '',
                        $code,
                        $name,
                        $this->formatSigned($current),
                        $this->formatSigned($prior),
                        ComparativeFinancialReport::formatVariance($variance),
                    ]);
                } else {
                    $this->writeRow($out, [
                        $sectionLabel,
                        $catGroup['label'] ?? '',
                        $code,
                        $name,
                        $this->formatSigned($current),
                    ]);
                }

                foreach ($row['bank_breakdown']['accounts'] ?? [] as $bankRow) {
                    $bankName = trim(
                        (string) ($bankRow['label'] ?? '')
                        .' · '
                        .(string) ($bankRow['purpose'] ?? '')
                    );
                    $bankCurrent = (float) ($bankRow['balance'] ?? 0);
                    $bankPrior = (float) ($bankRow['prior_balance'] ?? 0);

                    $cells = [
                        $sectionLabel,
                        $catGroup['label'] ?? '',
                        '',
                        $bankName,
                        $this->formatSigned($bankCurrent),
                    ];
                    if ($comparing) {
                        $cells[] = $this->formatSigned($bankPrior);
                        $cells[] = ComparativeFinancialReport::formatVariance($bankCurrent - $bankPrior);
                    }
                    $this->writeRow($out, $cells);
                }

                if (isset($row['bank_breakdown'])) {
                    $unattributed = (float) ($row['bank_breakdown']['unattributed'] ?? 0);
                    $priorUnattributed = (float) ($row['bank_breakdown']['prior_unattributed'] ?? 0);
                    if (abs($unattributed) >= 0.005 || ($comparing && abs($priorUnattributed) >= 0.005)) {
                        $cells = [
                            $sectionLabel,
                            $catGroup['label'] ?? '',
                            '',
                            'Unallocated / reconciliation difference',
                            $this->formatSigned($unattributed),
                        ];
                        if ($comparing) {
                            $cells[] = $this->formatSigned($priorUnattributed);
                            $cells[] = ComparativeFinancialReport::formatVariance(
                                $unattributed - $priorUnattributed
                            );
                        }
                        $this->writeRow($out, $cells);
                    }
                }
            }

            $subCurrent = (float) ($catGroup['subtotal'] ?? 0);
            $subPrior = (float) ($catGroup['prior_subtotal'] ?? 0);
            $subVariance = (float) ($catGroup['subtotal_variance'] ?? ($subCurrent - $subPrior));

            if ($comparing) {
                $this->writeRow($out, [
                    $sectionLabel,
                    'Total '.($catGroup['label'] ?? ''),
                    '',
                    '',
                    $this->formatSigned($subCurrent),
                    $this->formatSigned($subPrior),
                    ComparativeFinancialReport::formatVariance($subVariance),
                ]);
            } else {
                $this->writeRow($out, [
                    $sectionLabel,
                    'Total '.($catGroup['label'] ?? ''),
                    '',
                    '',
                    $this->formatSigned($subCurrent),
                ]);
            }
        }
    }

    /**
     * @param  resource  $out
     */
    private function writeBalanceSheetTotalRow(
        $out,
        string $label,
        float $current,
        float $prior,
        float $variance,
        bool $comparing
    ): void {
        if ($comparing) {
            $this->writeRow($out, [
                $label,
                '',
                '',
                '',
                $this->formatSigned($current),
                $this->formatSigned($prior),
                ComparativeFinancialReport::formatVariance($variance),
            ]);
        } else {
            $this->writeRow($out, [$label, '', '', '', $this->formatSigned($current)]);
        }
    }

    /**
     * @param  resource  $out
     * @param  array<string, mixed>  $report
     */
    private function writeEntityBreakdownProfitLoss($out, array $report): void
    {
        $breakdown = $report['entity_breakdown'] ?? null;
        $entities = $breakdown['entities'] ?? collect();
        if (! ($report['is_consolidated'] ?? false) || $entities->isEmpty()) {
            return;
        }

        $this->writeBlank($out);
        $this->writeSection($out, 'By entity');
        $this->writeRow($out, ['Entity', 'Income', 'Expenses', 'Net profit / loss']);

        foreach ($entities as $entity) {
            $col = $breakdown['columns'][$entity->id] ?? [];
            $this->writeRow($out, [
                $entity->legal_name,
                number_format((float) ($col['income'] ?? 0), 2, '.', ''),
                number_format((float) ($col['expenses'] ?? 0), 2, '.', ''),
                $this->formatMoney((float) ($col['net_profit'] ?? 0), parenthesesForNegative: true),
            ]);
        }
    }

    /**
     * @param  resource  $out
     * @param  array<string, mixed>  $report
     */
    private function writeEntityBreakdownBalanceSheet($out, array $report): void
    {
        $breakdown = $report['entity_breakdown'] ?? null;
        $entities = $breakdown['entities'] ?? collect();
        if (! ($report['is_consolidated'] ?? false) || $entities->isEmpty()) {
            return;
        }

        $this->writeBlank($out);
        $this->writeSection($out, 'By entity');
        $this->writeRow($out, ['Entity', 'Bank / cash', 'Total assets', 'Total liabilities & equity']);

        foreach ($entities as $entity) {
            $col = $breakdown['columns'][$entity->id] ?? [];
            $bank = $col['bank_cash'] ?? null;
            $this->writeRow($out, [
                $entity->legal_name,
                $bank === null ? '' : $this->formatSigned((float) $bank),
                $this->formatSigned((float) ($col['total_assets'] ?? 0)),
                $this->formatSigned((float) ($col['total_liabilities_equity'] ?? 0)),
            ]);
        }
    }

    /**
     * @param  resource  $out
     * @param  array<string, mixed>  $report
     * @param  list<int>  $accountIds
     */
    private function writeSupportingEntries(
        $out,
        array $report,
        string $startDate,
        string $endDate,
        array $accountIds,
        string $sectionTitle = 'Supporting entries'
    ): void {
        $this->writeBlank($out);
        $this->writeSection($out, $sectionTitle);
        $this->writeRow($out, [
            'Account code',
            'Account name',
            'Date',
            'Reference',
            'Description',
            'Entity',
            'Bank account',
            'Type',
            'Debit',
            'Credit',
            'Running balance',
        ]);

        if ($accountIds === []) {
            $this->writeRow($out, ['(No supporting account lines for this report)']);

            return;
        }

        $entityIds = collect($report['business_entities'] ?? [])
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->filter(fn (int $id) => $id > 0)
            ->values()
            ->all();

        if ($entityIds === []) {
            $this->writeRow($out, ['(No entities in scope for supporting entries)']);

            return;
        }

        $txReport = $this->financialReportService->generateAccountTransactions(
            $entityIds,
            $startDate,
            $endDate,
            $accountIds
        );

        $wroteAny = false;

        foreach ($txReport['accounts'] ?? [] as $block) {
            $account = $block['account'] ?? null;
            if ($account === null) {
                continue;
            }

            $wroteAny = true;
            $opening = (float) ($block['opening_balance'] ?? 0);

            $this->writeRow($out, [
                $account->account_code,
                $account->account_name,
                $startDate,
                '',
                'Opening balance',
                '',
                '',
                '',
                '',
                '',
                number_format($opening, 2, '.', ''),
            ]);

            foreach ($block['lines'] ?? [] as $line) {
                $debit = $line['debit'] ?? null;
                $credit = $line['credit'] ?? null;

                $this->writeRow($out, [
                    $account->account_code,
                    $account->account_name,
                    $this->formatLineDate($line['date'] ?? null),
                    (string) ($line['reference'] ?? ''),
                    (string) ($line['description'] ?? ''),
                    (string) ($line['entity_name'] ?? $line['booking_entity_name'] ?? ''),
                    (string) ($line['bank_account'] ?? ''),
                    (string) ($line['transaction_type'] ?? ''),
                    $debit !== null ? number_format((float) $debit, 2, '.', '') : '',
                    $credit !== null ? number_format((float) $credit, 2, '.', '') : '',
                    number_format((float) ($line['running_balance'] ?? 0), 2, '.', ''),
                ]);
            }
        }

        if (! $wroteAny) {
            $this->writeRow($out, ['(No posted journal activity for these accounts in this period)']);
        }
    }

    private function formatLineDate(mixed $date): string
    {
        if ($date instanceof \DateTimeInterface) {
            return $date->format('Y-m-d');
        }

        $raw = trim((string) $date);
        if ($raw === '') {
            return '';
        }

        try {
            return Carbon::parse($raw)->toDateString();
        } catch (\Throwable) {
            return $raw;
        }
    }

    /**
     * @param  array<string, mixed>  $report
     * @return list<int>
     */
    private function profitLossAccountIds(array $report): array
    {
        $ids = [];
        foreach (['income', 'expenses'] as $sectionKey) {
            foreach ($report[$sectionKey]['by_category'] ?? [] as $catGroup) {
                foreach ($catGroup['accounts'] ?? [] as $row) {
                    if (isset($row['account']->id)) {
                        $ids[] = (int) $row['account']->id;
                    }
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  array<string, mixed>  $report
     * @return list<int>
     */
    private function balanceSheetAccountIds(array $report): array
    {
        $ids = [];
        foreach (['assets', 'liabilities', 'equity'] as $sectionKey) {
            foreach ($report[$sectionKey]['by_category'] ?? [] as $catGroup) {
                foreach ($catGroup['accounts'] ?? [] as $row) {
                    if (($row['is_computed'] ?? false) || ! isset($row['account']->id)) {
                        continue;
                    }
                    $ids[] = (int) $row['account']->id;
                }
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  resource  $out
     * @param  list<string|int|float|null>  $cells
     */
    private function writeRow($out, array $cells): void
    {
        fputcsv($out, array_map(fn ($v) => $v === null ? '' : (string) $v, $cells), escape: '');
    }

    /**
     * @param  resource  $out
     */
    private function writeBlank($out): void
    {
        fputcsv($out, [], escape: '');
    }

    /**
     * @param  resource  $out
     */
    private function writeSection($out, string $title): void
    {
        $this->writeRow($out, ['SECTION', $title]);
    }

    private function formatSigned(float $value): string
    {
        if (abs($value) < 0.00001) {
            return '0.00';
        }

        $formatted = number_format(abs($value), 2, '.', '');

        return $value > 0 ? '+'.$formatted : '-'.$formatted;
    }

    private function formatMoney(float $value, bool $parenthesesForNegative = false): string
    {
        if (abs($value) < 0.00001) {
            return '0.00';
        }

        $formatted = number_format(abs($value), 2, '.', '');
        if ($value < 0 && $parenthesesForNegative) {
            return '('.$formatted.')';
        }

        return $value < 0 ? '-'.$formatted : $formatted;
    }
}
