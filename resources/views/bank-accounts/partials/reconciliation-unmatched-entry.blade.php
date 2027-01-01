@php
    $suggestion = $suggestions[(int) $entry->id] ?? [
        'action' => 'none',
        'confidence' => 'low',
        'reason' => null,
        'transaction_id' => null,
        'transaction_type' => null,
        'chart_account_id' => null,
        'asset_id' => null,
    ];
    $confidence = $suggestion['confidence'] ?? 'low';
    $action = $suggestion['action'] ?? 'none';
    $suggestedType = $suggestion['transaction_type'] ?? null;
    $suggestedTxId = $suggestion['transaction_id'] ?? null;
    $suggestedInvoiceId = $suggestion['invoice_id'] ?? null;
    $suggestedInvoiceNumber = $suggestion['invoice_number'] ?? null;
    $suggestedChartAccountId = $suggestion['chart_account_id'] ?? null;
    $suggestedAllocations = is_array($suggestion['allocations'] ?? null) ? $suggestion['allocations'] : [];
    $suggestedAllocationCount = count($suggestedAllocations);
    $typeLabel = $suggestedType ? ($allTypes[$suggestedType] ?? $suggestedType) : null;
    $balanceAfter = is_array($entry->meta) ? ($entry->meta['balance_after'] ?? null) : null;
    $entryPayee = is_array($entry->meta) ? trim((string) ($entry->meta['payee'] ?? '')) : '';
    $entryReference = is_array($entry->meta) ? trim((string) ($entry->meta['reference'] ?? '')) : '';
    $hasSuggestion = in_array($confidence, ['high', 'medium'], true) && $action !== 'none';
    $suggestedAllocationIds = collect($suggestedAllocations)
        ->pluck('invoice_id')
        ->map(fn ($id) => (int) $id)
        ->filter()
        ->all();
    if ($suggestedAllocationIds === [] && $suggestedInvoiceId) {
        $suggestedAllocationIds = [(int) $suggestedInvoiceId];
    }
    $suggestedAlternates = is_array($suggestion['alternates'] ?? null) ? $suggestion['alternates'] : [];
    $entrySearchText = strtolower(implode(' ', array_filter([
        $entry->description,
        $entryPayee,
        $entryReference,
        $entry->date?->format('d/m/Y'),
        $entry->date?->format('Y-m-d'),
        (string) $entry->amount,
        number_format(abs((float) $entry->amount), 2),
    ], fn ($part) => $part !== null && $part !== '')));
    $cashCodingRow = (bool) ($cashCodingRow ?? false);
    $suggestedCounterpartId = $suggestion['counterpart_bank_account_id'] ?? null;
@endphp
<div
    class="{{ $cashCodingRow ? 'border-b border-gray-100 px-2 py-2 last:border-b-0 dark:border-gray-800' : 'rounded-md border border-gray-200 bg-white p-2.5 dark:border-gray-700 dark:bg-gray-900' }}"
    data-bank-import-entry
    data-entry-id="{{ $entry->id }}"
    data-entry-amount="{{ $entry->amount }}"
    data-entry-date="{{ $entry->date?->format('Y-m-d') }}"
    data-entry-description="{{ strtolower((string) ($entry->description ?? '')) }}"
    data-entry-search="{{ $entrySearchText }}"
    data-has-suggestion="{{ $hasSuggestion ? '1' : '0' }}"
    @if ($cashCodingRow) data-cash-coding-row="1" @endif
