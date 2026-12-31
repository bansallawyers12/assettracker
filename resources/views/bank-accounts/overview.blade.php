<x-app-layout :skip-workspace-panels="true">
    <div class="w-full px-4 sm:px-6 lg:px-8 py-8 space-y-6">
        <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <h1 class="text-3xl font-bold text-gray-900 dark:text-gray-100">Bank overview</h1>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                    Statement vs books for every account. Open Reconcile when lines are still unmatched.
                    A warning appears when the latest bank entry is more than 3 months old.
                    Choose one entity in the top bar to see that entity’s accounts. Person-held accounts stay under All entities.
                </p>
            </div>
            <a
                href="{{ route('bank-accounts.index') }}"
                class="inline-flex shrink-0 items-center justify-center whitespace-nowrap rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
            >
                Bank accounts list
            </a>
        </div>

        <form
            method="GET"
            action="{{ route('bank-accounts.overview') }}"
            class="flex flex-col gap-3 rounded-2xl border border-gray-200 bg-white p-4 shadow-xs sm:flex-row sm:items-end dark:border-gray-700 dark:bg-gray-800"
            data-bank-overview-holder-filter
        >
            <div class="min-w-0 flex-1">
                <label for="holder" class="block text-xs font-medium text-gray-700 dark:text-gray-300">View holder</label>
                <select
                    id="holder"
                    name="holder"
                    class="mt-1 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100"
                    onchange="this.form.submit()"
                >
                    <option value="" @selected($selectedHolder === '')>All holders</option>
                    @foreach ($holderOptions as $holderOption)
                        <option value="{{ $holderOption['key'] }}" @selected($selectedHolder === $holderOption['key'])>
                            {{ $holderOption['label'] }} · {{ $holderOption['type'] }}
                        </option>
                    @endforeach
                </select>
            </div>
            <button
                type="submit"
                class="inline-flex items-center justify-center rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white hover:bg-indigo-500"
            >
                Apply
            </button>
        </form>

        @if ($needsAttention !== [])
            <div class="rounded-2xl border border-amber-200 bg-white p-5 shadow-xs dark:border-amber-900/40 dark:bg-gray-800" data-bank-overview-attention>
                <div class="flex items-center justify-between gap-3">
                    <div>
                        <h2 class="text-sm font-bold text-gray-900 dark:text-white">Needs attention</h2>
                        <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                            {{ count($needsAttention) }} {{ count($needsAttention) === 1 ? 'account has' : 'accounts have' }} unmatched lines, a balance difference, no statement yet, or bank entries older than 3 months.
                        </p>
                    </div>
                </div>
                <div class="mt-4 flex flex-wrap gap-2">
                    @foreach ($needsAttention as $account)
                        <a
                            href="{{ $account['transactions_url'] }}"
                            class="inline-flex items-center gap-2 rounded-full border border-amber-200 bg-amber-50 px-3 py-1.5 text-xs font-medium text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-100"
                        >
                            {{ $account['name'] }}
                            @if (! $account['has_statement'])
                                · no statement
                            @elseif ($account['entries_stale'])
                                · entries older than 3 months
                            @elseif ($account['unmatched'] > 0)
                                · {{ $account['unmatched'] }} {{ $account['is_loan'] ? 'to apply' : 'to reconcile' }}
                            @else
                                · difference ${{ number_format(abs($account['difference']), 2) }}
                            @endif
                        </a>
                    @endforeach
                </div>
            </div>
        @endif

        @forelse ($holderGroups as $group)
            <section class="space-y-3">
                <div class="flex items-end justify-between gap-3">
                    <div>
                        <h2 class="text-lg font-semibold text-gray-900 dark:text-gray-100">{{ $group['label'] }}</h2>
                        <p class="text-xs text-gray-500 dark:text-gray-400">
                            {{ count($group['accounts']) }} {{ count($group['accounts']) === 1 ? 'account' : 'accounts' }}
                            · {{ $group['type'] }}
                        </p>
                    </div>
                </div>

                <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
                    @foreach ($group['accounts'] as $account)
                        @php
                            $booksClass = $account['books'] < 0 ? 'text-red-700 dark:text-red-300' : 'text-gray-900 dark:text-gray-100';
                            $statementClass = ($account['statement'] ?? 0) < 0 ? 'text-red-700 dark:text-red-300' : 'text-gray-900 dark:text-gray-100';
                            $difference = $account['difference'];
                            $diffClass = match (true) {
                                $difference === null => 'text-gray-500 dark:text-gray-400',
                                $account['is_reconciled'] => 'text-emerald-700 dark:text-emerald-300',
                                default => 'text-amber-800 dark:text-amber-200',
                            };
                            $actionLabel = $account['is_loan'] ? 'Apply' : 'Reconcile';
                            $reviewLabel = $account['is_loan'] ? 'Review applied' : 'Review reconciled';
                            $showReconciledBadge = $account['is_reconciled'] && ! $account['entries_stale'];
                            $primaryUrl = $account['unmatched'] > 0 ? $account['unmatched_url'] : $account['transactions_url'];
                        @endphp

                        <article
                            class="flex flex-col rounded-2xl border border-gray-200 bg-white p-5 shadow-xs dark:border-gray-700 dark:bg-gray-800"
                            data-bank-overview-card
                            data-account-purpose="{{ $account['is_loan'] ? 'loan' : 'cash' }}"
                            @if ($account['entries_stale'])
                                data-bank-entries-stale
                            @endif
                        >
                            <div class="flex items-start justify-between gap-3">
                                <div>
                                    <h3 class="text-base font-semibold text-gray-900 dark:text-white">{{ $account['name'] }}</h3>
                                    <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                                        {{ $account['bank'] }}
                                        · {{ $account['bsb'] }}
                                        · {{ $account['masked_number'] }}
                                    </p>
                                </div>
                                <span @class([
                                    'inline-flex shrink-0 rounded-full px-2.5 py-1 text-[11px] font-semibold',
                                    'bg-violet-50 text-violet-700 dark:bg-violet-950/40 dark:text-violet-200' => $account['is_loan'],
                                    'bg-sky-50 text-sky-700 dark:bg-sky-950/40 dark:text-sky-200' => $account['purpose'] === 'Offset',
                                    'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/40 dark:text-emerald-200' => $account['purpose'] === 'Rent receiving',
                                    'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-200' => ! $account['is_loan'] && ! in_array($account['purpose'], ['Offset', 'Rent receiving'], true),
                                ])>
                                    {{ $account['purpose'] }}
                                </span>
                            </div>

                            @if ($account['last_entry_label'])
                                <p class="mt-3 text-xs text-gray-500 dark:text-gray-400">
                                    Last bank entry {{ $account['last_entry_label'] }}
                                </p>
                            @endif

                            @if ($account['entries_stale'])
                                <div
                                    class="mt-3 flex items-start gap-2 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-100"
                                    data-bank-entries-stale-warning
                                >
                                    <x-lucide-triangle-alert class="mt-0.5 h-4 w-4 shrink-0" />
                                    <p>
                                        Bank entries are more than 3 months old.
                                        Last entry {{ $account['last_entry_label'] }}. Import a newer statement.
                                    </p>
                                </div>
                            @endif

                            <div class="mt-5 grid grid-cols-1 gap-3 sm:grid-cols-2">
                                <div class="min-w-0">
                                    <p class="text-xl font-semibold tabular-nums whitespace-nowrap {{ $statementClass }}">
                                        @if ($account['has_statement'])
                                            {{ $account['statement'] < 0 ? '-' : '' }}${{ number_format(abs($account['statement']), 2) }}
                                        @else
                                            —
                                        @endif
                                    </p>
                                    <p class="mt-1 text-xs text-blue-600 dark:text-blue-400">
                                        @if ($account['has_statement'])
                                            Statement balance ({{ $account['statement_as_of'] }})
                                        @else
                                            No statement yet
                                        @endif
                                    </p>
                                </div>
                                <div class="min-w-0">
                                    <p class="text-xl font-semibold tabular-nums whitespace-nowrap {{ $booksClass }}">
                                        {{ $account['books'] < 0 ? '-' : '' }}${{ number_format(abs($account['books']), 2) }}
                                    </p>
                                    <p class="mt-1 text-xs text-blue-600 dark:text-blue-400">Balance in books</p>
                                </div>
                            </div>

                            <div class="mt-4 flex items-center justify-between border-t border-gray-100 pt-3 text-sm dark:border-gray-700">
                                <span class="text-gray-500 dark:text-gray-400">Balance difference</span>
                                <span class="tabular-nums font-semibold {{ $diffClass }}">
                                    @if ($difference === null)
                                        —
                                    @elseif ($account['is_reconciled'])
                                        $0.00
                                    @else
                                        {{ $difference < 0 ? '-' : '' }}${{ number_format(abs($difference), 2) }}
                                    @endif
                                </span>
                            </div>

                            <div class="mt-4 flex flex-wrap items-center gap-2">
                                @if ($showReconciledBadge)
                                    <span class="inline-flex items-center gap-1.5 text-sm font-medium text-emerald-700 dark:text-emerald-300">
                                        <x-lucide-check-circle class="h-4 w-4" />
                                        {{ $account['is_loan'] ? 'Applied' : 'Reconciled' }}
                                    </span>
                                @elseif ($account['entries_stale'] || ! $account['has_statement'])
                                    <a
                                        href="{{ $account['transactions_url'] }}"
                                        class="inline-flex items-center rounded-lg bg-indigo-600 px-3 py-2 text-sm font-semibold text-white hover:bg-indigo-500"
                                    >
                                        Import statement
                                    </a>
                                @elseif ($account['unmatched'] > 0)
                                    <a
                                        href="{{ $primaryUrl }}"
                                        class="inline-flex items-center rounded-lg bg-indigo-600 px-3 py-2 text-sm font-semibold text-white hover:bg-indigo-500"
                                    >
                                        {{ $actionLabel }} {{ $account['unmatched'] }} {{ $account['unmatched'] === 1 ? 'item' : 'items' }}
                                    </a>
                                @else
                                    <a
                                        href="{{ $account['transactions_url'] }}"
                                        class="inline-flex items-center rounded-lg bg-indigo-600 px-3 py-2 text-sm font-semibold text-white hover:bg-indigo-500"
                                    >
                                        Review difference
                                    </a>
                                @endif

                                @if ($account['has_statement'])
                                    <a
                                        href="{{ $account['transactions_url'] }}"
                                        class="inline-flex items-center rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-200 dark:hover:bg-gray-700"
                                    >
                                        {{ $reviewLabel }}
                                    </a>
                                @endif
                            </div>
                        </article>
                    @endforeach
                </div>
            </section>
        @empty
            <div class="rounded-2xl border border-gray-200 bg-white p-8 text-sm text-gray-500 shadow-xs dark:border-gray-700 dark:bg-gray-800 dark:text-gray-400">
                No bank accounts are available yet.
            </div>
        @endforelse
    </div>
</x-app-layout>
