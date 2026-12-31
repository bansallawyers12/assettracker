@php
    $money = function (?float $amount): string {
        if ($amount === null) {
            return '—';
        }

        return ($amount < 0 ? '-' : '').'$'.number_format(abs($amount), 2);
    };
    $maxCash = max(1, ...array_map(fn (array $row): float => max($row['in'], $row['out'], 1), $cashFlow ?: [['in' => 1, 'out' => 1]]));
    $invoiceTotal = max(0.01, $invoices['owed']);
    $billTotal = max(0.01, $bills['owed']);
    $pnlMax = max(0.01, $pnl['income'], $pnl['expenses']);
@endphp

<div class="space-y-6" data-dashboard-overview>
    <form method="GET" action="{{ route('dashboard') }}" class="flex flex-col gap-3 rounded-2xl border border-gray-200 bg-white p-4 shadow-xs sm:flex-row sm:items-end dark:border-gray-700 dark:bg-gray-800" data-dashboard-entity-filter>
        <div class="min-w-0 flex-1">
            <label for="entity" class="block text-xs font-medium text-gray-700 dark:text-gray-300">View entity</label>
            <select id="entity" name="entity" class="mt-1 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100" onchange="this.form.submit()">
                <option value="" @selected($selectedEntityId === null)>All entities</option>
                @foreach ($businessEntities as $entity)
                    <option value="{{ $entity->id }}" @selected((int) $selectedEntityId === (int) $entity->id)>{{ $entity->legal_name }}</option>
                @endforeach
            </select>
        </div>
        <input type="hidden" name="period" value="{{ $period }}">
        <button type="submit" class="inline-flex items-center justify-center rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white">Apply</button>
    </form>

    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 xl:grid-cols-5" data-dashboard-kpis>
        <a href="{{ route('bank-accounts.overview') }}" class="rounded-2xl border border-gray-200 bg-white p-5 shadow-xs dark:border-gray-700 dark:bg-gray-800">
            <p class="text-xs font-semibold uppercase tracking-wider text-gray-500">Cash in books</p>
            <p class="mt-2 text-2xl font-bold tabular-nums text-gray-900 dark:text-white">{{ $money($kpis['cash']) }}</p>
            <p class="mt-1 text-xs text-gray-500">Across operating, rent, and offset accounts</p>
        </a>
        <a href="{{ route('invoices.index', array_filter(['entity_id' => $selectedEntityId])) }}" class="rounded-2xl border border-gray-200 bg-white p-5 shadow-xs dark:border-gray-700 dark:bg-gray-800">
            <p class="text-xs font-semibold uppercase tracking-wider text-gray-500">Invoices owed</p>
            <p class="mt-2 text-2xl font-bold tabular-nums text-gray-900 dark:text-white">{{ $money($kpis['invoices_owed']) }}</p>
            <p class="mt-1 text-xs text-red-600">{{ $money($kpis['invoices_overdue']) }} overdue</p>
        </a>
        <a href="{{ route('bills-tasks.index', array_filter(['tab' => 'unpaid', 'entity_id' => $selectedEntityId])) }}" class="rounded-2xl border border-gray-200 bg-white p-5 shadow-xs dark:border-gray-700 dark:bg-gray-800">
            <p class="text-xs font-semibold uppercase tracking-wider text-gray-500">Bills to pay</p>
            <p class="mt-2 text-2xl font-bold tabular-nums text-gray-900 dark:text-white">{{ $money($kpis['bills_to_pay']) }}</p>
            <p class="mt-1 text-xs text-red-600">{{ $money($kpis['bills_overdue']) }} overdue</p>
        </a>
        <a href="{{ route('financial-reports.index') }}" class="rounded-2xl border border-gray-200 bg-white p-5 shadow-xs dark:border-gray-700 dark:bg-gray-800">
            <p class="text-xs font-semibold uppercase tracking-wider text-gray-500">Profit this month</p>
            <p class="mt-2 text-2xl font-bold tabular-nums {{ $kpis['profit'] < 0 ? 'text-red-700' : 'text-emerald-700 dark:text-emerald-300' }}">{{ $money($kpis['profit']) }}</p>
            <p class="mt-1 text-xs text-gray-500">Income minus expenses</p>
        </a>
        <a href="{{ route('financial-reports.gst') }}" class="rounded-2xl border border-gray-200 bg-white p-5 shadow-xs dark:border-gray-700 dark:bg-gray-800">
            <p class="text-xs font-semibold uppercase tracking-wider text-gray-500">Next BAS due</p>
            <p class="mt-2 text-2xl font-bold text-gray-900 dark:text-white">{{ $kpis['bas_due'] }}</p>
            <p class="mt-1 text-xs text-gray-500">{{ $kpis['bas_period'] }}</p>
        </a>
    </div>

    @if ($needsAttention !== [])
        <div class="rounded-2xl border border-amber-200 bg-white p-5 shadow-xs dark:border-amber-900/40 dark:bg-gray-800" data-dashboard-attention>
            <h2 class="text-sm font-bold text-gray-900 dark:text-white">Needs attention</h2>
            <p class="mt-0.5 text-xs text-gray-500">{{ count($needsAttention) }} {{ count($needsAttention) === 1 ? 'account needs' : 'accounts need' }} a statement, reconciliation, or balance check.</p>
            <div class="mt-4 flex flex-wrap gap-2">
                @foreach ($needsAttention as $account)
                    <a href="{{ $account['unmatched'] > 0 ? $account['unmatched_url'] : $account['transactions_url'] }}" class="inline-flex items-center gap-2 rounded-full border border-amber-200 bg-amber-50 px-3 py-1.5 text-xs font-medium text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-100">
                        {{ $account['name'] }}
                        @if (! $account['has_statement'])
                            · no statement
                        @elseif ($account['unmatched'] > 0)
                            · {{ $account['unmatched'] }} to reconcile
                        @else
                            · difference {{ $money(abs($account['difference'] ?? 0)) }}
                        @endif
                    </a>
                @endforeach
            </div>
        </div>
    @endif

    <section class="space-y-3" data-dashboard-banks>
        <div class="flex items-end justify-between gap-3">
            <div>
                <h2 class="text-lg font-semibold text-gray-900 dark:text-gray-100">Bank accounts</h2>
                <p class="text-xs text-gray-500">Statement balance, books balance, and items still to reconcile.</p>
            </div>
            <a href="{{ route('bank-accounts.overview') }}" class="text-xs font-semibold text-indigo-600 hover:underline">Bank overview</a>
        </div>
        @if ($banks === [])
            <div class="rounded-2xl border border-gray-200 bg-white p-6 text-sm text-gray-500 dark:border-gray-700 dark:bg-gray-800">No bank accounts yet.</div>
        @else
            <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-4">
                @foreach ($banks as $account)
                    <article class="rounded-2xl border border-gray-200 bg-white p-5 shadow-xs dark:border-gray-700 dark:bg-gray-800" data-dashboard-bank-card>
                        <div class="flex items-start justify-between gap-3">
                            <div>
                                <h3 class="text-sm font-semibold text-gray-900 dark:text-white">{{ $account['name'] }}</h3>
                                <p class="mt-0.5 text-xs text-gray-500">{{ $account['bank'] }} · {{ $account['masked_number'] }}</p>
                            </div>
                            @if ($account['is_reconciled'])
                                <span class="inline-flex rounded-full bg-emerald-50 px-2 py-0.5 text-[11px] font-semibold text-emerald-700">Reconciled</span>
                            @elseif (! $account['has_statement'])
                                <span class="inline-flex rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-semibold text-amber-800">No statement</span>
                            @else
                                <span class="inline-flex rounded-full bg-amber-50 px-2 py-0.5 text-[11px] font-semibold text-amber-800">{{ $account['unmatched'] }} to reconcile</span>
                            @endif
                        </div>
                        <div class="mt-4 grid grid-cols-2 gap-3">
                            <div>
                                <p class="text-lg font-semibold tabular-nums text-gray-900 dark:text-white">{{ $money($account['statement']) }}</p>
                                <p class="text-xs text-blue-600">Statement</p>
                            </div>
                            <div>
                                <p class="text-lg font-semibold tabular-nums text-gray-900 dark:text-white">{{ $money($account['books']) }}</p>
                                <p class="text-xs text-blue-600">Balance in books</p>
                            </div>
                        </div>
                        <div class="mt-3 flex items-center justify-between border-t border-gray-100 pt-3 text-sm dark:border-gray-700">
                            <span class="text-gray-500">Difference</span>
                            <span class="font-semibold tabular-nums {{ $account['is_reconciled'] ? 'text-emerald-700' : 'text-amber-800' }}">
                                {{ $account['difference'] === null ? '—' : $money($account['is_reconciled'] ? 0 : $account['difference']) }}
                            </span>
                        </div>
                    </article>
                @endforeach
            </div>
        @endif
    </section>

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-3">
        <section class="xl:col-span-2 rounded-2xl border border-gray-200 bg-white shadow-xs dark:border-gray-700 dark:bg-gray-800" data-dashboard-tasks>
            <div class="border-b border-gray-100 p-5 dark:border-gray-700">
                <h2 class="text-base font-bold text-gray-900 dark:text-white">Tasks</h2>
                <p class="mt-0.5 text-xs text-gray-500">Accounting jobs and dates that need action.</p>
            </div>
            @if ($tasks === [])
                <p class="p-5 text-sm text-gray-500">No accounting tasks right now.</p>
            @else
                <div class="divide-y divide-gray-100 dark:divide-gray-700">
                    @foreach ($tasks as $task)
                        <a href="{{ $task['url'] ?? '#' }}" class="flex items-start gap-3 p-4 hover:bg-gray-50 dark:hover:bg-gray-700/40">
                            <span @class([
                                'mt-1 h-2.5 w-2.5 shrink-0 rounded-full',
                                'bg-red-500' => $task['tone'] === 'red',
                                'bg-amber-500' => $task['tone'] === 'amber',
                                'bg-blue-500' => $task['tone'] === 'blue',
                            ])></span>
                            <div>
                                <p class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ $task['label'] }}</p>
                                <p class="text-xs text-gray-500">{{ $task['detail'] }}</p>
                            </div>
                        </a>
                    @endforeach
                </div>
            @endif
        </section>

        <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-xs dark:border-gray-700 dark:bg-gray-800" data-dashboard-bas>
            <h2 class="text-base font-bold text-gray-900 dark:text-white">Activity statements</h2>
            <p class="mt-0.5 text-xs text-gray-500">Upcoming BAS dates.</p>
            <div class="mt-4 space-y-3">
                @forelse ($bas as $row)
                    <div class="rounded-xl border border-gray-100 p-3 dark:border-gray-700">
                        <p class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ $row['entity'] }}</p>
                        <p class="text-xs text-gray-500">{{ $row['period'] }} · due {{ $row['due'] }}</p>
                        <p class="mt-1 text-xs font-semibold {{ $row['status'] === 'Overdue' ? 'text-red-600' : 'text-blue-700' }}">{{ $row['status'] }}</p>
                    </div>
                @empty
                    <p class="text-sm text-gray-500">No GST-registered entities with a BAS date.</p>
                @endforelse
                @if (($basTotal ?? count($bas)) > count($bas))
                    <a href="{{ route('financial-reports.gst') }}" class="inline-flex text-xs font-semibold text-indigo-600 hover:underline">
                        {{ ($basTotal ?? count($bas)) - count($bas) }} more on the GST hub
                    </a>
                @endif
            </div>
        </section>
    </div>

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-2">
        <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-xs dark:border-gray-700 dark:bg-gray-800" data-dashboard-invoices>
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h2 class="text-base font-bold text-gray-900 dark:text-white">Invoices owed to you</h2>
                    <p class="mt-0.5 text-xs text-gray-500">{{ $money($invoices['owed']) }} outstanding</p>
                </div>
                <a href="{{ route('invoices.index', array_filter(['entity_id' => $selectedEntityId])) }}" class="text-xs font-semibold text-indigo-600 hover:underline">View invoices</a>
            </div>
            <div class="mt-4 flex h-3 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700">
                <div class="bg-amber-400" style="width: {{ ($invoices['due'] / $invoiceTotal) * 100 }}%"></div>
                <div class="bg-red-500" style="width: {{ ($invoices['overdue'] / $invoiceTotal) * 100 }}%"></div>
            </div>
            <div class="mt-2 flex gap-4 text-xs">
                <span class="text-amber-700">Due {{ $money($invoices['due']) }}</span>
                <span class="text-red-600">Overdue {{ $money($invoices['overdue']) }}</span>
            </div>
            <div class="mt-4 space-y-2">
                @forelse ($invoices['items'] as $item)
                    <a href="{{ $item['url'] }}" class="flex items-center justify-between gap-3 rounded-xl bg-gray-50 px-3 py-2 dark:bg-gray-700/40">
                        <div>
                            <p class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ $item['name'] }}</p>
                            <p class="text-xs text-gray-500">{{ $item['entity'] }} · {{ $item['due'] }}</p>
                        </div>
                        <div class="text-right">
                            <p class="text-sm font-semibold tabular-nums">{{ $money($item['amount']) }}</p>
                            <p class="text-xs {{ $item['status'] === 'Overdue' ? 'text-red-600' : 'text-amber-700' }}">{{ $item['status'] }}</p>
                        </div>
                    </a>
                @empty
                    <p class="text-sm text-gray-500">No unpaid invoices.</p>
                @endforelse
            </div>
        </section>

        <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-xs dark:border-gray-700 dark:bg-gray-800" data-dashboard-bills>
            <div class="flex items-start justify-between gap-3">
                <div>
                    <h2 class="text-base font-bold text-gray-900 dark:text-white">Bills to pay</h2>
                    <p class="mt-0.5 text-xs text-gray-500">{{ $money($bills['owed']) }} outstanding</p>
                </div>
                <button type="button" onclick="document.getElementById('add-transaction-btn')?.click()" class="text-xs font-semibold text-indigo-600 hover:underline">Add bill</button>
            </div>
            <div class="mt-4 flex h-3 overflow-hidden rounded-full bg-gray-100 dark:bg-gray-700">
                <div class="bg-amber-400" style="width: {{ ($bills['due'] / $billTotal) * 100 }}%"></div>
                <div class="bg-red-500" style="width: {{ ($bills['overdue'] / $billTotal) * 100 }}%"></div>
            </div>
            <div class="mt-2 flex gap-4 text-xs">
                <span class="text-amber-700">Due {{ $money($bills['due']) }}</span>
                <span class="text-red-600">Overdue {{ $money($bills['overdue']) }}</span>
            </div>
            <div class="mt-4 space-y-2">
                @forelse ($bills['items'] as $item)
                    <a href="{{ $item['url'] }}" class="flex items-center justify-between gap-3 rounded-xl bg-gray-50 px-3 py-2 dark:bg-gray-700/40">
                        <div>
                            <p class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ $item['name'] }}</p>
                            <p class="text-xs text-gray-500">{{ $item['entity'] }} · {{ $item['due'] }}</p>
                        </div>
                        <div class="text-right">
                            <p class="text-sm font-semibold tabular-nums">{{ $money($item['amount']) }}</p>
                            <p class="text-xs {{ $item['status'] === 'Overdue' ? 'text-red-600' : 'text-amber-700' }}">{{ $item['status'] }}</p>
                        </div>
                    </a>
                @empty
                    <p class="text-sm text-gray-500">No unpaid bills.</p>
                @endforelse
            </div>
        </section>
    </div>

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-3">
        <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-xs dark:border-gray-700 dark:bg-gray-800" data-dashboard-pnl>
            <h2 class="text-base font-bold text-gray-900 dark:text-white">Net profit or loss</h2>
            <p class="mt-0.5 text-xs text-gray-500">{{ $pnl['label'] }}</p>
            <div class="mt-3 flex flex-wrap gap-2">
                @foreach (['month' => 'This month', 'quarter' => 'This quarter', 'year' => 'This year'] as $periodKey => $periodLabel)
                    <a href="{{ route('dashboard', array_filter(['entity' => $selectedEntityId, 'period' => $periodKey])) }}"
                       class="rounded-full px-3 py-1 text-xs font-semibold {{ $period === $periodKey ? 'bg-indigo-600 text-white' : 'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-200' }}">
                        {{ $periodLabel }}
                    </a>
                @endforeach
            </div>
            <p class="mt-4 text-2xl font-bold tabular-nums {{ $pnl['profit'] < 0 ? 'text-red-700' : 'text-emerald-700' }}">{{ $money($pnl['profit']) }}</p>
            <div class="mt-4 space-y-3">
                <div>
                    <div class="mb-1 flex justify-between text-xs"><span>Income</span><span class="tabular-nums">{{ $money($pnl['income']) }}</span></div>
                    <div class="h-2 rounded-full bg-gray-100 dark:bg-gray-700"><div class="h-2 rounded-full bg-emerald-500" style="width: {{ ($pnl['income'] / $pnlMax) * 100 }}%"></div></div>
                </div>
                <div>
                    <div class="mb-1 flex justify-between text-xs"><span>Expenses</span><span class="tabular-nums">{{ $money($pnl['expenses']) }}</span></div>
                    <div class="h-2 rounded-full bg-gray-100 dark:bg-gray-700"><div class="h-2 rounded-full bg-rose-400" style="width: {{ ($pnl['expenses'] / $pnlMax) * 100 }}%"></div></div>
                </div>
            </div>
        </section>

        <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-xs dark:border-gray-700 dark:bg-gray-800" data-dashboard-cashflow>
            <h2 class="text-base font-bold text-gray-900 dark:text-white">Cash in and out</h2>
            <p class="mt-0.5 text-xs text-gray-500">Last 6 months</p>
            <div class="mt-4 flex h-36 items-end gap-2">
                @foreach ($cashFlow as $row)
                    <div class="flex flex-1 flex-col items-center gap-1">
                        <div class="flex h-28 w-full items-end justify-center gap-0.5">
                            <div class="w-2.5 rounded-t bg-emerald-500" style="height: {{ ($row['in'] / $maxCash) * 100 }}%"></div>
                            <div class="w-2.5 rounded-t bg-rose-400" style="height: {{ ($row['out'] / $maxCash) * 100 }}%"></div>
                        </div>
                        <span class="text-[10px] text-gray-500">{{ $row['month'] }}</span>
                    </div>
                @endforeach
            </div>
            <div class="mt-2 flex gap-4 text-xs text-gray-500">
                <span class="inline-flex items-center gap-1"><span class="h-2 w-2 rounded-full bg-emerald-500"></span> In</span>
                <span class="inline-flex items-center gap-1"><span class="h-2 w-2 rounded-full bg-rose-400"></span> Out</span>
            </div>
        </section>

        <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-xs dark:border-gray-700 dark:bg-gray-800" data-dashboard-watchlist>
            <h2 class="text-base font-bold text-gray-900 dark:text-white">Account watchlist</h2>
            <p class="mt-0.5 text-xs text-gray-500">Pinned accounts for this month and year to date.</p>
            <div class="mt-4 space-y-3">
                @forelse ($watchlist as $row)
                    <div class="flex items-center justify-between gap-3">
                        <p class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ $row['name'] }}</p>
                        <div class="text-right">
                            <p class="text-sm font-semibold tabular-nums">{{ $money($row['month']) }}</p>
                            <p class="text-xs text-gray-500">YTD {{ $money($row['ytd']) }}</p>
                        </div>
                    </div>
                @empty
                    <p class="text-sm text-gray-500">No watchlist accounts yet.</p>
                @endforelse
            </div>
        </section>
    </div>

    <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-xs dark:border-gray-700 dark:bg-gray-800" data-dashboard-payments>
        <h2 class="text-base font-bold text-gray-900 dark:text-white">Recent invoice payments</h2>
        <div class="mt-4 grid gap-3 md:grid-cols-3">
            @forelse ($recentPayments as $payment)
                <div class="rounded-xl bg-gray-50 px-3 py-3 dark:bg-gray-700/40">
                    <p class="text-sm font-medium text-gray-900 dark:text-gray-100">{{ $payment['name'] }}</p>
                    <p class="text-xs text-gray-500">{{ $payment['date'] }}</p>
                    <p class="mt-1 text-sm font-semibold tabular-nums text-emerald-700">{{ $money($payment['amount']) }}</p>
                </div>
            @empty
                <p class="text-sm text-gray-500">No invoice payments recorded yet.</p>
            @endforelse
        </div>
    </section>
</div>
