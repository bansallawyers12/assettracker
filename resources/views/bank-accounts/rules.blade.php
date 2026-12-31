<x-app-layout>
    <div class="w-full px-4 sm:px-6 lg:px-8 py-8 space-y-6">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
            <div>
                <p class="text-xs font-medium uppercase tracking-wide text-gray-500 dark:text-gray-400">Banking</p>
                <h1 class="mt-1 text-3xl font-bold text-gray-900 dark:text-gray-100">Bank rules</h1>
                <p class="mt-1 text-sm text-gray-600 dark:text-gray-400">
                    When a statement line matches the conditions, Reconcile suggests this coding or transfer. The first matching rule wins. Nothing posts until you select OK or Accept selected.
                </p>
            </div>
            <a
                href="{{ route('bank-accounts.overview') }}"
                class="inline-flex shrink-0 items-center justify-center rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200"
            >
                Bank overview
            </a>
        </div>

        @if (session('success'))
            <div class="rounded-md border border-emerald-200 bg-emerald-50 px-3 py-2 text-sm text-emerald-800 dark:border-emerald-900/50 dark:bg-emerald-950/30 dark:text-emerald-200">
                {{ session('success') }}
            </div>
        @endif

        <form method="GET" action="{{ route('bank-accounts.rules.index') }}" class="rounded-2xl border border-gray-200 bg-white p-4 shadow-xs dark:border-gray-700 dark:bg-gray-800">
            <label for="business_entity_id" class="block text-xs font-medium text-gray-700 dark:text-gray-300">Business entity</label>
            <select
                id="business_entity_id"
                name="business_entity_id"
                class="mt-1 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100"
                onchange="this.form.submit()"
            >
                <option value="">Select entity…</option>
                @foreach ($entities as $entity)
                    <option value="{{ $entity->id }}" @selected((int) ($selectedEntity?->id ?? 0) === (int) $entity->id)>
                        {{ $entity->legal_name }}
                    </option>
                @endforeach
            </select>
        </form>

        @if ($selectedEntity)
            @if ($canManage)
                @php
                    $formRule = $editingRule;
                    $formAction = $formRule
                        ? route('bank-accounts.rules.update', $formRule)
                        : route('bank-accounts.rules.store');
                    $ruleType = old('rule_type', $formRule?->rule_type ?? 'coding');
                    $direction = old('direction', $formRule?->direction ?? 'any');
                    $matchMode = old('match_mode', $formRule?->match_mode ?? 'all');
                @endphp
                <form method="POST" action="{{ $formAction }}" class="rounded-2xl border border-gray-200 bg-white p-4 shadow-xs space-y-4 dark:border-gray-700 dark:bg-gray-800" data-bank-rule-form>
                    @csrf
                    @if ($formRule)
                        @method('PUT')
                    @endif
                    <input type="hidden" name="business_entity_id" value="{{ $selectedEntity->id }}">
                    <div class="flex items-center justify-between gap-3">
                        <h2 class="text-sm font-semibold text-gray-900 dark:text-gray-100">{{ $formRule ? 'Edit rule' : 'Add a rule' }}</h2>
                        @if ($formRule)
                            <a href="{{ route('bank-accounts.rules.index', ['business_entity_id' => $selectedEntity->id]) }}" class="text-xs font-medium text-indigo-700 hover:text-indigo-500">Cancel edit</a>
                        @endif
                    </div>
                    <div class="grid gap-4 md:grid-cols-2">
                        <div>
                            <label for="rule_name" class="block text-xs font-medium text-gray-700 dark:text-gray-300">Name</label>
                            <input id="rule_name" name="name" value="{{ old('name', $formRule?->name) }}" required class="mt-1 block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                            @error('name') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="rule_type" class="block text-xs font-medium text-gray-700 dark:text-gray-300">Rule type</label>
                            <select id="rule_type" name="rule_type" class="mt-1 block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100" data-bank-rule-type>
                                <option value="coding" @selected($ruleType === 'coding')>Spend or receive</option>
                                <option value="transfer" @selected($ruleType === 'transfer')>Transfer</option>
                            </select>
                        </div>
                        <div>
                            <label for="match_text" class="block text-xs font-medium text-gray-700 dark:text-gray-300">Description contains</label>
                            <input id="match_text" name="match_text" value="{{ old('match_text', $formRule?->match_text) }}" placeholder="SOUTH EAST WATER" class="mt-1 block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                            @error('match_text') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="payee_match_text" class="block text-xs font-medium text-gray-700 dark:text-gray-300">Payee contains</label>
                            <input id="payee_match_text" name="payee_match_text" value="{{ old('payee_match_text', $formRule?->payee_match_text) }}" placeholder="Optional, if Payee was imported" class="mt-1 block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                            @error('payee_match_text') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="reference_match_text" class="block text-xs font-medium text-gray-700 dark:text-gray-300">Reference contains</label>
                            <input id="reference_match_text" name="reference_match_text" value="{{ old('reference_match_text', $formRule?->reference_match_text) }}" placeholder="Optional, if Reference was imported" class="mt-1 block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                            @error('reference_match_text') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="match_mode" class="block text-xs font-medium text-gray-700 dark:text-gray-300">Conditions</label>
                            <select id="match_mode" name="match_mode" class="mt-1 block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                                <option value="all" @selected($matchMode === 'all')>Match all conditions</option>
                                <option value="any" @selected($matchMode === 'any')>Match any condition</option>
                            </select>
                        </div>
                        <div>
                            <label for="direction" class="block text-xs font-medium text-gray-700 dark:text-gray-300">Money</label>
                            <select id="direction" name="direction" class="mt-1 block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                                <option value="any" @selected($direction === 'any')>In and out</option>
                                <option value="out" @selected($direction === 'out')>Money out</option>
                                <option value="in" @selected($direction === 'in')>Money in</option>
                            </select>
                        </div>
                        <div>
                            <label for="amount_equals" class="block text-xs font-medium text-gray-700 dark:text-gray-300">Amount equals</label>
                            <input id="amount_equals" name="amount_equals" type="number" step="0.01" min="0" value="{{ old('amount_equals', $formRule?->amount_equals) }}" placeholder="12.00" class="mt-1 block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                            @error('amount_equals') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="amount_min" class="block text-xs font-medium text-gray-700 dark:text-gray-300">Amount from</label>
                            <input id="amount_min" name="amount_min" type="number" step="0.01" min="0" value="{{ old('amount_min', $formRule?->amount_min) }}" class="mt-1 block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                            @error('amount_min') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="amount_max" class="block text-xs font-medium text-gray-700 dark:text-gray-300">Amount to</label>
                            <input id="amount_max" name="amount_max" type="number" step="0.01" min="0" value="{{ old('amount_max', $formRule?->amount_max) }}" class="mt-1 block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                            @error('amount_max') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div data-bank-rule-coding>
                            <label for="chart_account_id" class="block text-xs font-medium text-gray-700 dark:text-gray-300">Chart account</label>
                            <select id="chart_account_id" name="chart_account_id" class="mt-1 block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                                <option value="">None</option>
                                @foreach ($chartAccounts as $chartAccount)
                                    <option value="{{ $chartAccount->id }}" @selected((string) old('chart_account_id', $formRule?->chart_account_id) === (string) $chartAccount->id)>
                                        {{ $chartAccount->account_code }} — {{ $chartAccount->account_name }}
                                    </option>
                                @endforeach
                            </select>
                            @error('chart_account_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div data-bank-rule-coding>
                            <label for="transaction_type" class="block text-xs font-medium text-gray-700 dark:text-gray-300">Or transaction type</label>
                            <select id="transaction_type" name="transaction_type" class="mt-1 block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                                <option value="">None</option>
                                @foreach ($transactionTypes as $typeKey => $typeLabel)
                                    <option value="{{ $typeKey }}" @selected(old('transaction_type', $formRule?->transaction_type) === $typeKey)>{{ $typeLabel }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div data-bank-rule-transfer>
                            <label for="counterpart_bank_account_id" class="block text-xs font-medium text-gray-700 dark:text-gray-300">Other bank account</label>
                            <select id="counterpart_bank_account_id" name="counterpart_bank_account_id" class="mt-1 block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                                <option value="">Choose account…</option>
                                @foreach ($bankAccounts as $bankAccount)
                                    <option value="{{ $bankAccount->id }}" @selected((string) old('counterpart_bank_account_id', $formRule?->counterpart_bank_account_id) === (string) $bankAccount->id)>
                                        {{ $bankAccount->displayLabel() }}
                                    </option>
                                @endforeach
                            </select>
                            @error('counterpart_bank_account_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div>
                            <label for="bank_account_id" class="block text-xs font-medium text-gray-700 dark:text-gray-300">Bank account (optional)</label>
                            <select id="bank_account_id" name="bank_account_id" class="mt-1 block w-full rounded-md border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                                <option value="">All accounts for this entity</option>
                                @foreach ($bankAccounts as $bankAccount)
                                    <option value="{{ $bankAccount->id }}" @selected((string) old('bank_account_id', $formRule?->bank_account_id) === (string) $bankAccount->id)>
                                        {{ $bankAccount->displayLabel() }}
                                    </option>
                                @endforeach
                            </select>
                            @error('bank_account_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                        </div>
                        <div class="flex items-end">
                            <label class="inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                                <input type="hidden" name="is_active" value="0">
                                <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $formRule?->is_active ?? true)) class="rounded border-gray-300 text-indigo-600">
                                Active
                            </label>
                        </div>
                    </div>
                    <p class="text-xs text-gray-500 dark:text-gray-400">Payee and Reference conditions apply only when those columns were imported. Amount uses the statement amount, so a $12.00 fee rule does not match a $1,200.00 payment.</p>
                    <button type="submit" class="inline-flex items-center rounded-md bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-500">
                        {{ $formRule ? 'Update rule' : 'Save rule' }}
                    </button>
                </form>
            @endif

            <div class="overflow-x-auto rounded-2xl border border-gray-200 bg-white shadow-xs dark:border-gray-700 dark:bg-gray-800">
                <table class="min-w-full divide-y divide-gray-200 text-sm dark:divide-gray-700">
                    <thead class="bg-gray-50 dark:bg-gray-900/40">
                        <tr>
                            <th class="px-4 py-2 text-left font-medium text-gray-600 dark:text-gray-300">Order</th>
                            <th class="px-4 py-2 text-left font-medium text-gray-600 dark:text-gray-300">Name</th>
                            <th class="px-4 py-2 text-left font-medium text-gray-600 dark:text-gray-300">Conditions</th>
                            <th class="px-4 py-2 text-left font-medium text-gray-600 dark:text-gray-300">Coding</th>
                            <th class="px-4 py-2 text-left font-medium text-gray-600 dark:text-gray-300">Account</th>
                            <th class="px-4 py-2 text-left font-medium text-gray-600 dark:text-gray-300">Status</th>
                            @if ($canManage)
                                <th class="px-4 py-2"></th>
                            @endif
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                        @forelse ($rules as $rule)
                            <tr>
                                <td class="px-4 py-2 text-gray-700 dark:text-gray-300">
                                    <div class="flex items-center gap-1">
                                        <span>{{ $rule->sort_order }}</span>
                                        @if ($canManage)
                                            <form method="POST" action="{{ route('bank-accounts.rules.move', $rule) }}">
                                                @csrf
                                                <input type="hidden" name="direction" value="up">
                                                <button type="submit" class="text-xs font-semibold text-indigo-700 hover:text-indigo-500">Up</button>
                                            </form>
                                            <form method="POST" action="{{ route('bank-accounts.rules.move', $rule) }}">
                                                @csrf
                                                <input type="hidden" name="direction" value="down">
                                                <button type="submit" class="text-xs font-semibold text-indigo-700 hover:text-indigo-500">Down</button>
                                            </form>
                                        @endif
                                    </div>
                                </td>
                                <td class="px-4 py-2 text-gray-900 dark:text-gray-100">
                                    {{ $rule->name }}
                                    <div class="text-xs text-gray-500">{{ $rule->isTransfer() ? 'Transfer' : 'Spend or receive' }}</div>
                                </td>
                                <td class="px-4 py-2 text-gray-700 dark:text-gray-300">{{ $rule->conditionsSummary() }}</td>
                                <td class="px-4 py-2 text-gray-700 dark:text-gray-300">
                                    @if ($rule->isTransfer())
                                        {{ $rule->counterpartBankAccount?->displayLabel() ?? 'Other account' }}
                                    @elseif ($rule->chartAccount)
                                        {{ $rule->chartAccount->account_code }} — {{ $rule->chartAccount->account_name }}
                                    @elseif ($rule->transaction_type)
                                        {{ $transactionTypes[$rule->transaction_type] ?? $rule->transaction_type }}
                                    @else
                                        —
                                    @endif
                                </td>
                                <td class="px-4 py-2 text-gray-700 dark:text-gray-300">
                                    {{ $rule->bankAccount?->displayLabel() ?? 'All accounts' }}
                                </td>
                                <td class="px-4 py-2">{{ $rule->is_active ? 'Active' : 'Off' }}</td>
                                @if ($canManage)
                                    <td class="px-4 py-2 text-right whitespace-nowrap">
                                        <a href="{{ route('bank-accounts.rules.index', ['business_entity_id' => $selectedEntity->id, 'edit' => $rule->id]) }}" class="text-xs font-semibold text-indigo-700 hover:text-indigo-500">Edit</a>
                                        <form method="POST" action="{{ route('bank-accounts.rules.destroy', $rule) }}" class="inline">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="ml-2 text-xs font-semibold text-red-700 hover:text-red-600">Delete</button>
                                        </form>
                                    </td>
                                @endif
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="px-4 py-6 text-center text-gray-500 dark:text-gray-400">No bank rules for this entity yet.</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        @endif
    </div>
    <script>
        (function () {
            const form = document.querySelector('[data-bank-rule-form]');
            if (!form) {
                return;
            }
            const typeSelect = form.querySelector('[data-bank-rule-type]');
            const sync = function () {
                const isTransfer = typeSelect && typeSelect.value === 'transfer';
                form.querySelectorAll('[data-bank-rule-coding]').forEach(function (el) {
                    el.classList.toggle('hidden', isTransfer);
                });
                form.querySelectorAll('[data-bank-rule-transfer]').forEach(function (el) {
                    el.classList.toggle('hidden', !isTransfer);
                });
            };
            typeSelect?.addEventListener('change', sync);
            sync();
        })();
    </script>
</x-app-layout>
