<?php

namespace App\Http\Controllers;

use App\Models\BusinessEntity;
use App\Models\Transaction;
use App\Models\Vendor;
use App\Services\ContactAmountOwedService;
use App\Services\VendorSyncService;
use App\Support\TableSort;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

class VendorsWorkspaceController extends Controller
{
    public function __construct(
        private readonly VendorSyncService $vendorSync
    ) {}

    public function workspace(Request $request): JsonResponse
    {
        $this->authorize('viewAny', BusinessEntity::class);

        $vendors = self::sortedVendors($request);
        $unlinkedGroups = self::sortedUnlinkedGroups($request, $this->vendorSync);

        return response()->json([
            'status' => true,
            'list_html' => self::listHtml($vendors, $request, $unlinkedGroups),
            'unlinked_html' => self::unlinkedHtml($unlinkedGroups, self::vendorOptions(), $request),
        ]);
    }

    public function createForm(): JsonResponse
    {
        $this->authorize('create', BusinessEntity::class);

        return response()->json([
            'status' => true,
            'html' => view('vendors.partials.form', [
                'vendor' => null,
                'usage' => null,
                'recentTransactions' => collect(),
                'mergeCandidates' => collect(),
                'referenceAreas' => $this->vendorSync->referenceAreas(),
            ])->render(),
        ]);
    }

    public function editForm(Vendor $vendor): JsonResponse
    {
        $this->authorize('create', BusinessEntity::class);

        return response()->json([
            'status' => true,
            'html' => view('vendors.partials.form', [
                'vendor' => $vendor,
                'usage' => $this->vendorSync->usageFor($vendor),
                'recentTransactions' => $this->vendorSync->linkedTransactionsQuery($vendor)
                    ->with(['businessEntity', 'asset'])
                    ->orderByDesc('date')
                    ->orderByDesc('id')
                    ->limit(10)
                    ->get(),
                'mergeCandidates' => Vendor::query()
                    ->where('id', '!=', $vendor->id)
                    ->orderBy('name')
                    ->get(),
                'referenceAreas' => $this->vendorSync->referenceAreas(),
            ])->render(),
        ]);
    }

    public static function tableSort(Request $request): TableSort
    {
        return TableSort::resolve($request, ['name', 'email', 'phone', 'abn', 'transactions', 'owed'], 'name', 'asc');
    }

    public static function unlinkedSort(Request $request): TableSort
    {
        return TableSort::resolve($request, ['label', 'count'], 'label', 'asc');
    }

    public static function searchQuery(Request $request): string
    {
        return trim((string) $request->input('q', ''));
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, Vendor>
     */
    public static function vendorOptions()
    {
        return Vendor::orderedForSelect();
    }

    /**
     * @return Collection<int, Vendor>
     */
    public static function sortedVendors(Request $request)
    {
        $tableSort = self::tableSort($request);
        $query = Vendor::query();
        self::applyLinkedTransactionCount($query);
        self::applySearch($query, self::searchQuery($request));
        $tableSort->applyToQuery($query, [
            'name' => 'name',
            'email' => 'email',
            'phone' => 'phone',
            'abn' => 'abn',
            'transactions' => 'transactions_count',
        ], 'name');

        $vendors = $query->get();
        self::attachAmountOwed($vendors);

        if ($tableSort->column === 'owed') {
            $vendors = $vendors
                ->sortBy(fn (Vendor $vendor) => (float) $vendor->amount_owed, SORT_REGULAR, $tableSort->order === 'desc')
                ->values();
        }

        return $vendors;
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Collection<int, Vendor>|Collection<int, Vendor>  $vendors
     */
    public static function attachAmountOwed($vendors): void
    {
        $amountOwed = app(ContactAmountOwedService::class);
        $owedByVendor = $amountOwed->vendorUnpaidByVendorId(
            $amountOwed->entityIds(),
            $vendors->pluck('id')->all(),
        );

        $vendors->each(function (Vendor $vendor) use ($owedByVendor): void {
            $vendor->setAttribute('amount_owed', $owedByVendor[$vendor->id] ?? 0.0);
        });
    }

    /**
     * @param  Builder<Vendor>  $query
     */
    public static function applyLinkedTransactionCount(Builder $query): void
    {
        $query->select('vendors.*')
            ->selectSub(
                Transaction::query()
                    ->selectRaw('count(*)')
                    ->where(function (Builder $inner) {
                        $inner->whereColumn('transactions.vendor_id', 'vendors.id')
                            ->orWhereExists(function ($exists) {
                                $exists->selectRaw('1')
                                    ->from('transaction_lines')
                                    ->whereColumn('transaction_lines.transaction_id', 'transactions.id')
                                    ->whereColumn('transaction_lines.vendor_id', 'vendors.id');
                            });
                    }),
                'transactions_count'
            );
    }

    /**
     * @param  Builder<Vendor>  $query
     */
    public static function applySearch(Builder $query, string $search): void
    {
        if ($search === '') {
            return;
        }

        $like = '%'.$search.'%';
        $digits = preg_replace('/\D/', '', $search) ?? '';

        $query->where(function (Builder $inner) use ($like, $digits) {
            $inner->where('name', 'like', $like)
                ->orWhere('contact_name', 'like', $like)
                ->orWhere('email', 'like', $like)
                ->orWhere('phone', 'like', $like)
                ->orWhere('abn', 'like', $like);

            if ($digits !== '') {
                $inner->orWhere('abn', 'like', '%'.$digits.'%');
            }
        });
    }

    /**
     * @return Collection<int, object>
     */
    public static function sortedUnlinkedGroups(Request $request, ?VendorSyncService $vendorSync = null): Collection
    {
        $vendorSync ??= app(VendorSyncService::class);
        $unlinkedSort = self::unlinkedSort($request);
        $groups = $vendorSync->unlinkedVendorNameGroups();

        return $unlinkedSort->sortCollection($groups, function ($group, string $column) {
            return match ($column) {
                'count' => (int) $group->transaction_count,
                default => $group->label,
            };
        });
    }

    public static function listHtml($vendors, ?Request $request = null, $unlinkedGroups = null): string
    {
        $request ??= request();

        return view('vendors.partials.list', [
            'vendors' => $vendors,
            'unlinkedGroups' => $unlinkedGroups ?? self::sortedUnlinkedGroups($request),
            'tableSort' => self::tableSort($request),
            'searchQuery' => self::searchQuery($request),
        ])->render();
    }

    public static function unlinkedHtml($unlinkedGroups, $vendors, ?Request $request = null): string
    {
        $request ??= request();

        return view('vendors.partials.unlinked', [
            'unlinkedGroups' => $unlinkedGroups,
            'vendors' => $vendors,
            'unlinkedSort' => self::unlinkedSort($request),
            'searchQuery' => self::searchQuery($request),
        ])->render();
    }
}
