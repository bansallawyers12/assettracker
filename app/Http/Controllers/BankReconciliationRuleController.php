<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\EnsuresOperationalBusinessEntity;
use App\Models\BankAccount;
use App\Models\BankReconciliationRule;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Transaction;
use App\Support\WorkingEntityScope;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class BankReconciliationRuleController extends Controller
{
    use EnsuresOperationalBusinessEntity;

    public function index(Request $request, WorkingEntityScope $workingEntity): View
    {
        $this->authorize('viewAny', BusinessEntity::class);

        $entities = BusinessEntity::query()
            ->operationalEntities()
            ->orderBy('legal_name')
            ->get()
            ->filter(fn (BusinessEntity $entity): bool => (bool) $request->user()?->can('view', $entity))
            ->values();
        $entityId = $request->integer('business_entity_id') ?: $workingEntity->selectedId();
        $selectedEntity = $entityId ? $entities->firstWhere('id', $entityId) : null;

        $rules = $selectedEntity === null
            ? collect()
            : BankReconciliationRule::query()
                ->with(['bankAccount', 'chartAccount'])
                ->where('business_entity_id', $selectedEntity->id)
                ->orderBy('name')
                ->get();

        $bankAccounts = $selectedEntity === null
            ? collect()
            : BankAccount::query()
                ->orderBy('account_name')
                ->get()
                ->filter(fn (BankAccount $account): bool => $account->isAccessibleByCurrentUser()
                    && $account->canUseForTransaction($selectedEntity))
                ->values();

        $chartAccounts = ChartOfAccount::activeForSelect($selectedEntity?->id);

        return view('bank-accounts.rules', [
            'entities' => $entities,
            'selectedEntity' => $selectedEntity,
            'rules' => $rules,
            'bankAccounts' => $bankAccounts,
            'chartAccounts' => $chartAccounts,
            'transactionTypes' => Transaction::allTypes(),
            'canManage' => $selectedEntity !== null && auth()->user()?->can('update', $selectedEntity),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validatedRule($request);
        $entity = BusinessEntity::query()->findOrFail((int) $validated['business_entity_id']);
        $this->authorize('update', $entity);
        $this->ensureOperationalForAccounting($entity);
        $this->assertRuleCoding($validated, $entity);

        BankReconciliationRule::query()->create($validated);

        return redirect()
            ->route('bank-accounts.rules.index', ['business_entity_id' => $entity->id])
            ->with('success', 'Bank rule saved. It will suggest coding and will not post on its own.');
    }

    public function update(Request $request, BankReconciliationRule $bankReconciliationRule): RedirectResponse
    {
        $entity = $bankReconciliationRule->businessEntity;
        abort_unless($entity !== null, 404);
        $this->authorize('update', $entity);
        $this->ensureOperationalForAccounting($entity);

        $validated = $this->validatedRule($request, $entity->id);
        $this->assertRuleCoding($validated, $entity);

        $bankReconciliationRule->update($validated);

        return redirect()
            ->route('bank-accounts.rules.index', ['business_entity_id' => $entity->id])
            ->with('success', 'Bank rule updated.');
    }

    public function destroy(BankReconciliationRule $bankReconciliationRule): RedirectResponse
    {
        $entity = $bankReconciliationRule->businessEntity;
        abort_unless($entity !== null, 404);
        $this->authorize('update', $entity);
        $this->ensureOperationalForAccounting($entity);

        $entityId = (int) $entity->id;
        $bankReconciliationRule->delete();

        return redirect()
            ->route('bank-accounts.rules.index', ['business_entity_id' => $entityId])
            ->with('success', 'Bank rule deleted.');
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedRule(Request $request, ?int $lockedEntityId = null): array
    {
        $validated = $request->validate([
            'business_entity_id' => ['required', BusinessEntity::ruleExistsOperational()],
            'bank_account_id' => ['nullable', 'integer', 'exists:bank_accounts,id'],
            'name' => ['required', 'string', 'max:120'],
            'match_text' => ['required', 'string', 'max:191'],
            'transaction_type' => ['nullable', 'string', Rule::in(array_keys(Transaction::allTypes()))],
            'chart_account_id' => ['nullable', 'integer', 'exists:chart_of_accounts,id'],
            'is_active' => ['sometimes', 'boolean'],
        ]);

        if ($lockedEntityId !== null) {
            $validated['business_entity_id'] = $lockedEntityId;
        }

        $validated['bank_account_id'] = ! empty($validated['bank_account_id'])
            ? (int) $validated['bank_account_id']
            : null;
        $validated['chart_account_id'] = ! empty($validated['chart_account_id'])
            ? (int) $validated['chart_account_id']
            : null;
        $validated['transaction_type'] = ! empty($validated['transaction_type'])
            ? (string) $validated['transaction_type']
            : null;
        $validated['is_active'] = $request->boolean('is_active', true);
        $validated['match_text'] = trim((string) $validated['match_text']);

        return $validated;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function assertRuleCoding(array $validated, BusinessEntity $entity): void
    {
        if ($validated['chart_account_id'] === null && $validated['transaction_type'] === null) {
            throw ValidationException::withMessages([
                'chart_account_id' => 'Choose a chart account or a transaction type.',
            ]);
        }

        if ($validated['bank_account_id'] !== null) {
            $account = BankAccount::query()->find($validated['bank_account_id']);
            if ($account === null
                || ! $account->isAccessibleByCurrentUser()
                || ! $account->canUseForTransaction($entity)) {
                throw ValidationException::withMessages([
                    'bank_account_id' => 'Choose a bank account you can use.',
                ]);
            }
        }
    }
}
