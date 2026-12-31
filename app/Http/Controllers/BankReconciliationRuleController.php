<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\EnsuresOperationalBusinessEntity;
use App\Models\BankAccount;
use App\Models\BankReconciliationRule;
use App\Models\BusinessEntity;
use App\Models\ChartOfAccount;
use App\Models\Transaction;
use App\Services\BankStatementCodingMemory;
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
                ->with(['bankAccount', 'chartAccount', 'counterpartBankAccount'])
                ->where('business_entity_id', $selectedEntity->id)
                ->orderBy('sort_order')
                ->orderBy('id')
                ->get();

        $editingRule = null;
        if ($selectedEntity !== null && $request->integer('edit')) {
            $editingRule = $rules->firstWhere('id', $request->integer('edit'));
        }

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
            'editingRule' => $editingRule,
            'bankAccounts' => $bankAccounts,
            'chartAccounts' => $chartAccounts,
            'transactionTypes' => Transaction::allTypes(),
            'canManage' => $selectedEntity !== null && auth()->user()?->can('update', $selectedEntity),
        ]);
    }

    public function store(Request $request, BankStatementCodingMemory $codingMemory): RedirectResponse
    {
        $validated = $this->validatedRule($request);
        $entity = BusinessEntity::query()->findOrFail((int) $validated['business_entity_id']);
        $this->authorize('update', $entity);
        $this->ensureOperationalForAccounting($entity);
        $this->assertRuleCoding($validated, $entity);

        $validated['sort_order'] = $codingMemory->nextSortOrder((int) $entity->id);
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

    public function move(Request $request, BankReconciliationRule $bankReconciliationRule): RedirectResponse
    {
        $entity = $bankReconciliationRule->businessEntity;
        abort_unless($entity !== null, 404);
        $this->authorize('update', $entity);
        $this->ensureOperationalForAccounting($entity);

        $direction = $request->validate([
            'direction' => ['required', Rule::in(['up', 'down'])],
        ])['direction'];

        $ordered = BankReconciliationRule::query()
            ->where('business_entity_id', $entity->id)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $index = $ordered->search(fn (BankReconciliationRule $rule): bool => (int) $rule->id === (int) $bankReconciliationRule->id);
        if ($index === false) {
            abort(404);
        }

        $swapWith = $direction === 'up' ? $index - 1 : $index + 1;
        if ($swapWith >= 0 && $swapWith < $ordered->count()) {
            $reordered = $ordered->all();
            [$reordered[$index], $reordered[$swapWith]] = [$reordered[$swapWith], $reordered[$index]];

            // Renumber the whole list so rules that share an order value still move.
            foreach ($reordered as $position => $rule) {
                if ((int) $rule->sort_order !== $position + 1) {
                    $rule->update(['sort_order' => $position + 1]);
                }
            }
        }

        return redirect()
            ->route('bank-accounts.rules.index', ['business_entity_id' => $entity->id])
            ->with('success', 'Bank rule order updated.');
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
        $request->merge([
            'rule_type' => $request->input('rule_type', BankReconciliationRule::TYPE_CODING),
            'direction' => $request->input('direction', BankReconciliationRule::DIRECTION_ANY),
            'match_mode' => $request->input('match_mode', BankReconciliationRule::MATCH_ALL),
        ]);

        $validated = $request->validate([
            'business_entity_id' => ['required', BusinessEntity::ruleExistsOperational()],
            'bank_account_id' => ['nullable', 'integer', 'exists:bank_accounts,id'],
            'counterpart_bank_account_id' => ['nullable', 'integer', 'exists:bank_accounts,id'],
            'name' => ['required', 'string', 'max:120'],
            'rule_type' => ['required', Rule::in([BankReconciliationRule::TYPE_CODING, BankReconciliationRule::TYPE_TRANSFER])],
            'match_text' => ['nullable', 'string', 'max:191'],
            'payee_match_text' => ['nullable', 'string', 'max:191'],
            'reference_match_text' => ['nullable', 'string', 'max:191'],
            'direction' => ['required', Rule::in([
                BankReconciliationRule::DIRECTION_ANY,
                BankReconciliationRule::DIRECTION_OUT,
                BankReconciliationRule::DIRECTION_IN,
            ])],
            'match_mode' => ['required', Rule::in([BankReconciliationRule::MATCH_ALL, BankReconciliationRule::MATCH_ANY])],
            'amount_equals' => ['nullable', 'numeric', 'min:0'],
            'amount_min' => ['nullable', 'numeric', 'min:0'],
            'amount_max' => ['nullable', 'numeric', 'min:0'],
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
        $validated['counterpart_bank_account_id'] = ! empty($validated['counterpart_bank_account_id'])
            ? (int) $validated['counterpart_bank_account_id']
            : null;
        $validated['chart_account_id'] = ! empty($validated['chart_account_id'])
            ? (int) $validated['chart_account_id']
            : null;
        $validated['transaction_type'] = ! empty($validated['transaction_type'])
            ? (string) $validated['transaction_type']
            : null;
        $validated['is_active'] = $request->boolean('is_active', true);
        $validated['match_text'] = trim((string) ($validated['match_text'] ?? ''));
        $validated['payee_match_text'] = $this->nullableTrim($validated['payee_match_text'] ?? null);
        $validated['reference_match_text'] = $this->nullableTrim($validated['reference_match_text'] ?? null);
        $validated['amount_equals'] = $this->nullableAmount($validated['amount_equals'] ?? null);
        $validated['amount_min'] = $this->nullableAmount($validated['amount_min'] ?? null);
        $validated['amount_max'] = $this->nullableAmount($validated['amount_max'] ?? null);

        if ($validated['amount_equals'] !== null) {
            $validated['amount_min'] = null;
            $validated['amount_max'] = null;
        }

        if ($validated['rule_type'] === BankReconciliationRule::TYPE_TRANSFER) {
            $validated['chart_account_id'] = null;
            $validated['transaction_type'] = null;
        } else {
            $validated['counterpart_bank_account_id'] = null;
        }

        return $validated;
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function assertRuleCoding(array $validated, BusinessEntity $entity): void
    {
        if ($validated['match_text'] === ''
            && $validated['payee_match_text'] === null
            && $validated['reference_match_text'] === null) {
            throw ValidationException::withMessages([
                'match_text' => 'Enter description, payee, or reference text to match.',
            ]);
        }

        if ($validated['amount_min'] !== null
            && $validated['amount_max'] !== null
            && $validated['amount_min'] > $validated['amount_max']) {
            throw ValidationException::withMessages([
                'amount_min' => 'The minimum amount cannot be greater than the maximum amount.',
            ]);
        }

        if ($validated['rule_type'] === BankReconciliationRule::TYPE_TRANSFER) {
            if ($validated['counterpart_bank_account_id'] === null) {
                throw ValidationException::withMessages([
                    'counterpart_bank_account_id' => 'Choose the other bank account for this transfer.',
                ]);
            }
        } elseif ($validated['chart_account_id'] === null && $validated['transaction_type'] === null) {
            throw ValidationException::withMessages([
                'chart_account_id' => 'Choose a chart account or a transaction type.',
            ]);
        }

        foreach (['bank_account_id', 'counterpart_bank_account_id'] as $accountField) {
            if ($validated[$accountField] === null) {
                continue;
            }

            $account = BankAccount::query()->find($validated[$accountField]);
            if ($account === null
                || ! $account->isAccessibleByCurrentUser()
                || ! $account->canUseForTransaction($entity)) {
                throw ValidationException::withMessages([
                    $accountField => 'Choose a bank account you can use.',
                ]);
            }
        }

        if ($validated['bank_account_id'] !== null
            && $validated['counterpart_bank_account_id'] !== null
            && $validated['bank_account_id'] === $validated['counterpart_bank_account_id']) {
            throw ValidationException::withMessages([
                'counterpart_bank_account_id' => 'Choose a different account as the other side of the transfer.',
            ]);
        }
    }

    private function nullableTrim(mixed $value): ?string
    {
        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }

    private function nullableAmount(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        return round((float) $value, 2);
    }
}
