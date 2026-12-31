@php
    $suggestions = $suggestions ?? [];
    $isLoanActivityImport = (bool) ($isLoanActivityImport ?? $bankAccount->isLoanLedgerAccount());
    $loanChartExcludedCodes = $isLoanActivityImport
        ? \App\Models\ChartOfAccount::loanStatementExcludedCodes()
        : [];
    $transactionTypeGroups = $transactionTypeGroups
        ?? ($isLoanActivityImport
            ? \App\Models\Transaction::loanActivityTypeSelectGroups()
            : \App\Models\Transaction::typeSelectGroupsForBankAccount($bankAccount));
    $allTypes = \App\Models\Transaction::allTypes();
    $pendingCountLabel = $isLoanActivityImport ? 'to apply' : 'unmatched';
    $matchedEntryCount = (int) ($matchedEntryCount ?? 0);
    $isOffsetCashAccount = $bankAccount->isOffsetCashAccount();
    $invoiceCandidates = $invoiceCandidates ?? collect();
    $matchCandidates = $matchCandidates ?? collect();
    $unmatchedLinesFocus = (bool) ($unmatchedLinesFocus ?? false);
    $unmatchedFullPageUrl = $unmatchedFullPageUrl ?? null;
    $unmatchedCompactPageUrl = $unmatchedCompactPageUrl ?? null;
@endphp

@once
    @push('styles')
        <style>
            html.bank-import-unmatched-maximized-open::before {
                content: '';
                position: fixed;
                inset: 0;
                z-index: 60;
                background: rgb(15 23 42 / 0.45);
            }

            [data-bank-import-unmatched-section][data-maximized='1'] {
                position: fixed;
                inset: 1rem;
                z-index: 70;
                display: flex;
                max-height: calc(100vh - 2rem);
                flex-direction: column;
                overflow: hidden;
                border-radius: 0.75rem;
                border-width: 1px;
                border-color: rgb(253 230 138);
                background-color: rgb(255 251 235 / 0.98);
                padding: 1rem;
                box-shadow: 0 25px 50px -12px rgb(0 0 0 / 0.25);
            }

            .dark [data-bank-import-unmatched-section][data-maximized='1'] {
                border-color: rgb(120 53 15 / 0.5);
                background-color: rgb(69 26 3 / 0.98);
            }

            [data-bank-import-unmatched-section][data-maximized='1'] [data-bank-import-unmatched-body] {
                display: flex;
                min-height: 0;
                flex: 1 1 auto;
                flex-direction: column;
            }

            [data-bank-import-unmatched-section][data-maximized='1'] [data-bank-import-entries] {
                max-height: none !important;
                flex: 1 1 auto;
                overflow-y: auto;
            }
        </style>
    @endpush
@endonce

<div
    class="rounded-lg border border-amber-200 bg-amber-50/70 p-4 dark:border-amber-900/50 dark:bg-amber-950/20"
    data-bank-import-panel
    data-reconciliation-panel
    data-loan-activity="{{ $isLoanActivityImport ? '1' : '0' }}"
    data-loan-chart-excluded-codes="{{ implode(',', $loanChartExcludedCodes) }}"
    @if ($isOffsetCashAccount) data-offset-cash-account="1" @endif
