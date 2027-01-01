<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\BusinessEntity;
use App\Models\EntityPerson;
use App\Models\Note;
use App\Models\Reminder;
use App\Models\Transaction;
use App\Support\WorkingEntityScope;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class BillsTasksController extends Controller
{
    private const PER_PAGE = 25;

    public function index(Request $request, WorkingEntityScope $workingEntity): View
    {
        $this->authorize('viewAny', BusinessEntity::class);
        $this->authorize('viewAny', Reminder::class);

        $tab = $request->query('tab', 'unpaid');
        if (! in_array($tab, ['unpaid', 'drafts', 'due', 'paid', 'completed'], true)) {
            $tab = 'unpaid';
        }

        $selectedEntityId = $workingEntity->idFromRequest($request, 'entity_id');
        $entityScoped = $selectedEntityId !== null;
        $opIds = $this->operationalBusinessEntityIds($selectedEntityId);

        $unpaidExpenseQuery = $this->transactionOperationalQuery($opIds)->awaitingExpensePayment();
        $unpaidBillSummary = [
            'count' => (clone $unpaidExpenseQuery)->count(),
            'total' => round((float) (clone $unpaidExpenseQuery)->sum('amount'), 2),
            'overdue' => round((float) (clone $unpaidExpenseQuery)
                ->whereNotNull('due_date')
                ->whereDate('due_date', '<', now()->toDateString())
                ->sum('amount'), 2),
        ];

        $tabCounts = [
            'unpaid' => $unpaidBillSummary['count'],
            'drafts' => $this->transactionOperationalQuery($opIds)->draft()->count(),
            'due' => $this->dueItemsTotalCount($opIds, $entityScoped),
            'paid' => $this->transactionOperationalQuery($opIds)->where('payment_status', 'paid')->count(),
            'completed' => $this->reminderOperationalQuery($opIds, $entityScoped)->where('is_completed', true)->count(),
        ];

        $unpaidTransactions = null;
        $draftTransactions = null;
        $paidTransactions = null;
        $completedReminders = null;
        $duePaginator = null;

        if ($tab === 'unpaid') {
            $unpaidTransactions = $this->transactionOperationalQuery($opIds)
                ->awaitingExpensePayment()
                ->with(['businessEntity', 'asset', 'lines'])
                ->orderByRaw('CASE WHEN due_date IS NULL THEN 1 ELSE 0 END')
                ->orderBy('due_date')
                ->orderByDesc('date')
                ->paginate(self::PER_PAGE)
                ->withQueryString();
        } elseif ($tab === 'drafts') {
            $draftTransactions = $this->transactionOperationalQuery($opIds)
                ->draft()
                ->with(['businessEntity', 'asset', 'lines'])
                ->orderByRaw('CASE WHEN due_date IS NULL THEN 1 ELSE 0 END')
                ->orderBy('due_date')
                ->orderByDesc('date')
                ->paginate(self::PER_PAGE)
                ->withQueryString();
        } elseif ($tab === 'paid') {
            $paidTransactions = $this->transactionOperationalQuery($opIds)
                ->where('payment_status', 'paid')
                ->with(['businessEntity', 'asset', 'lines'])
                ->orderByRaw('CASE WHEN paid_at IS NULL THEN 1 ELSE 0 END')
                ->orderByDesc('paid_at')
                ->orderByDesc('date')
                ->paginate(self::PER_PAGE)
                ->withQueryString();
        } elseif ($tab === 'completed') {
            $completedReminders = $this->reminderOperationalQuery($opIds, $entityScoped)
                ->where('is_completed', true)
                ->with(['businessEntity', 'asset', 'user'])
                ->orderByRaw('COALESCE(completed_at, updated_at) DESC')
                ->orderByDesc('id')
                ->paginate(self::PER_PAGE)
                ->withQueryString();
        } else {
            $duePaginator = $this->paginatedDueItems($request, $opIds, $entityScoped);
        }

        $workingEntityName = $workingEntity->selectedEntity()?->legal_name;

        return view('bills-tasks.index', compact(
            'tab',
            'tabCounts',
            'unpaidTransactions',
            'draftTransactions',
            'paidTransactions',
            'completedReminders',
            'duePaginator',
            'workingEntityName',
            'unpaidBillSummary'
        ));
    }

    /**
     * @param  list<int>  $opIds
     */
    private function dueItemsTotalCount(array $opIds, bool $entityScoped): int
    {
        return $this->reminderOperationalQuery($opIds, $entityScoped)->active()->whereNotNull('next_due_date')->count()
            + $this->noteReminderOperationalQuery($opIds, $entityScoped)->whereNotNull('reminder_date')->count()
            + $this->transactionOperationalQuery($opIds)->awaitingExpensePayment()->whereNotNull('due_date')->count()
            + $this->assetDueItemsCount($opIds)
            + $this->entityPersonOperationalQuery($opIds)->whereNotNull('asic_due_date')->count()
            + $this->asicRenewalDueItemsCount($opIds);
    }

    /**
     * @param  list<int>  $opIds
     * @return LengthAwarePaginator<int, object>
     */
    private function paginatedDueItems(Request $request, array $opIds, bool $entityScoped): LengthAwarePaginator
    {
        $items = collect();

        $this->reminderOperationalQuery($opIds, $entityScoped)
            ->active()
            ->whereNotNull('next_due_date')
            ->with(['businessEntity', 'asset', 'user'])
            ->orderBy('next_due_date')
            ->get()
            ->each(function (Reminder $r) use ($items) {
                $items->push((object) [
                    'kind' => 'reminder',
                    'sort_date' => $r->next_due_date,
                    'reminder' => $r,
                    'note' => null,
                    'transaction' => null,
                    'asset' => null,
                    'entityPerson' => null,
                ]);
            });

        $this->noteReminderOperationalQuery($opIds, $entityScoped)
            ->whereNotNull('reminder_date')
            ->with(['businessEntity', 'asset', 'user'])
            ->orderBy('reminder_date')
            ->get()
            ->each(function (Note $n) use ($items) {
                $items->push((object) [
                    'kind' => 'note',
                    'sort_date' => $n->reminder_date,
                    'reminder' => null,
                    'note' => $n,
                    'transaction' => null,
                    'asset' => null,
                    'entityPerson' => null,
                ]);
            });

        $this->transactionOperationalQuery($opIds)
            ->awaitingExpensePayment()
            ->whereNotNull('due_date')
            ->with(['businessEntity', 'asset', 'lines'])
            ->orderBy('due_date')
            ->get()
            ->each(function (Transaction $t) use ($items) {
                $items->push((object) [
                    'kind' => 'bill',
                    'sort_date' => Carbon::parse($t->due_date)->startOfDay(),
                    'reminder' => null,
                    'note' => null,
                    'transaction' => $t,
                    'asset' => null,
                    'entityPerson' => null,
                ]);
            });

        $this->appendAssetDueItems($items, $opIds);

        $this->entityPersonOperationalQuery($opIds)
            ->whereNotNull('asic_due_date')
            ->with(['businessEntity', 'person'])
            ->orderBy('asic_due_date')
            ->get()
            ->each(function (EntityPerson $ep) use ($items) {
                $items->push((object) [
                    'kind' => 'asic',
                    'sort_date' => $ep->asic_due_date,
                    'reminder' => null,
                    'note' => null,
                    'transaction' => null,
                    'asset' => null,
                    'entityPerson' => $ep,
                ]);
            });

        $this->appendAsicRenewalDueItems($items, $opIds);

        $sorted = $items->sortBy(function ($row) {
            return $row->sort_date?->timestamp ?? PHP_INT_MAX;
        })->values();

        $page = max(1, (int) $request->query('page', 1));
        $total = $sorted->count();
        $slice = $sorted->slice(($page - 1) * self::PER_PAGE, self::PER_PAGE)->values();

        return new LengthAwarePaginator(
            $slice,
            $total,
            self::PER_PAGE,
            $page,
            [
                'path' => $request->url(),
                'query' => array_merge($request->query(), ['tab' => 'due']),
            ]
        );
    }

    /**
     * @return list<int>
     */
    private function operationalBusinessEntityIds(?int $selectedEntityId = null): array
    {
        $ids = BusinessEntity::query()->operationalEntities()->pluck('id')->all();

        if ($selectedEntityId === null) {
            return $ids;
        }

        return in_array($selectedEntityId, $ids, true) ? [$selectedEntityId] : [];
    }

    /**
     * @param  list<int>  $opIds
     * @return Builder<Transaction>
     */
    private function transactionOperationalQuery(array $opIds): Builder
    {
        $q = Transaction::query();
        if ($opIds === []) {
            return $q->whereRaw('0 = 1');
        }

        return $q->whereIn('business_entity_id', $opIds);
    }

    /**
     * @param  list<int>  $opIds
     * @return Builder<Reminder>
     */
    private function reminderOperationalQuery(array $opIds, bool $entityScoped = false): Builder
    {
        $q = Reminder::query();
        if ($opIds === []) {
            return $q->whereRaw('0 = 1');
        }

        if ($entityScoped) {
            return $q->whereIn('business_entity_id', $opIds);
        }

        return $q->where(function (Builder $w) use ($opIds) {
            $w->whereNull('business_entity_id')
                ->orWhereIn('business_entity_id', $opIds);
        });
    }

    /**
     * @param  list<int>  $opIds
     * @return Builder<Note>
     */
    private function noteReminderOperationalQuery(array $opIds, bool $entityScoped = false): Builder
    {
        $q = Note::query()->where('is_reminder', true);
        if ($opIds === []) {
            return $q->whereRaw('0 = 1');
        }

        if ($entityScoped) {
            return $q->whereIn('business_entity_id', $opIds);
        }

        return $q->where(function (Builder $w) use ($opIds) {
            $w->whereNull('business_entity_id')
                ->orWhereIn('business_entity_id', $opIds);
        });
    }

    /**
     * @param  list<int>  $opIds
     */
    private function assetDueItemsCount(array $opIds): int
    {
        $count = 0;

        $this->assetOperationalQuery($opIds)
            ->get()
            ->each(function (Asset $asset) use (&$count) {
                foreach (Asset::DUE_DATE_REMINDERS as $def) {
                    if ($asset->{$def['field']} !== null) {
                        $count++;
                    }
                }
            });

        return $count;
    }

    /**
     * @param  Collection<int, object>  $items
     * @param  list<int>  $opIds
     */
    private function appendAssetDueItems(Collection $items, array $opIds): void
    {
        $this->assetOperationalQuery($opIds)
            ->with('businessEntity')
            ->get()
            ->each(function (Asset $asset) use ($items) {
                foreach (Asset::DUE_DATE_REMINDERS as $def) {
                    $date = $asset->{$def['field']};
                    if ($date === null) {
                        continue;
                    }

                    $items->push((object) [
                        'kind' => 'asset_due',
                        'sort_date' => Carbon::parse($date)->startOfDay(),
                        'reminder' => null,
                        'note' => null,
                        'transaction' => null,
                        'asset' => $asset,
                        'entityPerson' => null,
                        'due_label' => $def['label'],
                        'finalize_type' => $def['finalize_type'],
                    ]);
                }
            });
    }

    /**
     * @param  list<int>  $opIds
     * @return Builder<Asset>
     */
    private function assetOperationalQuery(array $opIds): Builder
    {
        $q = Asset::query();
        if ($opIds === []) {
            return $q->whereRaw('0 = 1');
        }

        return $q->whereIn('business_entity_id', $opIds);
    }

    /**
     * @param  list<int>  $opIds
     * @return Builder<EntityPerson>
     */
    private function entityPersonOperationalQuery(array $opIds): Builder
    {
        $q = EntityPerson::query();
        if ($opIds === []) {
            return $q->whereRaw('0 = 1');
        }

        return $q->whereIn('business_entity_id', $opIds);
    }

    /**
     * @param  list<int>  $opIds
     */
    private function asicRenewalDueItemsCount(array $opIds): int
    {
        if ($opIds === []) {
            return 0;
        }

        return BusinessEntity::upcomingAsicRenewalRows(15)
            ->filter(fn (object $row) => in_array($row->entity->id, $opIds, true))
            ->count();
    }

    /**
     * @param  Collection<int, object>  $items
     * @param  list<int>  $opIds
     */
    private function appendAsicRenewalDueItems(Collection $items, array $opIds): void
    {
        if ($opIds === []) {
            return;
        }

        BusinessEntity::upcomingAsicRenewalRows(15)
            ->filter(fn (object $row) => in_array($row->entity->id, $opIds, true))
            ->each(function (object $row) use ($items) {
                $items->push((object) [
                    'kind' => 'asic_renewal',
                    'sort_date' => $row->due_date,
                    'reminder' => null,
                    'note' => null,
                    'transaction' => null,
                    'asset' => null,
                    'entityPerson' => null,
                    'businessEntity' => $row->entity,
                ]);
            });
    }
}
