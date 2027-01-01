<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesReportEntityScope;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Services\ComplianceYearService;
use App\Services\FinancialReportService;
use App\Services\GstClearingCheckService;
use App\Services\GstPrelodgeChecklistService;
use App\Services\GstWorksheetService;
use App\Support\ComparativeFinancialReport;
use App\Support\FinancialReportCsvExporter;
use App\Support\FinancialYear;
use App\Support\PostedJournalReport;
use App\Support\ProfitLossMonthColumns;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class FinancialReportController extends Controller
{
    use ResolvesReportEntityScope;

    protected FinancialReportService $financialReportService;

    public function __construct(
        FinancialReportService $financialReportService,
        protected FinancialReportCsvExporter $csvExporter,
        protected PostedJournalReport $postedJournalReport
    ) {
        $this->financialReportService = $financialReportService;
    }

    /**
     * @return RedirectResponse|null
     */
    protected function redirectIfExcludedFromFinancialReports(BusinessEntity $businessEntity)
    {
        if ($businessEntity->isTenancyContactOnly()) {
            return redirect()->route('financial-reports.index')
                ->with('error', 'Financial reports are not available for this company because it is excluded from reporting (for example, a property manager kept for contact purposes only).');
        }

        return null;
    }

    protected function redirectInvalidReportScope(): RedirectResponse
    {
        return redirect()->route('financial-reports.index')
            ->with('error', 'Choose at least one entity, or select “All reporting entities”.');
    }

    protected function resolveReportCompareMode(Request $request, bool $allowPriorMonth = false): string
    {
        $compare = (string) $request->input('compare', ComparativeFinancialReport::COMPARE_NONE);

        if ($compare === ComparativeFinancialReport::COMPARE_PRIOR_YEAR) {
            return ComparativeFinancialReport::COMPARE_PRIOR_YEAR;
        }

        if ($allowPriorMonth && $compare === ComparativeFinancialReport::COMPARE_PRIOR_MONTH) {
            return ComparativeFinancialReport::COMPARE_PRIOR_MONTH;
        }

        return ComparativeFinancialReport::COMPARE_NONE;
    }

    public function index(Request $request)
    {
        $this->authorize('viewAny', BusinessEntity::class);

        $businessEntities = BusinessEntity::forFinancialReports()->orderBy('legal_name')->get();
        $allowedIds = $businessEntities->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        $formState = $this->restoredReportEntityScope($request, $allowedIds);

        return view('financial-reports.index', [
            'businessEntities' => $businessEntities,
            'formsScope' => $formState['forms_scope'],
            'formsEntityIds' => $formState['forms_entity_ids'],
        ]);
    }

    public function profitLossHub(Request $request): View|RedirectResponse|StreamedResponse
    {
        $this->authorize('viewAny', BusinessEntity::class);
        $ids = $this->resolveReportEntityIds($request);
        if ($ids === null) {
            return $this->redirectInvalidReportScope();
        }
        if ($ids === []) {
            return redirect()->route('financial-reports.index')->with('error', 'No reporting entities are available.');
        }

        $startDate = Carbon::parse($request->get('start_date', FinancialYear::currentStart()->toDateString()))->toDateString();
        $endDate = Carbon::parse($request->get('end_date', FinancialYear::currentEnd()->toDateString()))->toDateString();
        $hideZeroBalances = ! $request->boolean('show_zeros');
        $columns = ProfitLossMonthColumns::resolve($request->get('columns'));
        $monthColumns = ProfitLossMonthColumns::forPeriod($startDate, $endDate);
        $monthColumnsCapped = false;
        if ($columns === ProfitLossMonthColumns::COLUMNS_MONTH && ProfitLossMonthColumns::exceedsLimit($monthColumns)) {
            $columns = ProfitLossMonthColumns::COLUMNS_TOTAL;
            $monthColumnsCapped = true;
        }
        $compare = $columns === ProfitLossMonthColumns::COLUMNS_MONTH
            ? ComparativeFinancialReport::COMPARE_NONE
            : $this->resolveReportCompareMode($request);
        $comparing = ComparativeFinancialReport::isEnabled($compare);
        // When comparing, load all accounts from both periods and filter during merge.
        $loadZeros = $comparing ? false : $hideZeroBalances;
        $report = $columns === ProfitLossMonthColumns::COLUMNS_MONTH
            ? $this->financialReportService->generateProfitLossByMonth($ids, $startDate, $endDate, $monthColumns, $hideZeroBalances)
            : $this->financialReportService->generateProfitLoss($ids, $startDate, $endDate, $loadZeros);
        $report = $this->mergeReportFormScope($report, $request, $ids);
        $report['compare'] = ComparativeFinancialReport::COMPARE_NONE;
        $report['columns'] = $columns;
        $report['month_columns_capped'] = $monthColumnsCapped;

        if ($comparing) {
            [$priorStart, $priorEnd] = ComparativeFinancialReport::priorYearPeriod($startDate, $endDate);
            $priorReport = $this->financialReportService->generateProfitLoss(
                $ids,
                $priorStart,
                $priorEnd,
                false
            );
            $report = ComparativeFinancialReport::attachProfitLossComparison($report, $priorReport, $hideZeroBalances);
        }
        if (count($ids) > 1) {
            $report['entity_breakdown'] = $this->financialReportService->generateProfitLossEntityBreakdown(
                $ids,
                $startDate,
                $endDate
            );
        }

        if ($request->query('format') === 'csv') {
            return $this->csvExporter->profitLoss($report);
        }

        return view('financial-reports.profit-loss', compact('report'));
    }

    public function profitLoss(BusinessEntity $businessEntity, Request $request)
    {
        $this->authorize('view', $businessEntity);

        if ($r = $this->redirectIfExcludedFromFinancialReports($businessEntity)) {
            return $r;
        }

        $request->merge([
            'scope' => 'selected',
            'entity_ids' => [(int) $businessEntity->id],
        ]);

        return $this->profitLossHub($request);
    }

    public function balanceSheetHub(Request $request): View|RedirectResponse|StreamedResponse
    {
        $this->authorize('viewAny', BusinessEntity::class);
        $ids = $this->resolveReportEntityIds($request);
        if ($ids === null) {
            return $this->redirectInvalidReportScope();
        }
        if ($ids === []) {
            return redirect()->route('financial-reports.index')->with('error', 'No reporting entities are available.');
        }

        $asOfDate = Carbon::parse($request->get('as_of_date', now()))->toDateString();
        $compare = $this->resolveReportCompareMode($request, true);
        $report = $this->financialReportService->generateBalanceSheet($ids, $asOfDate);
        $report = $this->mergeReportFormScope($report, $request, $ids);
        $report['compare'] = ComparativeFinancialReport::COMPARE_NONE;

        if (ComparativeFinancialReport::isEnabled($compare)) {
            $priorAsOf = ComparativeFinancialReport::priorAsOf($asOfDate, $compare);
            $priorReport = $this->financialReportService->generateBalanceSheet($ids, $priorAsOf);
            $report['compare'] = $compare;
            $report = ComparativeFinancialReport::attachBalanceSheetComparison($report, $priorReport);
        }
        if (count($ids) > 1) {
            $report['entity_breakdown'] = $this->financialReportService->generateBalanceSheetEntityBreakdown(
                $ids,
                $asOfDate
            );
        }

        if ($request->query('format') === 'csv') {
            return $this->csvExporter->balanceSheet($report);
        }

        return view('financial-reports.balance-sheet', compact('report'));
    }

    public function balanceSheet(BusinessEntity $businessEntity, Request $request)
    {
        $this->authorize('view', $businessEntity);

        if ($r = $this->redirectIfExcludedFromFinancialReports($businessEntity)) {
            return $r;
        }

        $request->merge([
            'scope' => 'selected',
            'entity_ids' => [(int) $businessEntity->id],
        ]);

        return $this->balanceSheetHub($request);
    }

    public function trialBalanceHub(Request $request): View|RedirectResponse|StreamedResponse
    {
        $this->authorize('viewAny', BusinessEntity::class);
        $ids = $this->resolveReportEntityIds($request);
        if ($ids === null) {
            return $this->redirectInvalidReportScope();
        }
        if ($ids === []) {
            return redirect()->route('financial-reports.index')->with('error', 'No reporting entities are available.');
        }

        $asOfDate = Carbon::parse($request->get('as_of_date', now()))->toDateString();
        $hideZeroBalances = ! $request->boolean('show_zeros');
        $report = $this->financialReportService->generateTrialBalance($ids, $asOfDate, $hideZeroBalances);
        $report = $this->mergeReportFormScope($report, $request, $ids);

        if ($request->query('format') === 'csv') {
            return $this->csvExporter->trialBalance($report);
        }

        return view('financial-reports.trial-balance', compact('report'));
    }

    public function trialBalance(BusinessEntity $businessEntity, Request $request)
    {
        $this->authorize('view', $businessEntity);

        if ($r = $this->redirectIfExcludedFromFinancialReports($businessEntity)) {
            return $r;
        }

        $request->merge([
            'scope' => 'selected',
            'entity_ids' => [(int) $businessEntity->id],
        ]);

        return $this->trialBalanceHub($request);
    }

    public function cashFlowHub(Request $request)
    {
        $this->authorize('viewAny', BusinessEntity::class);
        $ids = $this->resolveReportEntityIds($request);
        if ($ids === null) {
            return $this->redirectInvalidReportScope();
        }
        if ($ids === []) {
            return redirect()->route('financial-reports.index')->with('error', 'No reporting entities are available.');
        }

        $startDate = Carbon::parse($request->get('start_date', FinancialYear::currentStart()->toDateString()))->toDateString();
        $endDate = Carbon::parse($request->get('end_date', FinancialYear::currentEnd()->toDateString()))->toDateString();
        $report = $this->financialReportService->generateCashFlow($ids, $startDate, $endDate);
        $report = $this->mergeReportFormScope($report, $request, $ids);

        return view('financial-reports.cash-flow', compact('report'));
    }

    public function cashFlow(BusinessEntity $businessEntity, Request $request)
    {
        $this->authorize('view', $businessEntity);

        if ($r = $this->redirectIfExcludedFromFinancialReports($businessEntity)) {
            return $r;
        }

        $request->merge([
            'scope' => 'selected',
            'entity_ids' => [(int) $businessEntity->id],
        ]);

        return $this->cashFlowHub($request);
    }

    public function accountTransactionsHub(Request $request): View|RedirectResponse|StreamedResponse
    {
        $this->authorize('viewAny', BusinessEntity::class);
        $ids = $this->resolveReportEntityIds($request);
        if ($ids === null) {
            return $this->redirectInvalidReportScope();
        }
        if ($ids === []) {
            return redirect()->route('financial-reports.index')->with('error', 'No reporting entities are available.');
        }

        $startDate = Carbon::parse($request->get('start_date', now()->copy()->startOfMonth()))->toDateString();
        $endDate = Carbon::parse($request->get('end_date', now()->copy()->endOfMonth()))->toDateString();
        $accountIds = array_values(array_filter(array_map('intval', (array) $request->get('account_ids', [])), fn ($id) => $id > 0));

        $report = $this->financialReportService->generateAccountTransactions(
            $ids,
            $startDate,
            $endDate,
            $accountIds
        );
        $report = $this->mergeReportFormScope($report, $request, $ids);

        if ($request->query('format') === 'csv') {
            return $this->csvExporter->accountTransactions($report);
        }

        $allAccounts = $this->financialReportService->getActiveChartOfAccounts($ids);

        return view('financial-reports.account-transactions', compact('report', 'allAccounts'));
    }

    public function accountTransactions(BusinessEntity $businessEntity, Request $request)
    {
        $this->authorize('view', $businessEntity);

        if ($r = $this->redirectIfExcludedFromFinancialReports($businessEntity)) {
            return $r;
        }

        $request->merge([
            'scope' => 'selected',
            'entity_ids' => [(int) $businessEntity->id],
        ]);

        return $this->accountTransactionsHub($request);
    }

    public function journalReportHub(Request $request): View|RedirectResponse|StreamedResponse
    {
        $this->authorize('viewAny', BusinessEntity::class);
        $ids = $this->resolveReportEntityIds($request);
        if ($ids === null) {
            return $this->redirectInvalidReportScope();
        }
        if ($ids === []) {
            return redirect()->route('financial-reports.index')->with('error', 'No reporting entities are available.');
        }

        $startDate = Carbon::parse($request->get('start_date', FinancialYear::currentStart()->toDateString()))->toDateString();
        $endDate = Carbon::parse($request->get('end_date', FinancialYear::currentEnd()->toDateString()))->toDateString();
        $sourceFilter = (string) $request->get('source', PostedJournalReport::SOURCE_ALL);
        $formsScope = $request->input('scope') === 'selected' ? 'selected' : 'all';

        if ($request->query('format') === 'csv') {
            $report = $this->postedJournalReport->buildReport($ids, $startDate, $endDate, $sourceFilter, $formsScope);
            $report = $this->mergeReportFormScope($report, $request, $ids);
            $report['export_entries'] = $this->postedJournalReport->entriesForExport(
                $ids,
                $startDate,
                $endDate,
                $sourceFilter
            );

            return $this->csvExporter->journalReport($report);
        }

        $report = $this->postedJournalReport->buildReport($ids, $startDate, $endDate, $sourceFilter, $formsScope);
        $report = $this->mergeReportFormScope($report, $request, $ids);

        return view('financial-reports.journal-report', compact('report'));
    }

    public function journalReport(BusinessEntity $businessEntity, Request $request)
    {
        $this->authorize('view', $businessEntity);

        if ($r = $this->redirectIfExcludedFromFinancialReports($businessEntity)) {
            return $r;
        }

        $request->merge([
            'scope' => 'selected',
            'entity_ids' => [(int) $businessEntity->id],
        ]);

        return $this->journalReportHub($request);
    }

    public function trackingCategoriesHub(Request $request)
    {
        $this->authorize('viewAny', BusinessEntity::class);
        $ids = $this->resolveReportEntityIds($request);
        if ($ids === null) {
            return $this->redirectInvalidReportScope();
        }
        if ($ids === []) {
            return redirect()->route('financial-reports.index')->with('error', 'No reporting entities are available.');
        }

        $startDate = Carbon::parse($request->get('start_date', FinancialYear::currentStart()->toDateString()))->toDateString();
        $endDate = Carbon::parse($request->get('end_date', FinancialYear::currentEnd()->toDateString()))->toDateString();
        $trackingCategoryId = $request->filled('tracking_category_id')
            ? max(0, (int) $request->get('tracking_category_id')) ?: null
            : null;
        $trackingSubCategoryId = $request->filled('tracking_sub_category_id')
            ? max(0, (int) $request->get('tracking_sub_category_id')) ?: null
            : null;

        $report = $this->financialReportService->generateTrackingCategoryReport(
            $ids,
            $startDate,
            $endDate,
            $trackingCategoryId,
            $trackingSubCategoryId
        );
        $report = $this->mergeReportFormScope($report, $request, $ids);

        $trackingCategories = $this->financialReportService->getTrackingCategories($ids);

        return view('financial-reports.tracking-categories', compact('report', 'trackingCategories'));
    }

    public function trackingCategories(BusinessEntity $businessEntity, Request $request)
    {
        $this->authorize('view', $businessEntity);

        if ($r = $this->redirectIfExcludedFromFinancialReports($businessEntity)) {
            return $r;
        }

        $request->merge([
            'scope' => 'selected',
            'entity_ids' => [(int) $businessEntity->id],
        ]);

        return $this->trackingCategoriesHub($request);
    }

    /**
     * Entity CoA SPA: entity-owned accounts plus firm/shared accounts used by this entity.
     * Add from this page creates entity-owned rows (hidden from firm /chart-of-accounts).
     */
    public function chartOfAccounts(BusinessEntity $businessEntity, Request $request): View|RedirectResponse
    {
        $this->authorize('view', $businessEntity);

        if ($r = $this->redirectIfExcludedFromFinancialReports($businessEntity)) {
            return $r;
        }

        $entityId = (int) $businessEntity->id;

        $accounts = ChartOfAccount::query()
            ->where(function ($query) use ($entityId): void {
                $query->where('business_entity_id', $entityId)
                    ->orWhere(function ($shared) use ($entityId): void {
                        $shared->whereNull('business_entity_id')
                            ->whereHas(
                                'journalLines.journalEntry',
                                fn ($journalEntry) => $journalEntry->where('business_entity_id', $entityId)
                            );
                    });
            })
            ->withCount([
                'journalLines as journal_lines_count' => function ($query) use ($entityId): void {
                    $query->whereHas(
                        'journalEntry',
                        fn ($journalEntry) => $journalEntry->where('business_entity_id', $entityId)
                    );
                },
                'journalLines as firm_journal_lines_count',
                'childAccounts',
                'assetsAsDepreciationAccount',
            ])
            ->with(['parentAccount:id,account_code,account_name'])
            ->orderBy('account_code')
            ->get()
            ->map(fn (ChartOfAccount $account) => $account->toSpaPayload(
                (int) $account->journal_lines_count,
                (int) $account->firm_journal_lines_count,
            ))
            ->values();

        $ledgerRange = ChartOfAccount::ledgerDateRange($entityId);

        return view('chart-of-accounts.index', [
            'accountsPayload' => $accounts,
            'parentAccountsPayload' => ChartOfAccount::parentOptionsForEntity($entityId),
            'accountTypes' => ChartOfAccount::$accountTypes,
            'accountCategories' => ChartOfAccount::$accountCategories,
            'categoryKeysByType' => ChartOfAccount::categoryKeysByType(),
            'reportPlacementHints' => ChartOfAccount::reportPlacementHints(),
            'storeUrl' => route('chart-of-accounts.store'),
            'indexUrl' => route('business-entities.financial-reports.chart-of-accounts', $businessEntity),
            'openPanel' => $request->query('panel'),
            'openAccountId' => $request->query('account'),
            'businessEntity' => $businessEntity,
            'pageEyebrow' => 'Financial Reports',
            'pageSubtitle' => 'Entity-owned accounts for this company, plus firm accounts this entity has used. Add account here is entity-only (not shown on the firm Chart of Accounts).',
            'ledgerBaseUrl' => route('business-entities.financial-reports.account-transactions', $businessEntity),
            'ledgerStartDate' => $ledgerRange['start'],
            'ledgerEndDate' => $ledgerRange['end'],
            'ledgerScopeAll' => false,
            'entityChartLinks' => [],
        ]);
    }

    public function entitySummaryHub(Request $request, ComplianceYearService $yearService)
    {
        $this->authorize('viewAny', BusinessEntity::class);

        $entityIds = $this->resolveReportEntityIds($request);
        if ($entityIds === null) {
            return redirect()
                ->route('financial-reports.entity-summary', $request->except('entity_ids'))
                ->with('error', 'Choose at least one entity, or select “All reporting entities”.');
        }
        if ($entityIds === []) {
            return redirect()->route('financial-reports.index')->with('error', 'No reporting entities are available.');
        }

        $availableYears = $yearService->listAvailableYears();
        $defaultFyStart = FinancialYear::currentStart();

        try {
            $fyToCarbon = $request->filled('fy_to')
                ? $yearService->normalizeFyStart(Carbon::parse($request->get('fy_to')))
                : $defaultFyStart;
        } catch (\Throwable) {
            $fyToCarbon = $defaultFyStart;
        }

        try {
            $fyFromCarbon = $request->filled('fy_from')
                ? $yearService->normalizeFyStart(Carbon::parse($request->get('fy_from')))
                : $fyToCarbon->copy();
        } catch (\Throwable) {
            $fyFromCarbon = $fyToCarbon->copy();
        }

        if ($fyFromCarbon->gt($fyToCarbon)) {
            [$fyFromCarbon, $fyToCarbon] = [$fyToCarbon, $fyFromCarbon];
        }

        $fyPeriod = FinancialYear::forDate($fyToCarbon);
        $fyStart = $fyPeriod['start']->toDateString();
        $fyEnd = $fyPeriod['end']->toDateString();
        $periodStart = $fyFromCarbon->toDateString();

        try {
            $periodEnd = Carbon::parse($request->get('period_end_date', now()))->startOfDay();
        } catch (\Throwable) {
            $periodEnd = now()->startOfDay();
        }

        if (Carbon::parse($periodStart)->gt($periodEnd)) {
            $periodStart = $fyStart;
        }

        $report = $this->financialReportService->generateEntitySummary(
            $entityIds,
            $periodStart,
            $periodEnd->toDateString(),
            $fyStart,
            $fyEnd
        );

        $businessEntities = BusinessEntity::forFinancialReports()->orderBy('legal_name')->get();
        $formsScope = $request->input('scope') === 'selected' ? 'selected' : 'all';
        $formsEntityIds = $formsScope === 'selected' ? $entityIds : [];

        return view('financial-reports.entity-summary', compact(
            'report',
            'businessEntities',
            'formsScope',
            'formsEntityIds',
            'availableYears',
            'periodEnd',
            'periodStart',
            'fyFromCarbon',
            'fyToCarbon',
        ));
    }

    public function gstHub(
        Request $request,
        GstWorksheetService $gstWorksheet,
        GstPrelodgeChecklistService $gstChecklist,
        GstClearingCheckService $gstClearingCheck,
        ComplianceYearService $yearService,
    ): View|RedirectResponse|StreamedResponse
    {
        $this->authorize('viewAny', BusinessEntity::class);
        $ids = $this->resolveReportEntityIds($request);
        if ($ids === null) {
            return $this->redirectInvalidReportScope();
        }
        if ($ids === []) {
            return redirect()->route('financial-reports.index')->with('error', 'No reporting entities are available.');
        }

        try {
            $fyStart = $request->filled('fy')
                ? $yearService->normalizeFyStart(Carbon::parse($request->get('fy')))
                : FinancialYear::currentStart();
        } catch (\Throwable) {
            $fyStart = FinancialYear::currentStart();
        }

        $requestedLayout = $request->query('layout');
        $requestedLayout = is_string($requestedLayout) ? $requestedLayout : null;

        $report = $gstWorksheet->generate(
            $ids,
            $fyStart,
            $request->boolean('include_unregistered'),
            $requestedLayout,
        );
        $report = $this->mergeReportFormScope($report, $request, $ids);
        $report['available_years'] = $yearService->listAvailableYears();
        $report = $this->attachGstLodgeChecks($report, $gstChecklist, $gstClearingCheck);

        if ($request->query('format') === 'csv') {
            return $this->csvExporter->gst($report);
        }

        return view('financial-reports.gst', compact('report'));
    }

    /**
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    private function attachGstLodgeChecks(
        array $report,
        GstPrelodgeChecklistService $gstChecklist,
        GstClearingCheckService $gstClearingCheck,
    ): array {
        $layout = (string) ($report['layout'] ?? GstWorksheetService::LAYOUT_QUARTERLY);
        $lodgePeriods = array_values(array_filter(
            $report['periods'] ?? [],
            function (array $period) use ($layout): bool {
                if ($layout === GstWorksheetService::LAYOUT_ANNUAL) {
                    return ($period['key'] ?? '') === 'fy';
                }

                return ($period['key'] ?? '') !== 'fy';
            }
        ));

        foreach ($report['entities'] as $index => $entityRow) {
            $entity = $entityRow['entity'];
            $checklist = [];
            $clearing = [];

            foreach ($lodgePeriods as $period) {
                $checklist[$period['key']] = $gstChecklist->forEntityPeriod(
                    $entity,
                    $period['start'],
                    $period['end'],
                );
                $clearing[$period['key']] = $gstClearingCheck->forEntityPeriod(
                    $entity,
                    $period['start'],
                    $period['end'],
                    $entityRow['periods'][$period['key']] ?? [],
                );
            }

            $report['entities'][$index]['checklist'] = $checklist;
            $report['entities'][$index]['clearing_check'] = $clearing;
        }

        $report['lodge_periods'] = $lodgePeriods;

        return $report;
    }
}