>
    <div class="flex items-start gap-2">
        <input
            type="checkbox"
            class="mt-1 rounded border-gray-300 text-indigo-600 focus:ring-indigo-500"
            data-bank-import-select
            @checked($hasSuggestion)
        >
        <div class="min-w-0 flex-1">
            <div class="flex items-start justify-between gap-3">
                <div class="min-w-0">
                    <div class="text-sm font-medium text-gray-900 dark:text-gray-100 truncate">{{ $entry->description ?: '—' }}</div>
                    <div class="text-xs text-gray-500 dark:text-gray-400">
                        {{ $entry->date?->format('d/m/Y') ?? '—' }}
                        @if($entryPayee !== '')
                            · Payee {{ $entryPayee }}
                        @endif
                        @if($entryReference !== '')
                            · Ref {{ $entryReference }}
                        @endif
                        @if($balanceAfter !== null)
                            · Bal ${{ number_format((float) $balanceAfter, 2) }}
                        @endif
                        @if($entry->discuss_with_accountant)
                            · Discuss
                        @endif
                    </div>
                </div>
                <div class="shrink-0 text-sm font-semibold tabular-nums {{ (float) $entry->amount >= 0 ? 'text-green-700 dark:text-green-400' : 'text-red-700 dark:text-red-400' }}">
                    {{ (float) $entry->amount >= 0 ? '+' : '−' }}${{ number_format(abs((float) $entry->amount), 2) }}
                </div>
            </div>

            <div class="mt-2 flex flex-wrap items-center gap-2">
                @if($hasSuggestion && $action === 'match_transaction')
                    <span class="rounded bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-200" data-bank-import-suggestion-label>
                        Match · {{ $typeLabel ?: 'Transaction' }} · TXN-{{ $suggestedTxId }}
                    </span>
                @elseif($hasSuggestion && $action === 'match_invoice')
                    <span class="rounded bg-emerald-50 px-2 py-0.5 text-xs font-medium text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-200" data-bank-import-suggestion-label>
                        @if($suggestedAllocationCount > 1)
                            Match · {{ $suggestedAllocationCount }} invoices
                        @else
                            Match · Invoice · {{ $suggestedInvoiceNumber ?: ('#'.$suggestedInvoiceId) }}
                        @endif
                    </span>
                @elseif($hasSuggestion && $action === 'create_transaction')
                    <span class="rounded bg-sky-50 px-2 py-0.5 text-xs font-medium text-sky-800 dark:bg-sky-950/40 dark:text-sky-200" data-bank-import-suggestion-label>
                        Create · {{ $typeLabel ?: 'Transaction' }} · ${{ number_format(abs((float) $entry->amount), 2) }}
                    </span>
                @else
                    <span class="rounded bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-600 dark:bg-gray-800 dark:text-gray-300" data-bank-import-suggestion-label>
                        No suggestion
                    </span>
                @endif

                @if(in_array($confidence, ['high', 'medium'], true) && $action !== 'none')
                    <span class="rounded px-1.5 py-0.5 text-[10px] font-semibold uppercase tracking-wide {{ $confidence === 'high' ? 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/50 dark:text-emerald-200' : 'bg-amber-100 text-amber-800 dark:bg-amber-900/50 dark:text-amber-200' }}">
                        {{ $confidence }}
                    </span>
                @endif

                @if(!empty($suggestion['reason']))
                    <span class="text-[11px] text-gray-500 dark:text-gray-400">{{ $suggestion['reason'] }}</span>
                @endif

                <button
                    type="button"
                    class="inline-flex items-center rounded-md bg-emerald-600 px-2.5 py-1 text-xs font-semibold text-white hover:bg-emerald-500 {{ $hasSuggestion ? '' : 'hidden' }}"
                    data-bank-import-ok
                >
                    OK
                </button>

                <button
                    type="button"
                    class="text-xs font-medium text-indigo-600 hover:text-indigo-500"
                    data-bank-import-toggle-change
                    aria-expanded="false"
                >
                    Change ▾
                </button>

                @php
                    $entryDocuments = $entry->relationLoaded('documents')
                        ? $entry->documents->filter(fn ($document) => $document->hasFile())
                        : collect();
                    $attachmentEntity = $entryDocuments->first()?->businessEntity
                        ?? ($defaultImportEntityId ?? null ? \App\Models\BusinessEntity::query()->find($defaultImportEntityId) : null);
                @endphp
                <label class="inline-flex cursor-pointer items-center gap-1 rounded-md border border-gray-300 bg-white px-2 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200" title="Attach files">
                    <input type="file" class="sr-only" multiple accept="{{ config('documents.transaction_file_accept') }}" data-bank-import-attach-input>
                    <span aria-hidden="true">📎</span>
                    <span data-bank-import-attach-count>{{ $entryDocuments->count() }}</span>
                    <span class="sr-only">Attach files</span>
                </label>
            </div>

            <div class="mt-2 space-y-1" data-bank-import-attach-list>
                @foreach($entryDocuments as $entryDocument)
                    @php $entryDocumentUrl = $attachmentEntity ? $entryDocument->contentRouteUrl($attachmentEntity) : null; @endphp
                    <div class="flex items-center justify-between gap-2 text-xs" data-bank-import-attach-item data-document-id="{{ $entryDocument->id }}">
                        @if($entryDocumentUrl)
                            <a href="{{ $entryDocumentUrl }}" target="_blank" rel="noopener" class="truncate text-indigo-600 hover:underline">{{ $entryDocument->file_name }}</a>
                        @else
                            <span class="truncate text-gray-700 dark:text-gray-200">{{ $entryDocument->file_name }}</span>
                        @endif
                        <button type="button" class="shrink-0 text-rose-600 hover:underline" data-bank-import-attach-remove>Remove</button>
                    </div>
                @endforeach
            </div>

            <div class="mt-2 grid gap-2 sm:grid-cols-[minmax(0,1fr)_auto]" data-bank-import-note-fields>
                <div>
                    <label class="block text-[11px] font-medium text-gray-600 dark:text-gray-400">Note</label>
                    <input
                        type="text"
                        value="{{ $entry->notes }}"
                        data-bank-import-note
                        placeholder="Note or discuss with accountant"
                        class="mt-0.5 block w-full rounded-md border-gray-300 py-1 text-xs shadow-xs dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                    >
                </div>
                <label class="inline-flex items-end gap-2 pb-1 text-xs text-gray-700 dark:text-gray-300">
                    <input type="checkbox" value="1" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500" data-bank-import-discuss @checked($entry->discuss_with_accountant)>
                    Discuss with accountant
                </label>
            </div>

            @if ($cashCodingRow)
                <div class="mt-2 grid gap-2 sm:grid-cols-2" data-cash-coding-fields>
                    <div>
                        <label class="block text-[11px] font-medium text-gray-700 dark:text-gray-300">Account</label>
                        <x-tom-select
                            data-bank-import-chart-account
                            class="mt-1 block w-full rounded-md border-gray-300 text-xs shadow-xs focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                        >
                            <option value="">— None —</option>
                            @foreach(($chartAccounts ?? collect()) as $chartAccount)
                                @continue(in_array(trim((string) $chartAccount->account_code), $loanChartExcludedCodes, true))
                                <option
                                    value="{{ $chartAccount->id }}"
                                    data-account-code="{{ $chartAccount->account_code }}"
                                    data-account-type="{{ $chartAccount->account_type }}"
                                    data-account-name="{{ $chartAccount->account_name }}"
                                    @selected((int) ($suggestedChartAccountId ?? 0) === (int) $chartAccount->id)
                                >
                                    {{ $chartAccount->account_code }} - {{ $chartAccount->account_name }}
                                </option>
                            @endforeach
                        </x-tom-select>
                        <p
                            class="mt-1.5 hidden text-[11px] leading-snug text-indigo-700 dark:text-indigo-300"
                            data-bank-import-chart-type-preview
                            role="status"
                        ></p>
                    </div>
                    <div class="flex items-end">
                        <label class="inline-flex items-center gap-2 text-xs text-gray-700 dark:text-gray-300">
                            <input type="checkbox" value="1" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500" data-bank-import-save-as-rule>
                            Save as bank rule
                        </label>
                    </div>
                </div>
            @endif

            <div
                class="mt-2 flex flex-wrap gap-1.5 {{ $suggestedAlternates === [] ? 'hidden' : '' }}"
                data-bank-import-alternates
            >
                @foreach($suggestedAlternates as $alternate)
                    @php
                        $altTxId = (int) ($alternate['transaction_id'] ?? 0);
                        $altInvoiceId = (int) ($alternate['invoice_id'] ?? 0);
                        $altInvoice = $altInvoiceId > 0
                            ? $invoiceCandidates->firstWhere('id', $altInvoiceId)
                            : null;
                        $altLabel = $altTxId > 0
                            ? 'TXN-'.$altTxId
                            : ($altInvoice?->invoice_number ?: ($altInvoiceId > 0 ? 'Invoice #'.$altInvoiceId : null));
                    @endphp
                    @if($altLabel)
                        <button
                            type="button"
                            class="rounded-full border border-gray-300 bg-white px-2 py-0.5 text-[11px] font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200"
                            data-bank-import-alternate
                            data-alternate-transaction="{{ $altTxId > 0 ? $altTxId : '' }}"
                            data-alternate-invoice="{{ $altInvoiceId > 0 ? $altInvoiceId : '' }}"
                            data-alternate-invoice-number="{{ $altInvoice?->invoice_number ?? '' }}"
                        >
                            {{ $altLabel }}
                        </button>
                    @endif
                @endforeach
            </div>

            <div class="mt-3 hidden space-y-3" data-bank-import-change>
                <p class="text-[11px] text-gray-500 dark:text-gray-400" data-bank-import-change-hint>
                    Choose one path. Match and create options clear each other when you pick a value.
                </p>

                <div class="rounded-md border border-emerald-200 bg-emerald-50/60 p-2.5 dark:border-emerald-900/50 dark:bg-emerald-950/30" data-bank-import-match-section>
                    <p class="text-[11px] font-semibold uppercase tracking-wide text-emerald-800 dark:text-emerald-200">Match</p>
                    <p class="mt-0.5 text-[11px] text-emerald-700/90 dark:text-emerald-300/90">
                        Link this statement line to something already in the books.
                    </p>
                    <div class="mt-2">
                        <label class="block text-[11px] font-medium text-gray-700 dark:text-gray-300">Find &amp; match</label>
                        <input
                            type="search"
                            data-bank-import-find-match
                            placeholder="Invoice number, tenant, description, or amount…"
                            autocomplete="off"
                            class="mt-1 block w-full rounded-md border-gray-300 text-xs shadow-xs focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                        >
                    </div>
                    <div class="mt-2 grid gap-2 sm:grid-cols-2">
                        <div>
                            <label class="block text-[11px] font-medium text-gray-700 dark:text-gray-300">Match existing</label>
                            <p class="mt-0.5 text-[10px] text-gray-500 dark:text-gray-400" data-bank-import-match-existing-hint>
                                Booked lines waiting for a bank match — not chart of accounts.
                            </p>
                            <x-tom-select
                                data-bank-import-transaction
                                class="mt-1 block w-full rounded-md border-gray-300 text-xs shadow-xs focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                            >
                                <option value="">— None —</option>
                                @forelse($matchCandidates as $candidate)
                                    <option
                                        value="{{ $candidate->id }}"
                                        data-amount="{{ $candidate->amount }}"
                                        data-date="{{ $candidate->date?->format('Y-m-d') }}"
                                        @selected((int) ($suggestedTxId ?? 0) === (int) $candidate->id)
                                    >
                                        {{ $candidate->date?->format('d/m/Y') }} · ${{ number_format((float) $candidate->amount, 2) }}
                                        · {{ \Illuminate\Support\Str::limit($candidate->description ?: 'No description', 40) }}
                                        @if($candidate->businessEntity)
                                            ({{ $candidate->businessEntity->legal_name }})
                                        @endif
                                    </option>
                                @empty
                                    {{-- Options stay empty until unmatched booked transactions exist for this entity. --}}
                                @endforelse
                            </x-tom-select>
                            @if($matchCandidates->isEmpty())
                                <p class="mt-1 text-[10px] text-gray-500 dark:text-gray-400" data-bank-import-match-existing-empty>
                                    No unmatched booked transactions for this entity yet. Use create below, or enter the transaction first.
                                </p>
                            @endif
                        </div>
                        @unless($isLoanActivityImport)
                            <div class="sm:col-span-2">
                                <label class="block text-[11px] font-medium text-gray-700 dark:text-gray-300">Match invoice(s)</label>
                                <p class="mt-0.5 text-[10px] text-gray-500 dark:text-gray-400">
                                    Open invoices / AR — separate from Match existing.
                                </p>
                                <x-tom-select
                                    multiple
                                    data-bank-import-invoice
                                    class="mt-1 block w-full rounded-md border-gray-300 text-xs shadow-xs focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                                >
                                    @foreach($invoiceCandidates as $invoiceCandidate)
                                        @php
                                            $amountDue = $invoiceCandidate->amountDue();
                                        @endphp
                                        <option
                                            value="{{ $invoiceCandidate->id }}"
                                            data-amount="{{ $amountDue }}"
                                            data-amount-due="{{ $amountDue }}"
                                            data-total="{{ $invoiceCandidate->total_amount }}"
                                            data-date="{{ $invoiceCandidate->issue_date?->format('Y-m-d') }}"
                                            data-due-date="{{ $invoiceCandidate->due_date?->format('Y-m-d') }}"
                                            data-lease-id="{{ $invoiceCandidate->lease_id ?? '' }}"
                                            data-customer-name="{{ $invoiceCandidate->customer_name }}"
                                            @selected(in_array((int) $invoiceCandidate->id, $suggestedAllocationIds, true))
                                        >
                                            {{ $invoiceCandidate->invoice_number }}
                                            · due ${{ number_format((float) $amountDue, 2) }}
                                            · {{ \Illuminate\Support\Str::limit($invoiceCandidate->customer_name ?: 'No customer', 30) }}
                                            · {{ $invoiceCandidate->issue_date?->format('d/m/Y') }}
                                        </option>
                                    @endforeach
                                </x-tom-select>
                                <div class="mt-2 hidden space-y-1.5 rounded-md border border-gray-200 p-2 dark:border-gray-700" data-bank-import-invoice-split>
                                    <div class="space-y-1.5" data-bank-import-invoice-split-rows></div>
                                    <div class="flex items-center justify-between gap-2 border-t border-gray-200 pt-1.5 text-[11px] dark:border-gray-700">
                                        <span class="text-gray-600 dark:text-gray-400" data-bank-import-invoice-split-footer>Allocated $0.00 / credit $0.00</span>
                                        <span class="font-medium text-red-600 dark:text-red-400 hidden" data-bank-import-invoice-split-error></span>
                                    </div>
                                </div>
                            </div>
                        @endunless
                    </div>
                </div>

                <div class="rounded-md border border-sky-200 bg-sky-50/60 p-2.5 dark:border-sky-900/50 dark:bg-sky-950/30" data-bank-import-create-section>
                    <p class="text-[11px] font-semibold uppercase tracking-wide text-sky-800 dark:text-sky-200">Create new</p>
                    <p class="mt-0.5 text-[11px] text-sky-700/90 dark:text-sky-300/90">
                        Book a new transaction from this statement line (not a match to an existing one).
                    </p>
                    <div class="mt-2 grid gap-2 sm:grid-cols-2">
                        <div>
                            <label class="block text-[11px] font-medium text-gray-700 dark:text-gray-300">Or create as type</label>
                            <p class="mt-0.5 text-[10px] text-gray-500 dark:text-gray-400">
                                @if($isLoanActivityImport)
                                    Asset Purchase adds the charge to the property and this loan.
                                @else
                                    e.g. Internal Transfer, Rent, Rates — uses the standard type map.
                                @endif
                            </p>
                            <x-tom-select
                                data-bank-import-create-type
                                class="mt-1 block w-full rounded-md border-gray-300 text-xs shadow-xs focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                            >
                                <option value="">— None —</option>
                                @foreach($transactionTypeGroups as $groupLabel => $types)
                                    <optgroup label="{{ $groupLabel }}">
                                        @foreach($types as $typeKey => $typeLabelOption)
                                            <option value="{{ $typeKey }}" @selected($suggestedType === $typeKey && $action === 'create_transaction')>
                                                {{ $typeLabelOption }}
                                            </option>
                                        @endforeach
                                    </optgroup>
                                @endforeach
                            </x-tom-select>
                        </div>
                        @unless ($cashCodingRow)
                            <div class="sm:col-span-2">
                                <label class="block text-[11px] font-medium text-gray-700 dark:text-gray-300">Or create from chart account</label>
                                <p class="mt-0.5 text-[10px] text-gray-500 dark:text-gray-400" data-bank-import-chart-account-hint>
                                    @if($isLoanActivityImport)
                                        Same chart as cash accounts, except Bank/Cash and this loan. The other side of the journal is the loan (4000).
                                    @else
                                        Active GL accounts — the type that will be created is shown below (e.g. 2500 → Director Loan).
                                    @endif
                                </p>
                                <x-tom-select
                                    data-bank-import-chart-account
                                    class="mt-1 block w-full rounded-md border-gray-300 text-xs shadow-xs focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                                >
                                    <option value="">— None —</option>
                                    @foreach(($chartAccounts ?? collect()) as $chartAccount)
                                        @continue(in_array(trim((string) $chartAccount->account_code), $loanChartExcludedCodes, true))
                                        <option
                                            value="{{ $chartAccount->id }}"
                                            data-account-code="{{ $chartAccount->account_code }}"
                                            data-account-type="{{ $chartAccount->account_type }}"
                                            data-account-name="{{ $chartAccount->account_name }}"
                                            @selected((int) ($suggestedChartAccountId ?? 0) === (int) $chartAccount->id)
                                        >
                                            {{ $chartAccount->account_code }} - {{ $chartAccount->account_name }}
                                        </option>
                                    @endforeach
                                </x-tom-select>
                                <p
                                    class="mt-1.5 hidden text-[11px] leading-snug text-indigo-700 dark:text-indigo-300"
                                    data-bank-import-chart-type-preview
                                    role="status"
                                ></p>
                            </div>
                        @endunless
                    </div>
                </div>

                <div class="rounded-md border border-gray-200 dark:border-gray-700 p-2.5" data-bank-import-markers-section>
                    <p class="text-[11px] font-medium text-gray-600 dark:text-gray-400 mb-2">Create markers</p>
                    <div class="grid gap-2 sm:grid-cols-2">
                        <label class="inline-flex items-center gap-2 text-xs text-gray-700 dark:text-gray-300">
                            <input type="checkbox" value="1" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500" data-bank-import-subject-to-bas>
                            Subject to BAS
                        </label>
                        <label class="inline-flex items-center gap-2 text-xs text-gray-700 dark:text-gray-300">
                            <input type="checkbox" value="1" class="rounded border-gray-300 text-indigo-600 focus:ring-indigo-500" data-bank-import-is-flagged>
                            Flagged
                        </label>
                    </div>
                    <div class="mt-2">
                        <label class="block text-[11px] font-medium text-gray-600 dark:text-gray-400">Comments</label>
                        <input type="text" class="mt-1 block w-full rounded-md border-gray-300 text-xs shadow-xs focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100" data-bank-import-comments placeholder="Optional marker notes">
                    </div>
                </div>
            </div>

            <input type="hidden" data-bank-import-suggested-action value="{{ $action }}">
            <input type="hidden" data-bank-import-suggested-transaction value="{{ $suggestedTxId ?? '' }}">
            <input type="hidden" data-bank-import-suggested-invoice value="{{ $suggestedInvoiceId ?? '' }}">
            <input type="hidden" data-bank-import-suggested-allocations value="{{ json_encode($suggestedAllocations) }}">
            <input type="hidden" data-bank-import-suggested-type value="{{ $suggestedType ?? '' }}">
            <input type="hidden" data-bank-import-suggested-chart-account value="{{ $suggestedChartAccountId ?? '' }}">
            <input type="hidden" data-bank-import-suggested-asset value="{{ $suggestion['asset_id'] ?? '' }}">
            <input type="hidden" data-bank-import-suggested-counterpart value="{{ $suggestedCounterpartId ?? '' }}">
            <input type="hidden" data-bank-import-suggested-alternates value="{{ json_encode($suggestedAlternates) }}">
        </div>
    </div>
</div>
