<?php

namespace App\Http\Controllers;

use App\Models\BusinessEntity;
use App\Support\WorkingEntityScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

class WorkingEntityController extends Controller
{
    public function update(Request $request, WorkingEntityScope $scope): RedirectResponse
    {
        $this->authorize('viewAny', BusinessEntity::class);

        $validated = $request->validate([
            'entity_id' => ['nullable', 'integer'],
        ]);

        $entityId = isset($validated['entity_id']) ? (int) $validated['entity_id'] : null;

        if ($entityId === 0) {
            $entityId = null;
        }

        if (! $scope->remember($entityId)) {
            return back()->with('error', 'That entity is not available.');
        }

        $request->session()->forget(FinancialReportController::REPORT_ENTITY_SCOPE_SESSION_KEY);

        return redirect()->to($this->returnUrlWithoutPageEntityFilter());
    }

    /**
     * The page being returned to may carry its own entity filter in the URL.
     * Drop it, otherwise that old filter would replace the choice just made.
     */
    private function returnUrlWithoutPageEntityFilter(): string
    {
        $previous = url()->previous();
        [$path, $queryString] = array_pad(explode('?', $previous, 2), 2, '');

        if ($queryString === '') {
            return $previous;
        }

        foreach (WorkingEntityScope::PAGE_FILTER_KEYS as $routeName => $filterKey) {
            if (rtrim($path, '/') !== rtrim(route($routeName), '/')) {
                continue;
            }

            parse_str($queryString, $query);
            unset($query[$filterKey], $query['page']);

            if ($routeName === 'transactions.index') {
                unset($query['entity_ids'], $query['scope']);
            }

            return $query === [] ? $path : $path.'?'.Arr::query($query);
        }

        foreach (WorkingEntityScope::REPORT_SCOPE_ROUTES as $routeName) {
            if (rtrim($path, '/') !== rtrim(route($routeName), '/')) {
                continue;
            }

            parse_str($queryString, $query);
            unset($query['scope'], $query['entity_ids'], $query['page']);

            return $query === [] ? $path : $path.'?'.Arr::query($query);
        }

        return $previous;
    }
}
