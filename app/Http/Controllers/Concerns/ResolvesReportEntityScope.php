<?php

namespace App\Http\Controllers\Concerns;

use App\Models\BusinessEntity;
use App\Support\ReportEntityScopeResolver;
use App\Support\WorkingEntityScope;
use Illuminate\Http\Request;

trait ResolvesReportEntityScope
{
    public const REPORT_ENTITY_SCOPE_SESSION_KEY = 'reports.entity_scope';

    public const IMPLICIT_REPORT_SCOPE_ATTRIBUTE = 'report_scope_is_implicit';

    /**
     * @return array<int>|null null = invalid “selected” with no entities
     */
    protected function resolveReportEntityIds(Request $request): ?array
    {
        $this->applyWorkingEntityWhenReportScopeMissing($request);

        $allowed = $this->allowedReportEntityIds($request);

        $ids = ReportEntityScopeResolver::resolve(
            $request->input('scope'),
            (array) $request->input('entity_ids', []),
            $allowed
        );

        if ($ids !== null && $ids !== []) {
            $this->rememberReportEntityScope($request, $ids);
        }

        return $ids;
    }

    /**
     * @param  array<int>  $resolvedEntityIds
     */
    protected function mergeReportFormScope(array $report, Request $request, array $resolvedEntityIds): array
    {
        return array_merge($report, ReportEntityScopeResolver::formState(
            $request->input('scope'),
            $resolvedEntityIds
        ));
    }

    /**
     * @return array<int>
     */
    protected function allowedReportEntityIds(Request $request): array
    {
        $user = $request->user();

        $query = BusinessEntity::forFinancialReports();
        if ($user && method_exists($user, 'accessibleBusinessEntityIds')) {
            $query->whereIn('id', $user->accessibleBusinessEntityIds());
        }

        return $query->orderBy('legal_name')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * @param  array<int>  $resolvedEntityIds
     */
    protected function rememberReportEntityScope(Request $request, array $resolvedEntityIds): void
    {
        if ($request->attributes->get(self::IMPLICIT_REPORT_SCOPE_ATTRIBUTE) === true) {
            return;
        }

        $request->session()->put(
            self::REPORT_ENTITY_SCOPE_SESSION_KEY,
            ReportEntityScopeResolver::formState($request->input('scope'), $resolvedEntityIds)
        );
    }

    /**
     * Restore hub picker state from the query string, then the last report scope.
     *
     * @param  array<int>  $allowedIds
     * @return array{forms_scope: string, forms_entity_ids: array<int>}
     */
    protected function restoredReportEntityScope(Request $request, array $allowedIds): array
    {
        $this->applyWorkingEntityWhenReportScopeMissing($request);

        $scope = $request->input('scope');
        $entityIds = (array) $request->input('entity_ids', []);

        if ($scope === null && $entityIds === []) {
            $stored = $request->session()->get(self::REPORT_ENTITY_SCOPE_SESSION_KEY, []);
            $scope = $stored['forms_scope'] ?? 'all';
            $entityIds = $stored['forms_entity_ids'] ?? [];
        }

        $resolved = ReportEntityScopeResolver::resolve($scope, $entityIds, $allowedIds);

        if ($resolved === null) {
            return ReportEntityScopeResolver::formState('all', []);
        }

        $formState = ReportEntityScopeResolver::formState($scope, $resolved);

        if ($resolved !== []) {
            $this->rememberReportEntityScope($request, $resolved);
        }

        return $formState;
    }

    /**
     * Scope this request to the given entities without saving it as the user's report choice.
     * Only an entity picked on a report itself is remembered for the Reports page.
     *
     * @param  array<int>  $entityIds
     */
    protected function applyImplicitReportScope(Request $request, array $entityIds): void
    {
        $request->merge([
            'scope' => 'selected',
            'entity_ids' => array_values($entityIds),
        ]);
        $request->attributes->set(self::IMPLICIT_REPORT_SCOPE_ATTRIBUTE, true);
    }

    protected function reportScopeIsInRequest(Request $request): bool
    {
        return $request->exists('scope') || $request->exists('entity_ids');
    }

    /**
     * Reports opened without their own entity scope follow the header choice.
     * An explicit report scope, including several entities, stays independent.
     */
    protected function applyWorkingEntityWhenReportScopeMissing(Request $request): void
    {
        if ($this->reportScopeIsInRequest($request)) {
            return;
        }

        $entityId = app(WorkingEntityScope::class)->selectedId();

        if ($entityId === null || ! in_array($entityId, $this->allowedReportEntityIds($request), true)) {
            return;
        }

        $this->applyImplicitReportScope($request, [$entityId]);
    }
}
