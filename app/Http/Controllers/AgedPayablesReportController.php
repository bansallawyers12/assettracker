<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\ResolvesReportEntityScope;
use App\Models\BusinessEntity;
use App\Models\Vendor;
use App\Services\AgedPayablesReportService;
use App\Support\ReportEntityScopeLabel;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AgedPayablesReportController extends Controller
{
    use ResolvesReportEntityScope;

    public function __construct(
        private AgedPayablesReportService $agedPayablesReportService,
    ) {}

    public function index(Request $request): View|RedirectResponse|StreamedResponse
    {
        $this->authorize('viewAny', BusinessEntity::class);

        $entityIds = $this->resolveReportEntityIds($request);
        if ($entityIds === null) {
            return redirect()
                ->route('financial-reports.aged-payables', $request->except('entity_ids'))
                ->with('error', 'Choose at least one entity, or select “All reporting entities”.');
        }

        if ($entityIds === []) {
            return redirect()
                ->route('financial-reports.index')
                ->with('error', 'No reporting entities are available.');
        }

        $vendorId = $request->integer('vendor_id') ?: null;
        $vendor = $vendorId ? Vendor::query()->find($vendorId) : null;
        if ($vendorId && $vendor === null) {
            $vendorId = null;
        }

        $report = $this->agedPayablesReportService->report($entityIds, null, $vendor?->id);
        $businessEntities = BusinessEntity::forFinancialReports()->orderBy('legal_name')->get();
        $formsScope = $request->input('scope') === 'selected' ? 'selected' : 'all';
        $formsEntityIds = $formsScope === 'selected' ? $entityIds : [];
        $entityScopeLabel = ReportEntityScopeLabel::format($formsScope, $formsEntityIds, $businessEntities);

        if ($request->query('format') === 'csv') {
            $csv = $this->agedPayablesReportService->csv($report, $entityScopeLabel);

            return response()->streamDownload(function () use ($csv): void {
                echo $csv;
            }, 'aged-payables-'.$report['as_of'].'.csv', [
                'Content-Type' => 'text/csv; charset=UTF-8',
            ]);
        }

        return view('financial-reports.aged-payables', [
            'report' => $report,
            'businessEntities' => $businessEntities,
            'formsScope' => $formsScope,
            'formsEntityIds' => $formsEntityIds,
            'entityScopeLabel' => $entityScopeLabel,
            'vendor' => $vendor,
        ]);
    }
}
