<?php

namespace App\Http\Controllers;

use App\Models\BusinessEntity;
use App\Models\Lease;
use App\Models\Tenant;
use App\Services\ContactAmountOwedService;
use App\Support\TableSort;
use App\Support\WorkingEntityScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\View\View;

class TenantDirectoryController extends Controller
{
    public function __construct(
        private readonly ContactAmountOwedService $amountOwed,
        private readonly WorkingEntityScope $workingEntity,
    ) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', BusinessEntity::class);

        $selectedEntityId = $this->workingEntity->idFromRequest($request, 'entity_id');
        $entityIds = $this->amountOwed->entityIds($selectedEntityId);
        $searchQuery = trim((string) $request->input('q', ''));
        $tableSort = TableSort::resolve($request, ['name', 'email', 'property', 'owed'], 'name', 'asc');

        $tenants = Tenant::query()
            ->with(['asset.businessEntity', 'leases'])
            ->whereHas('asset', function (Builder $query) use ($entityIds): void {
                $query->whereIn('business_entity_id', $entityIds === [] ? [0] : $entityIds);
            })
            ->when($searchQuery !== '', function (Builder $query) use ($searchQuery): void {
                $like = '%'.$searchQuery.'%';
                $amount = str_replace(['$', ',', ' '], '', $searchQuery);
                $query->where(function (Builder $inner) use ($like, $amount): void {
                    $inner->where('name', 'like', $like)
                        ->orWhere('email', 'like', $like)
                        ->orWhere('phone', 'like', $like)
                        ->orWhereHas('asset', fn (Builder $asset) => $asset->where('name', 'like', $like))
                        ->orWhereHas('leases', function (Builder $lease) use ($like, $amount): void {
                            $lease->where(function (Builder $match) use ($like, $amount): void {
                                $match->where('payment_frequency', 'like', $like)
                                    ->orWhere('terms', 'like', $like);

                                if (is_numeric($amount)) {
                                    $match->orWhere('rental_amount', (float) $amount)
                                        ->orWhere('rental_amount', 'like', $amount.'%');
                                }
                            });
                        });
                });
            })
            ->get();

        $owedByTenant = $this->amountOwed->tenantRemainingByTenantId(
            $entityIds,
            $tenants->pluck('id')->all(),
        );

        $tenants->each(function (Tenant $tenant) use ($owedByTenant): void {
            $tenant->setAttribute('amount_owed', $owedByTenant[$tenant->id] ?? 0.0);
            $tenant->setAttribute(
                'directory_lease',
                $this->directoryLease($tenant),
            );
        });

        $sorted = $tableSort->column === 'owed'
            ? $tenants->sortBy(fn (Tenant $tenant) => (float) $tenant->amount_owed, SORT_REGULAR, $tableSort->order === 'desc')
            : $tenants->sortBy(function (Tenant $tenant) use ($tableSort) {
                return match ($tableSort->column) {
                    'email' => mb_strtolower((string) $tenant->email),
                    'property' => mb_strtolower((string) ($tenant->asset?->name ?? '')),
                    default => mb_strtolower((string) $tenant->name),
                };
            }, SORT_REGULAR, $tableSort->order === 'desc');

        $page = max(1, (int) $request->input('page', 1));
        $perPage = 15;
        $tenants = new LengthAwarePaginator(
            $sorted->forPage($page, $perPage)->values(),
            $sorted->count(),
            $perPage,
            $page,
            [
                'path' => $request->url(),
                'query' => $request->query(),
            ],
        );

        $workingEntityName = $this->workingEntity->selectedEntity()?->legal_name;

        return view('tenants.index', compact(
            'tenants',
            'tableSort',
            'searchQuery',
            'workingEntityName',
        ));
    }

    /**
     * The latest lease that has started, or the next upcoming one when none has.
     */
    private function directoryLease(Tenant $tenant): ?Lease
    {
        $leases = $tenant->leases->sortBy('start_date');

        return $leases->last(fn (Lease $lease): bool => $lease->start_date === null || $lease->start_date->lte(now()))
            ?? $leases->first();
    }
}
