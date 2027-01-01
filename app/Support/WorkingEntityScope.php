<?php

namespace App\Support;

use App\Models\BankAccount;
use App\Models\BusinessEntity;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Remembers the entity chosen in the header switcher.
 * Dashboard, invoices, transactions, bills, bank pages, assets, and reports follow this choice.
 */
final class WorkingEntityScope
{
    public const SESSION_KEY = 'working_entity_id';

    /**
     * Pages that follow the header choice, with the URL key of their own entity filter.
     *
     * @var array<string, string>
     */
    public const PAGE_FILTER_KEYS = [
        'dashboard' => 'entity',
        'invoices.index' => 'entity_id',
        'transactions.index' => 'entity_id',
        'bills-tasks.index' => 'entity_id',
        'assets.index' => 'entity_id',
        'tenants.index' => 'entity_id',
        'bank-accounts.index' => 'entity_id',
        'bank-accounts.overview' => 'holder',
    ];

    /**
     * Report pages keep their own entity scope in the URL.
     *
     * @var list<string>
     */
    public const REPORT_SCOPE_ROUTES = [
        'financial-reports.index',
        'financial-reports.entity-summary',
        'financial-reports.profit-loss',
        'financial-reports.gst',
        'financial-reports.balance-sheet',
        'financial-reports.trial-balance',
        'financial-reports.cash-flow',
        'financial-reports.account-transactions',
        'financial-reports.tracking-categories',
        'financial-reports.journal-entries.index',
        'financial-reports.car-register',
        'financial-reports.ato-lodgements',
        'financial-reports.asset-summary',
        'financial-reports.aged-receivables',
        'financial-reports.aged-payables',
        'portfolio.index',
    ];

    public function selectedId(): ?int
    {
        $entity = $this->selectedEntity();

        return $entity?->id;
    }

    public function selectedEntity(): ?BusinessEntity
    {
        $storedId = session(self::SESSION_KEY);

        if (! is_numeric($storedId) || (int) $storedId < 1) {
            $this->forget();

            return null;
        }

        $entity = BusinessEntity::query()
            ->operationalEntities()
            ->find((int) $storedId, ['id', 'legal_name', 'entity_type']);

        if (! $entity instanceof BusinessEntity) {
            $this->forget();

            return null;
        }

        return $entity;
    }

    /**
     * @return Collection<int, BusinessEntity>
     */
    public function options(): Collection
    {
        return BusinessEntity::query()
            ->operationalEntities()
            ->orderBy('legal_name')
            ->get(['id', 'legal_name', 'entity_type']);
    }

    public function remember(?int $entityId): bool
    {
        if ($entityId === null) {
            $this->forget();

            return true;
        }

        $allowed = BusinessEntity::query()->operationalEntities()->whereKey($entityId)->exists();

        if (! $allowed) {
            return false;
        }

        session([self::SESSION_KEY => $entityId]);

        return true;
    }

    /**
     * Use an explicit page filter when present, otherwise the remembered header choice.
     * Choosing All entities or one entity on the page also updates the header.
     */
    public function idFromRequest(Request $request, string $key): ?int
    {
        if (! $request->exists($key)) {
            return $this->selectedId();
        }

        $raw = $request->input($key);

        if ($raw === null || $raw === '') {
            $this->forget();

            return null;
        }

        if (! is_numeric($raw) || (int) $raw < 1) {
            return $this->selectedId();
        }

        $entityId = (int) $raw;

        if (! $this->remember($entityId)) {
            return $this->selectedId();
        }

        return $entityId;
    }

    public function selectedBankHolderKey(): ?string
    {
        $entityId = $this->selectedId();

        return $entityId === null ? null : 'entity:'.$entityId;
    }

    /**
     * Keep accounts held by the working entity. Person-held accounts stay on All entities.
     *
     * @param  Collection<int, BankAccount>  $accounts
     * @return Collection<int, BankAccount>
     */
    public function bankAccountsHeldBySelection(Collection $accounts): Collection
    {
        $entityId = $this->selectedId();

        if ($entityId === null) {
            return $accounts;
        }

        return $accounts
            ->filter(function (BankAccount $account) use ($entityId): bool {
                return $account->holder_type === BankAccount::HOLDER_ENTITY
                    && (int) $account->holder_entity_id === $entityId;
            })
            ->values();
    }

    public function forget(): void
    {
        session()->forget(self::SESSION_KEY);
    }
}