>
    <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
        <div>
            @if($isLoanActivityImport)
                <h3 class="text-sm font-semibold text-gray-900 dark:text-gray-100">Update loan activity</h3>
                <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">
                    This is the loan ledger, not cash reconciliation. Pending lines are counted as <span class="font-medium">to apply</span> (not operating “unmatched”).
                </p>
                <ul class="mt-2 list-disc space-y-1 pl-4 text-xs text-gray-600 dark:text-gray-400" data-loan-activity-guidance>
                    <li>Or create as type stays Loan Interest, Loan Fees, Loan Repayment, Asset Purchase, and Director Loan In/Out.</li>
                    <li>Or create from chart account lists the same accounts as a cash account. The other side is this loan (4000), not Bank/Cash. Bank/Cash (1100) and the loan account itself are left off that list.</li>
                    <li>Asset Purchase adds the charge to the property and to this loan. Interest, fees, and other chart-account charges capitalise to the loan. Loan Repayment on this ledger does not post cash — also book the offset/general side as an Internal transfer to the loan. Match invoice stays on cash/offset accounts.</li>
                </ul>
            @else
                <h3 class="text-sm font-semibold text-gray-900 dark:text-gray-100">Reconcile statement</h3>
                <p class="mt-1 text-xs text-gray-600 dark:text-gray-400">
                    @if ($unmatchedLinesFocus)
                        Select OK on a line to accept its suggestion, or tick lines and select Accept selected. Simple create lines can be coded in Cash coding. Nothing posts until you accept.
                    @else
                        Upload a CSV or Excel (.xlsx), confirm Date / Description / Amount columns (auto-detected; drag to remap), then accept selected rows. Nothing posts until you accept.
                    @endif
                    @if ($isOffsetCashAccount)
                        This is the offset (cash) account — book interest, fees, and repayments on the linked loan account; money moved to or from the loan is Internal transfer.
                    @endif
                </p>
            @endif
        </div>
        <div class="flex flex-col items-start gap-1 sm:items-end">
            <span class="text-xs font-medium text-amber-800 dark:text-amber-200" data-bank-import-unmatched-count>
                {{ $unmatchedEntries->count() }} {{ $pendingCountLabel }}
            </span>
            @unless($isLoanActivityImport)
                <a href="{{ route('bank-accounts.rules.index') }}" class="text-xs font-medium text-indigo-700 hover:text-indigo-500 dark:text-indigo-300">
                    Bank rules
                </a>
            @endunless
        </div>
    </div>

    @php
        $unmatchedLoanRepayments = $unmatchedLoanRepayments ?? ['count' => 0, 'total' => 0.0];
    @endphp
    @if($isLoanActivityImport && (int) ($unmatchedLoanRepayments['count'] ?? 0) > 0)
        <div
            class="mt-3 rounded-lg border border-rose-200 bg-rose-50 px-3 py-2.5 text-xs text-rose-900 dark:border-rose-900/60 dark:bg-rose-950/40 dark:text-rose-100"
            role="status"
            data-unmatched-loan-repayments-banner
        >
            <p class="font-medium">
                {{ trans_choice('{0} No unmatched loan repayments|{1} :count loan repayment has no matching cash transfer|[2,*] :count loan repayments have no matching cash transfer', (int) $unmatchedLoanRepayments['count'], ['count' => (int) $unmatchedLoanRepayments['count']]) }}
                ({{ number_format((float) $unmatchedLoanRepayments['total'], 2) }} principal).
            </p>
            <p class="mt-1 text-rose-800 dark:text-rose-200">
                Loan-ledger repayments do not move cash or 4000 by themselves. Book the offset/general account as an Internal transfer to this loan so both sides are recorded.
            </p>
        </div>
    @endif

    <div
        data-bank-import-errors
        class="mt-4 hidden rounded-md border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-800 dark:bg-red-950/40 dark:text-red-300"
    ></div>

    @if($importEntities->count() > 1)
        <div class="mt-4">
            <label for="bank_import_entity_id" class="block text-xs font-medium text-gray-700 dark:text-gray-300">
                Booking entity <span class="text-red-500">*</span>
            </label>
            <x-tom-select
                id="bank_import_entity_id"
                name="business_entity_id"
                data-bank-import-entity
                required
                class="mt-1 block w-full rounded-md border-gray-300 text-sm shadow-xs focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100"
            >
                <option value="">Select entity…</option>
                @foreach($importEntities as $entity)
                    <option value="{{ $entity->id }}" @selected((int) ($defaultImportEntityId ?? 0) === (int) $entity->id)>
                        {{ $entity->legal_name }}
                    </option>
                @endforeach
            </x-tom-select>
        </div>
    @elseif($importEntities->count() === 1)
        <input type="hidden" name="business_entity_id" data-bank-import-entity value="{{ $importEntities->first()->id }}">
    @endif

    @if (! $unmatchedLinesFocus)
    <form class="mt-4 space-y-3" data-bank-import-upload-form enctype="multipart/form-data">
        <div class="grid gap-3 sm:grid-cols-2">
            <div class="sm:col-span-2">
                <label for="bank_import_statement_file" class="block text-xs font-medium text-gray-700 dark:text-gray-300">
                    Statement file <span class="text-red-500">*</span>
                </label>
                <input
                    type="file"
                    id="bank_import_statement_file"
                    name="statement_file"
                    accept=".csv,.txt,.xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet,text/csv,text/plain"
                    required
                    class="mt-1 block w-full text-sm text-gray-700 file:mr-3 file:rounded-md file:border-0 file:bg-indigo-50 file:px-3 file:py-2 file:text-sm file:font-medium file:text-indigo-700 hover:file:bg-indigo-100 dark:text-gray-300 dark:file:bg-indigo-950/50 dark:file:text-indigo-300"
                >
                <p class="mt-1 text-[11px] text-gray-500 dark:text-gray-400">CSV, TXT, or Excel (.xlsx). Legacy .xls — re-save as .xlsx or CSV.</p>            </div>
        </div>

        <div class="flex flex-wrap items-center justify-end gap-2">
            <button
                type="button"
                data-bank-import-clear-unmatched
                class="inline-flex items-center rounded-md border border-red-300 bg-white px-4 py-2 text-sm font-semibold text-red-700 hover:bg-red-50 disabled:cursor-not-allowed disabled:opacity-60 dark:border-red-800 dark:bg-red-950/40 dark:text-red-300 dark:hover:bg-red-900/40"
                @disabled($unmatchedEntries->isEmpty())
            >
                Clear unmatched
            </button>
            <button
                type="button"
                data-bank-import-clear-matched
                class="inline-flex items-center rounded-md border border-red-300 bg-white px-4 py-2 text-sm font-semibold text-red-700 hover:bg-red-50 disabled:cursor-not-allowed disabled:opacity-60 dark:border-red-800 dark:bg-red-950/40 dark:text-red-300 dark:hover:bg-red-900/40"
                @disabled($matchedEntryCount === 0)
            >
                Clear matched
            </button>
            <button
                type="submit"
                data-bank-import-upload-submit
                class="inline-flex items-center rounded-md bg-amber-700 px-4 py-2 text-sm font-semibold text-white hover:bg-amber-600 disabled:opacity-60"
            >
                Upload &amp; preview
            </button>
        </div>
    </form>

    <div
        data-bank-import-mapping-preview
        class="mt-4 hidden space-y-4 rounded-xl border border-indigo-200 bg-white p-4 shadow-xs dark:border-indigo-900/50 dark:bg-gray-900/50"
    >
        <div class="flex flex-col gap-2 sm:flex-row sm:items-start sm:justify-between">
            <div>
                <h4 class="text-sm font-semibold text-gray-900 dark:text-gray-100">Step 2 — Match columns</h4>
                <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                    We try to auto-match Date / Description / Amount from common bank headers.
                    Adjust only if a field looks wrong — click a file column, then a target, or use the dropdown.
                </p>
                <p class="mt-1 text-xs text-gray-500 dark:text-gray-400" data-bank-import-preview-meta></p>
            </div>
            <button
                type="button"
                data-bank-import-cancel-preview
                class="shrink-0 rounded-md border border-gray-300 px-2.5 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:text-gray-300 dark:hover:bg-gray-800"
            >
                Cancel preview
            </button>
        </div>

        <div
            data-bank-import-automap-banner
            class="hidden rounded-lg border px-3 py-2 text-xs"
            role="status"
        ></div>

        <div class="rounded-lg border border-gray-200 bg-gray-50 p-3 dark:border-gray-700 dark:bg-gray-800/40">
            <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                <p class="text-[11px] font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Your file columns</p>
                <p class="text-[11px] text-indigo-700 dark:text-indigo-300" data-bank-import-pick-hint>Click a column, then click a target field</p>
            </div>
            <div class="flex flex-wrap gap-2" data-bank-import-source-columns></div>
        </div>

        <div>
            <p class="mb-2 text-[11px] font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Import as (required fields first)</p>
            <div class="grid gap-3 sm:grid-cols-3" data-bank-import-mapping-targets>
                @php
                    $mappingTargets = [
                        'date' => ['label' => 'Date', 'help' => 'Transaction / value date', 'required' => true],
                        'description' => ['label' => 'Description', 'help' => 'Narration / particulars', 'required' => true],
                        'amount' => ['label' => 'Amount', 'help' => 'Or use Debit/Credit below', 'required' => true],
                        'debit' => ['label' => 'Debit', 'help' => 'Optional', 'required' => false],
                        'credit' => ['label' => 'Credit', 'help' => 'Optional', 'required' => false],
                        'payee' => ['label' => 'Payee', 'help' => 'Optional', 'required' => false],
                        'reference' => ['label' => 'Reference', 'help' => 'Optional', 'required' => false],
                        'balance' => ['label' => 'Balance', 'help' => 'Optional', 'required' => false],
                    ];
                @endphp
                @foreach ($mappingTargets as $field => $target)
                    <button
                        type="button"
                        data-bank-import-drop-target="{{ $field }}"
                        data-required="{{ $target['required'] ? '1' : '0' }}"
                        class="group rounded-lg border-2 border-dashed border-gray-300 bg-white p-3 text-left transition hover:border-indigo-400 hover:bg-indigo-50/40 focus:outline-none focus:ring-2 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-900 dark:hover:border-indigo-500 dark:hover:bg-indigo-950/30 {{ $target['required'] ? 'sm:min-h-[7.5rem]' : '' }}"
                    >
                        <div class="flex items-start justify-between gap-2">
                            <div>
                                <span class="text-xs font-semibold text-gray-900 dark:text-gray-100">
                                    {{ $target['label'] }}
                                    @if($target['required'])
                                        <span class="text-red-500">*</span>
                                    @endif
                                </span>
                                <p class="text-[10px] text-gray-500 dark:text-gray-400">{{ $target['help'] }}</p>
                            </div>
                            <span
                                data-bank-import-map-status
                                class="rounded-full px-1.5 py-0.5 text-[10px] font-medium bg-amber-100 text-amber-800 dark:bg-amber-950/50 dark:text-amber-200"
                            >{{ $target['required'] ? 'Needed' : 'Optional' }}</span>
                        </div>
                        <select
                            data-bank-import-map-field="{{ $field }}"
                            class="mt-2 block w-full rounded-md border-gray-300 text-xs shadow-xs focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                            onclick="event.stopPropagation()"
                        >
                            <option value="">— Choose column —</option>
                        </select>
                        <p class="mt-1.5 min-h-[2.25rem] text-[10px] leading-snug text-gray-500 dark:text-gray-400" data-bank-import-sample-values>
                            Sample values appear here
                        </p>
                    </button>
                @endforeach
            </div>
        </div>

        <div>
            <div class="mb-2 flex flex-wrap items-center justify-between gap-2">
                <p class="text-[11px] font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Preview as it will import</p>
                <p class="text-[11px] text-gray-500 dark:text-gray-400">Columns reorder when you change mapping</p>
            </div>
            <div class="overflow-x-auto rounded-lg border border-gray-200 dark:border-gray-700">
                <table class="min-w-full divide-y divide-gray-200 text-xs dark:divide-gray-700">
                    <thead class="bg-indigo-50 dark:bg-indigo-950/40" data-bank-import-preview-thead></thead>
                    <tbody class="divide-y divide-gray-100 bg-white dark:divide-gray-800 dark:bg-gray-900" data-bank-import-preview-tbody></tbody>
                </table>
            </div>
        </div>

        <div class="flex flex-wrap items-center justify-between gap-2 border-t border-gray-100 pt-3 dark:border-gray-800">
            <p class="text-xs text-gray-500 dark:text-gray-400" data-bank-import-mapping-ready-hint>
                Map Date, Description, and Amount (or Debit/Credit) to continue.
            </p>
            <button
                type="button"
                data-bank-import-confirm-mapping
                class="inline-flex items-center rounded-md bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-500 disabled:cursor-not-allowed disabled:opacity-50"
            >
                Confirm import
            </button>
        </div>
    </div>
    @endif

    <div
        class="@if($unmatchedLinesFocus) mt-0 @else mt-5 border-t border-amber-200/80 pt-4 dark:border-amber-900/40 @endif"
        data-bank-import-unmatched-section
        data-unmatched-focus="{{ $unmatchedLinesFocus ? '1' : '0' }}"
        data-collapsed="0"
        data-maximized="{{ $unmatchedLinesFocus ? '0' : '0' }}"
    >
        <div class="flex flex-col gap-2 lg:flex-row lg:items-center lg:justify-between">
            <h4 class="text-xs font-semibold uppercase tracking-wide text-gray-700 dark:text-gray-300">Unmatched lines</h4>
            <div class="flex flex-wrap items-center gap-2">
                @if ($unmatchedLinesFocus && $unmatchedCompactPageUrl)
                    <a
                        href="{{ $unmatchedCompactPageUrl }}"
                        class="inline-flex items-center rounded-md border border-gray-300 bg-white px-2.5 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200"
                    >
                        Exit full page
                    </a>
                @elseif (! $unmatchedLinesFocus)
                    <button
                        type="button"
                        data-bank-import-unmatched-minimize
                        class="inline-flex items-center rounded-md border border-gray-300 bg-white px-2.5 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200"
                        aria-expanded="true"
                    >
                        Minimize
                    </button>
                    <button
                        type="button"
                        data-bank-import-unmatched-maximize
                        class="inline-flex items-center rounded-md border border-gray-300 bg-white px-2.5 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200"
                    >
                        Maximize
                    </button>
                    @if ($unmatchedFullPageUrl)
                        <a
                            href="{{ $unmatchedFullPageUrl }}"
                            class="inline-flex items-center rounded-md border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-xs font-medium text-indigo-800 hover:bg-indigo-100 dark:border-indigo-800 dark:bg-indigo-950/40 dark:text-indigo-200"
                        >
                            Full page
                        </a>
                    @endif
                @endif
                <span class="hidden h-5 w-px bg-gray-300 dark:bg-gray-600 sm:inline" aria-hidden="true"></span>
                <button type="button" data-bank-import-select-all class="rounded-md border border-gray-300 bg-white px-2.5 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
                    Select all
                </button>
                <button type="button" data-bank-import-deselect-all class="rounded-md border border-gray-300 bg-white px-2.5 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
                    Deselect all
                </button>
                <button type="button" data-bank-import-select-suggestions class="rounded-md border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-xs font-medium text-indigo-800 hover:bg-indigo-100 dark:border-indigo-800 dark:bg-indigo-950/40 dark:text-indigo-200">
                    Select suggestions
                </button>
                <button
                    type="button"
                    data-bank-import-remove-selected
                    class="inline-flex items-center justify-center rounded-md border border-red-300 bg-white px-3 py-1.5 text-xs font-semibold text-red-700 hover:bg-red-50 disabled:cursor-not-allowed disabled:opacity-60 dark:border-red-800 dark:bg-red-950/40 dark:text-red-300 dark:hover:bg-red-900/40"
                    @disabled($unmatchedEntries->isEmpty())
                >
                    Remove selected
                </button>
                <button
                    type="button"
                    data-bank-import-accept-selected
                    class="inline-flex items-center justify-center rounded-md bg-indigo-600 px-3 py-1.5 text-xs font-semibold text-white hover:bg-indigo-500 disabled:opacity-60"
                    @disabled($unmatchedEntries->isEmpty())
                >
                    Accept selected
                </button>
            </div>
        </div>

        <div data-bank-import-unmatched-body>
        <div class="mt-3 space-y-2" data-bank-import-unmatched-filters>
            <div class="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                <div class="relative min-w-0 flex-1 sm:max-w-md">
                    <label class="sr-only" for="bank_import_unmatched_search_{{ $bankAccount->id }}">Search unmatched lines</label>
                    <input
                        type="search"
                        id="bank_import_unmatched_search_{{ $bankAccount->id }}"
                        data-bank-import-unmatched-search
                        placeholder="Search description, date, or amount…"
                        autocomplete="off"
                        class="block w-full rounded-md border-gray-300 py-1.5 pl-3 pr-8 text-sm shadow-xs focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100"
                    >
                </div>
                <p class="hidden text-xs text-gray-500 dark:text-gray-400 sm:text-right" data-bank-import-unmatched-search-empty>
                    No lines match your search.
                </p>
            </div>
            <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-5">
                <div>
                    <label class="block text-[11px] font-medium text-gray-600 dark:text-gray-400" for="bank_import_unmatched_date_from_{{ $bankAccount->id }}">From</label>
                    <input type="date" id="bank_import_unmatched_date_from_{{ $bankAccount->id }}" data-bank-import-unmatched-date-from class="mt-0.5 block w-full rounded-md border-gray-300 py-1 text-xs shadow-xs dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                </div>
                <div>
                    <label class="block text-[11px] font-medium text-gray-600 dark:text-gray-400" for="bank_import_unmatched_date_to_{{ $bankAccount->id }}">To</label>
                    <input type="date" id="bank_import_unmatched_date_to_{{ $bankAccount->id }}" data-bank-import-unmatched-date-to class="mt-0.5 block w-full rounded-md border-gray-300 py-1 text-xs shadow-xs dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                </div>
                <div>
                    <label class="block text-[11px] font-medium text-gray-600 dark:text-gray-400" for="bank_import_unmatched_amount_{{ $bankAccount->id }}">Amount</label>
                    <input type="number" step="0.01" min="0" id="bank_import_unmatched_amount_{{ $bankAccount->id }}" data-bank-import-unmatched-amount placeholder="Any" class="mt-0.5 block w-full rounded-md border-gray-300 py-1 text-xs shadow-xs dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                </div>
                <div>
                    <label class="block text-[11px] font-medium text-gray-600 dark:text-gray-400" for="bank_import_unmatched_direction_{{ $bankAccount->id }}">Money</label>
                    <select id="bank_import_unmatched_direction_{{ $bankAccount->id }}" data-bank-import-unmatched-direction class="mt-0.5 block w-full rounded-md border-gray-300 py-1 text-xs shadow-xs dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                        <option value="">In and out</option>
                        <option value="in">Money in</option>
                        <option value="out">Money out</option>
                    </select>
                </div>
                <div class="flex items-end">
                    <button type="button" data-bank-import-unmatched-filter-clear class="rounded-md border border-gray-300 bg-white px-2.5 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200">
                        Clear filters
                    </button>
                </div>
            </div>
        </div>
        <div
            @class([
                'mt-3 space-y-3 overflow-y-auto',
                'min-h-[calc(100vh-14rem)] max-h-[calc(100vh-14rem)]' => $unmatchedLinesFocus,
                'max-h-[28rem]' => ! $unmatchedLinesFocus,
            ])
            data-bank-import-entries
        >
            @php
                $cashCodingEnabled = ! $isLoanActivityImport;
                $cashCodingEntries = collect();
                $matchLineEntries = collect();
                foreach ($unmatchedEntries as $partitionEntry) {
                    $partitionSuggestion = $suggestions[(int) $partitionEntry->id] ?? [];
                    $partitionAction = $partitionSuggestion['action'] ?? 'none';
                    $partitionType = $partitionSuggestion['transaction_type'] ?? null;
                    $partitionDescription = strtolower((string) ($partitionEntry->description ?? ''));
                    $isRentReceipt = (float) $partitionEntry->amount > 0 && (
                        $partitionType === 'rental_income'
                        || preg_match('/rent received|rental income|\brent\b/', $partitionDescription) === 1
                    );
                    $isCashCodingLine = $cashCodingEnabled
                        && ! in_array($partitionAction, ['match_transaction', 'match_invoice'], true)
                        && $partitionType !== \App\Models\Transaction::TYPE_INTERNAL_TRANSFER
                        && ! $isRentReceipt;

                    if ($isCashCodingLine) {
                        $cashCodingEntries->push($partitionEntry);
                    } else {
                        $matchLineEntries->push($partitionEntry);
                    }
                }
            @endphp
            @if($unmatchedEntries->isEmpty())
                <p class="text-sm text-gray-500 dark:text-gray-400 text-center py-4" data-bank-import-empty>
                    @if($isLoanActivityImport)
                        No loan activity lines waiting. Upload the loan CSV to apply interest, fees, and repayments.
                    @else
                        No unmatched statement lines. Upload a CSV/Excel file to begin.
                    @endif
                </p>
            @else
                @if($matchLineEntries->isNotEmpty())
                    <div class="space-y-3" data-bank-import-match-lines>
                        @foreach($matchLineEntries as $entry)
                            @include('bank-accounts.partials.reconciliation-unmatched-entry', [
                                'entry' => $entry,
                                'cashCodingRow' => false,
                            ])
                        @endforeach
                    </div>
                @endif
                @if($cashCodingEnabled && $cashCodingEntries->isNotEmpty())
                    <div class="space-y-3 {{ $matchLineEntries->isNotEmpty() ? 'mt-4' : '' }}" data-cash-coding-grid>
                        <div class="flex flex-col gap-2 lg:flex-row lg:items-end lg:justify-between">
                            <div>
                                <h5 class="text-xs font-semibold uppercase tracking-wide text-gray-700 dark:text-gray-300">Cash coding</h5>
                                <p class="mt-0.5 text-[11px] text-gray-500 dark:text-gray-400">
                                    Spreadsheet of simple lines that only need an account. Sort, apply one account to the ticked rows, then OK or Accept selected. Prefills come from a bank rule or the last coding. Rent receipts stay on Match invoice(s). Nothing posts until you accept.
                                </p>
                            </div>
                            <div class="flex flex-wrap items-end gap-2">
                                <div>
                                    <label class="block text-[11px] font-medium text-gray-600 dark:text-gray-400">Sort</label>
                                    <select data-cash-coding-sort class="mt-0.5 rounded-md border-gray-300 py-1 text-xs shadow-xs dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                                        <option value="date">Date</option>
                                        <option value="description">Description</option>
                                        <option value="amount">Amount</option>
                                    </select>
                                </div>
                                <div class="min-w-[12rem]">
                                    <label class="block text-[11px] font-medium text-gray-600 dark:text-gray-400">Bulk account</label>
                                    <select data-cash-coding-bulk-account class="mt-0.5 block w-full rounded-md border-gray-300 py-1 text-xs shadow-xs dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100">
                                        <option value="">Choose account…</option>
                                        @foreach(($chartAccounts ?? collect()) as $chartAccount)
                                            @continue(in_array(trim((string) $chartAccount->account_code), $loanChartExcludedCodes, true))
                                            <option value="{{ $chartAccount->id }}">{{ $chartAccount->account_code }} - {{ $chartAccount->account_name }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <button type="button" data-cash-coding-bulk-apply class="rounded-md border border-indigo-200 bg-indigo-50 px-2.5 py-1 text-xs font-medium text-indigo-800 hover:bg-indigo-100 dark:border-indigo-800 dark:bg-indigo-950/40 dark:text-indigo-200">
                                    Apply to selected
                                </button>
                            </div>
                        </div>
                        <div class="overflow-hidden rounded-md border border-gray-200 dark:border-gray-700" data-cash-coding-rows>
                            <div class="hidden grid-cols-[1.5rem_5.5rem_minmax(0,1.4fr)_6.5rem_minmax(10rem,1fr)_auto] gap-2 bg-gray-50 px-2 py-1.5 text-[10px] font-semibold uppercase tracking-wide text-gray-500 sm:grid dark:bg-gray-800/80">
                                <span></span>
                                <span>Date</span>
                                <span>Description</span>
                                <span class="text-right">Amount</span>
                                <span>Account</span>
                                <span></span>
                            </div>
                            @foreach($cashCodingEntries as $entry)
                                @include('bank-accounts.partials.reconciliation-unmatched-entry', [
                                    'entry' => $entry,
                                    'cashCodingRow' => true,
                                ])
                            @endforeach
                        </div>
                    </div>
                @endif
            @endif
            <p class="hidden text-sm text-gray-500 dark:text-gray-400 text-center py-4" data-bank-import-unmatched-search-empty-list>
                No lines match your search.
            </p>
        </div>
        </div>
    </div>
</div>
