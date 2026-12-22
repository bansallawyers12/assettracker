<x-app-layout>
    @php
        $businessEntity = $businessEntity ?? null;
        $pageEyebrow = $pageEyebrow ?? 'Accounting';
        $pageSubtitle = $pageSubtitle ?? 'Firm-wide chart shared by every entity (entity-only accounts created on an entity page are not listed here). This list shows journal line counts — not stored opening/current balances. Entity P&L and balance sheet figures come from posted journals only.';
        $spaConfig = [
            'accounts' => $accountsPayload,
            'accountTypes' => $accountTypes,
            'accountCategories' => $accountCategories,
            'reportPlacementHints' => $reportPlacementHints,
            'storeUrl' => $storeUrl,
            'indexUrl' => $indexUrl,
            'openPanel' => $openPanel,
            'openAccountId' => $openAccountId ? (int) $openAccountId : null,
            'canMutate' => auth()->user()?->can('create', \App\Models\BusinessEntity::class) ?? false,
            'csrfToken' => csrf_token(),
            'flashSuccess' => session('success'),
            'flashError' => session('error'),
            'preserveJournalCountsOnSave' => $businessEntity !== null,
            'businessEntityId' => $businessEntity?->id,
            'businessEntityName' => $businessEntity?->legal_name,
            'parentAccounts' => $parentAccountsPayload ?? [],
            'categoryKeysByType' => $categoryKeysByType ?? \App\Models\ChartOfAccount::categoryKeysByType(),
            'ledgerBaseUrl' => $ledgerBaseUrl ?? route('financial-reports.account-transactions'),
            'ledgerStartDate' => $ledgerStartDate ?? now()->toDateString(),
            'ledgerEndDate' => $ledgerEndDate ?? now()->toDateString(),
            'ledgerScopeAll' => $ledgerScopeAll ?? true,
            'entityChartLinks' => $entityChartLinks ?? [],
        ];
    @endphp

    <div class="py-8 w-full px-4 sm:px-6 lg:px-8"
         x-data="chartOfAccountsSpa(@js($spaConfig))"
         x-init="init()">

        @if ($businessEntity)
            <nav class="mb-4 flex flex-wrap items-center gap-1.5 text-sm print:hidden">
                <a href="{{ route('business-entities.show', $businessEntity) }}"
                   class="text-blue-600 hover:underline font-medium truncate max-w-xs">
                    {{ $businessEntity->legal_name }}
                </a>
                <x-lucide-chevron-right class="h-3.5 w-3.5 text-gray-400 shrink-0" />
                <a href="{{ route('business-entities.show', $businessEntity) }}#tab_financial_reports"
                   class="text-blue-600 hover:underline font-medium shrink-0">
                    Financial Reports
                </a>
                <x-lucide-chevron-right class="h-3.5 w-3.5 text-gray-400 shrink-0" />
                <span class="text-gray-600 truncate">Chart of Accounts</span>
            </nav>
        @endif

        <div class="mb-6 flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
            <div class="min-w-0">
                <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">{{ $pageEyebrow }}</p>
                <h1 class="mt-1 text-2xl font-bold text-gray-900 dark:text-white">Chart of Accounts</h1>
                @if ($businessEntity)
                    <p class="mt-1 text-sm font-medium text-gray-700 dark:text-gray-300">{{ $businessEntity->legal_name }}</p>
                @endif
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                    {{ $pageSubtitle }}
                </p>
                @if (! $businessEntity && ! empty($entityChartLinks))
                    <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                        Entity-only accounts:
                        @foreach ($entityChartLinks as $link)
                            <a href="{{ $link['url'] }}" class="font-medium text-indigo-600 hover:underline dark:text-indigo-400">{{ $link['name'] }}</a>@if (! $loop->last)<span>, </span>@endif
                        @endforeach
                    </p>
                @endif
            </div>
            @can('create', \App\Models\BusinessEntity::class)
                <button type="button"
                        @click="openCreate()"
                        class="inline-flex w-auto shrink-0 self-start items-center gap-1.5 rounded-lg bg-indigo-600 px-3.5 py-2 text-sm font-semibold text-white shadow-xs hover:bg-indigo-500">
                    <x-lucide-plus class="h-4 w-4" aria-hidden="true" />
                    Add account
                </button>
            @endcan
        </div>

        <div x-show="toast" x-cloak x-transition
             class="mb-4 rounded-lg border px-4 py-3 text-sm"
             :class="toastTone === 'error'
                ? 'border-red-200 bg-red-50 text-red-800 dark:border-red-800 dark:bg-red-900/30 dark:text-red-200'
                : 'border-green-200 bg-green-50 text-green-800 dark:border-green-800 dark:bg-green-900/30 dark:text-green-200'"
             x-text="toast"></div>

        <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-xs dark:border-gray-800 dark:bg-gray-900">
            <div class="flex flex-col gap-3 border-b border-gray-200 px-4 py-3 sm:flex-row sm:items-center sm:justify-between dark:border-gray-800">
                <div>
                    <h2 class="text-sm font-semibold text-gray-900 dark:text-white">Accounts</h2>
                    <p class="text-xs text-gray-500 dark:text-gray-400">
                        <span x-text="filteredAccounts.length"></span> of <span x-text="accounts.length"></span> shown
                        <span x-show="hasActiveFilters" class="text-indigo-600 dark:text-indigo-400"> · filtered</span>
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <div class="relative min-w-[14rem] flex-1 sm:flex-none">
                        <x-lucide-search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" aria-hidden="true" />
                        <input type="search" x-model.debounce.200ms="search" x-ref="headerSearch"
                               placeholder="Search code or name…"
                               class="w-full rounded-lg border-gray-300 bg-white py-2 pl-9 text-sm shadow-xs focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-900 dark:text-white" />
                    </div>
                    <button type="button"
                            @click="filtersOpen = !filtersOpen"
                            class="inline-flex items-center gap-1.5 rounded-lg border px-3 py-2 text-sm font-medium shadow-xs transition-colors"
                            :class="filtersOpen || hasActiveFilters
                                ? 'border-indigo-200 bg-indigo-50 text-indigo-800 dark:border-indigo-800 dark:bg-indigo-950/40 dark:text-indigo-200'
                                : 'border-gray-200 bg-white text-gray-700 hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200 dark:hover:bg-gray-800'"
                            :aria-expanded="filtersOpen"
                            aria-controls="coa-filters-panel">
                        <x-lucide-filter class="h-4 w-4" aria-hidden="true" />
                        Filters
                        <span x-show="hasActiveFilters"
                              class="inline-flex h-5 min-w-5 items-center justify-center rounded-full bg-indigo-600 px-1.5 text-[10px] font-bold text-white"
                              x-text="activeFilterCount"></span>
                    </button>
                </div>
            </div>

            <div id="coa-filters-panel"
                 x-show="filtersOpen"
                 x-cloak
                 x-transition:enter="transition ease-out duration-150"
                 x-transition:enter-start="opacity-0 -translate-y-1"
                 x-transition:enter-end="opacity-100 translate-y-0"
                 x-transition:leave="transition ease-in duration-100"
                 x-transition:leave-start="opacity-100 translate-y-0"
                 x-transition:leave-end="opacity-0 -translate-y-1"
                 class="border-b border-gray-200 bg-gray-50/80 dark:border-gray-800 dark:bg-gray-800/40">
                <div class="flex items-center justify-between gap-3 px-4 pt-3">
                    <div>
                        <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Filters</p>
                        <p class="text-xs text-gray-500 dark:text-gray-400">Narrow the list by type or status</p>
                    </div>
                    <div class="flex items-center gap-2">
                        <button type="button"
                                x-show="hasActiveFilters"
                                @click="clearFilters()"
                                class="text-xs font-medium text-indigo-600 hover:text-indigo-500 dark:text-indigo-400">
                            Clear
                        </button>
                        <button type="button"
                                @click="filtersOpen = false"
                                class="rounded-lg p-1.5 text-gray-400 hover:bg-white hover:text-gray-700 dark:hover:bg-gray-900 dark:hover:text-gray-200"
                                aria-label="Hide filters">
                            <x-lucide-x class="h-4 w-4" aria-hidden="true" />
                        </button>
                    </div>
                </div>
                <div class="grid grid-cols-1 gap-3 p-4 sm:grid-cols-2 lg:grid-cols-12 lg:items-end">
                    <div class="lg:col-span-6">
                        <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-400">Type</label>
                        <select x-model="typeFilter" class="w-full rounded-lg border-gray-300 bg-white text-sm shadow-xs focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-900 dark:text-white">
                            <option value="">All types</option>
                            <template x-for="item in Object.entries(accountTypes)" :key="item[0]">
                                <option :value="item[0]" x-text="item[1]"></option>
                            </template>
                        </select>
                    </div>
                    <div class="lg:col-span-6">
                        <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-400">Status</label>
                        <select x-model="statusFilter" class="w-full rounded-lg border-gray-300 bg-white text-sm shadow-xs focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-900 dark:text-white">
                            <option value="all">All</option>
                            <option value="active">Active</option>
                            <option value="inactive">Inactive</option>
                        </select>
                    </div>
                </div>
                <div class="flex flex-wrap gap-2 px-4 pb-4">
                    <template x-for="chip in typeChips" :key="chip.key">
                        <button type="button"
                                @click="typeFilter = typeFilter === chip.key ? '' : chip.key"
                                class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold ring-1 ring-inset transition-colors"
                                :class="typeFilter === chip.key ? chip.activeClass : chip.idleClass">
                            <span x-text="chip.label"></span>
                            <span class="tabular-nums opacity-80" x-text="chip.count"></span>
                        </button>
                    </template>
                </div>
            </div>

            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-gray-50/90 dark:bg-gray-800/60">
                        <tr class="border-b border-gray-200 dark:border-gray-800">
                            <th class="px-4 py-3 text-left">
                                <button type="button" @click="toggleSort('account_code')" class="inline-flex items-center gap-1 text-xs font-semibold uppercase tracking-wide text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200">
                                    Code <span x-text="sortIndicator('account_code')"></span>
                                </button>
                            </th>
                            <th class="px-4 py-3 text-left">
                                <button type="button" @click="toggleSort('account_name')" class="inline-flex items-center gap-1 text-xs font-semibold uppercase tracking-wide text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200">
                                    Account name <span x-text="sortIndicator('account_name')"></span>
                                </button>
                            </th>
                            <th class="px-4 py-3 text-left">
                                <button type="button" @click="toggleSort('account_type')" class="inline-flex items-center gap-1 text-xs font-semibold uppercase tracking-wide text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200">
                                    Type <span x-text="sortIndicator('account_type')"></span>
                                </button>
                            </th>
                            <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Category</th>
                            <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Parent</th>
                            <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Scope</th>
                            <th class="px-4 py-3 text-right">
                                <button type="button" @click="toggleSort('journal_lines_count')" class="inline-flex w-full items-center justify-end gap-1 text-xs font-semibold uppercase tracking-wide text-gray-500 hover:text-gray-800 dark:text-gray-400 dark:hover:text-gray-200">
                                    Journal lines <span x-text="sortIndicator('journal_lines_count')"></span>
                                </button>
                            </th>
                            <th class="px-4 py-3 text-left text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Status</th>
                            <th class="px-4 py-3 text-right text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">
                                <span class="sr-only">Actions</span>
                            </th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-gray-100 dark:divide-gray-800">
                        <tr x-show="filteredAccounts.length === 0">
                            <td colspan="9" class="px-4 py-14 text-center">
                                <div class="mx-auto flex max-w-sm flex-col items-center">
                                    <div class="mb-3 flex h-12 w-12 items-center justify-center rounded-full bg-gray-100 dark:bg-gray-800">
                                        <x-lucide-book-open class="h-6 w-6 text-gray-400" aria-hidden="true" />
                                    </div>
                                    <p class="text-sm font-semibold text-gray-900 dark:text-white" x-text="accounts.length === 0 ? 'No chart of accounts found' : 'No matching accounts'"></p>
                                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400" x-text="accounts.length === 0 ? 'Seed the chart or add an account to get started.' : 'Try clearing search or filters.'"></p>
                                    <button type="button" @click="openCreate()" x-show="canMutate && accounts.length === 0"
                                            class="mt-4 inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-3 py-2 text-xs font-semibold text-white hover:bg-indigo-500">
                                        Add account
                                    </button>
                                </div>
                            </td>
                        </tr>
                        <template x-for="account in filteredAccounts" :key="account.id">
                            <tr class="transition-colors hover:bg-indigo-50/40 dark:hover:bg-indigo-950/20">
                                <td class="px-4 py-3.5 whitespace-nowrap font-mono text-xs font-semibold tabular-nums text-gray-900 dark:text-gray-100">
                                    <span class="inline-block min-w-[3.25rem]" x-text="account.account_code"></span>
                                </td>
                                <td class="px-4 py-3.5">
                                    <div class="font-medium text-gray-900 dark:text-white" x-text="account.account_name"></div>
                                    <div class="mt-0.5 line-clamp-1 text-xs text-gray-500 dark:text-gray-400" x-show="account.description" x-text="account.description"></div>
                                </td>
                                <td class="px-4 py-3.5 whitespace-nowrap">
                                    <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1 ring-inset"
                                          :class="typeBadgeClass(account.account_type)"
                                          x-text="accountTypes[account.account_type] || account.account_type"></span>
                                </td>
                                <td class="px-4 py-3.5 text-gray-600 dark:text-gray-300" x-text="accountCategories[account.account_category] || account.account_category"></td>
                                <td class="px-4 py-3.5 text-gray-600 dark:text-gray-300">
                                    <span x-show="account.parent_account_code" x-text="account.parent_account_code + ' — ' + (account.parent_account_name || '')"></span>
                                    <span x-show="!account.parent_account_code" class="text-gray-400">—</span>
                                </td>
                                <td class="px-4 py-3.5 whitespace-nowrap">
                                    <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1 ring-inset"
                                          :class="account.scope === 'entity'
                                            ? 'bg-violet-50 text-violet-800 ring-violet-200 dark:bg-violet-950/50 dark:text-violet-200 dark:ring-violet-900'
                                            : 'bg-slate-50 text-slate-700 ring-slate-200 dark:bg-slate-800 dark:text-slate-200 dark:ring-slate-700'"
                                          x-text="account.scope === 'entity' ? 'Entity-only' : 'Firm'"></span>
                                </td>
                                <td class="px-4 py-3.5 text-right tabular-nums">
                                    <a :href="ledgerUrl(account)"
                                       class="font-medium text-indigo-600 hover:underline dark:text-indigo-400"
                                       x-text="account.journal_lines_count"
                                       :aria-label="'Open account transactions for ' + account.account_code"></a>
                                </td>
                                <td class="px-4 py-3.5">
                                    <span class="inline-flex items-center rounded-full px-2.5 py-0.5 text-xs font-semibold ring-1 ring-inset"
                                          :class="account.is_active
                                            ? 'bg-emerald-50 text-emerald-800 ring-emerald-200 dark:bg-emerald-950/50 dark:text-emerald-200 dark:ring-emerald-900'
                                            : 'bg-rose-50 text-rose-800 ring-rose-200 dark:bg-rose-950/50 dark:text-rose-200 dark:ring-rose-900'"
                                          x-text="account.is_active ? 'Active' : 'Inactive'"></span>
                                </td>
                                <td class="px-4 py-3.5">
                                    <div class="flex items-center justify-end gap-1" x-show="canMutate">
                                        <button type="button" @click="openEdit(account)"
                                                class="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-gray-200 bg-white text-gray-600 hover:bg-gray-50 hover:text-gray-900 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-300 dark:hover:bg-gray-800"
                                                title="Edit account"
                                                :aria-label="'Edit ' + account.account_code">
                                            <x-lucide-pencil class="h-4 w-4" aria-hidden="true" />
                                        </button>
                                        <button type="button" @click="confirmDelete(account)" x-show="account.can_delete"
                                                class="inline-flex h-8 w-8 items-center justify-center rounded-lg border border-rose-200 bg-white text-rose-600 hover:bg-rose-50 dark:border-rose-900 dark:bg-gray-900 dark:text-rose-300 dark:hover:bg-rose-950/40"
                                                title="Delete account"
                                                :aria-label="'Delete ' + account.account_code">
                                            <x-lucide-trash-2 class="h-4 w-4" aria-hidden="true" />
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
        </div>

        {{-- Create / Edit panel --}}
        <div x-show="panelOpen" x-cloak
             class="fixed inset-0 z-50 flex items-end justify-center overflow-y-auto p-3 sm:items-center sm:p-6"
             role="dialog" aria-modal="true" :aria-labelledby="'coa-panel-title'">
            <div class="absolute inset-0 bg-gray-900/60 dark:bg-gray-950/70" @click="closePanel()" aria-hidden="true"></div>
            <div class="relative z-10 flex max-h-[min(90dvh,48rem)] w-full max-w-[min(42rem,calc(100vw-1.5rem))] flex-col overflow-hidden rounded-xl bg-white shadow-2xl ring-1 ring-black/5 dark:bg-gray-900 dark:ring-white/10"
                 @keydown.escape.window="closePanel()">
                <div class="flex items-start justify-between gap-3 border-b border-gray-200 px-5 py-4 dark:border-gray-800">
                    <div class="min-w-0">
                        <h2 id="coa-panel-title" class="text-lg font-semibold text-gray-900 dark:text-white" x-text="panelMode === 'create' ? 'Add account' : 'Edit account'"></h2>
                        <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400" x-text="panelScopeCopy"></p>
                    </div>
                    <button type="button" @click="closePanel()" class="rounded-lg p-1.5 text-gray-400 hover:bg-gray-100 hover:text-gray-700 dark:hover:bg-gray-800 dark:hover:text-gray-200" aria-label="Close">
                        <x-lucide-x class="h-5 w-5" aria-hidden="true" />
                    </button>
                </div>

                <form @submit.prevent="saveAccount()" class="flex min-h-0 flex-1 flex-col">
                    <div class="flex-1 space-y-4 overflow-y-auto px-5 py-4">
                        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                            <div>
                                <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-400">Account code</label>
                                <input type="text" x-model="form.account_code" required maxlength="20"
                                       :disabled="isSystemAccount"
                                       class="w-full rounded-lg border-gray-300 text-sm shadow-xs focus:border-indigo-500 focus:ring-indigo-500 disabled:cursor-not-allowed disabled:bg-gray-100 disabled:opacity-70 dark:border-gray-600 dark:bg-gray-800 dark:text-white dark:disabled:bg-gray-800/60" />
                                <p class="mt-1 text-xs text-rose-600" x-show="errors.account_code" x-text="errors.account_code"></p>
                            </div>
                            <div>
                                <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-400">Account name</label>
                                <input type="text" x-model="form.account_name" required maxlength="255"
                                       class="w-full rounded-lg border-gray-300 text-sm shadow-xs focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-800 dark:text-white" />
                                <p class="mt-1 text-xs text-rose-600" x-show="errors.account_name" x-text="errors.account_name"></p>
                            </div>
                            <div>
                                <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-400">Account type</label>
                                <select x-model="form.account_type" required
                                        :disabled="isSystemAccount"
                                        @change="syncCategoryToType()"
                                        class="w-full rounded-lg border-gray-300 text-sm shadow-xs focus:border-indigo-500 focus:ring-indigo-500 disabled:cursor-not-allowed disabled:bg-gray-100 disabled:opacity-70 dark:border-gray-600 dark:bg-gray-800 dark:text-white dark:disabled:bg-gray-800/60">
                                    <option value="">Select type</option>
                                    <template x-for="item in Object.entries(accountTypes)" :key="item[0]">
                                        <option :value="item[0]" x-text="item[1]"></option>
                                    </template>
                                </select>
                                <p class="mt-1 text-xs text-rose-600" x-show="errors.account_type" x-text="errors.account_type"></p>
                            </div>
                            <div>
                                <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-400">Account category</label>
                                <select x-model="form.account_category" required
                                        :disabled="isSystemAccount"
                                        class="w-full rounded-lg border-gray-300 text-sm shadow-xs focus:border-indigo-500 focus:ring-indigo-500 disabled:cursor-not-allowed disabled:bg-gray-100 disabled:opacity-70 dark:border-gray-600 dark:bg-gray-800 dark:text-white dark:disabled:bg-gray-800/60">
                                    <option value="">Select category</option>
                                    <template x-for="item in categoryOptions" :key="item[0]">
                                        <option :value="item[0]" x-text="item[1]"></option>
                                    </template>
                                </select>
                                <p class="mt-1 text-xs text-rose-600" x-show="errors.account_category" x-text="errors.account_category"></p>
                            </div>
                            <div>
                                <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-400">Parent account</label>
                                <select x-model="form.parent_account_id"
                                        class="w-full rounded-lg border-gray-300 text-sm shadow-xs focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-800 dark:text-white">
                                    <option value="">No parent account</option>
                                    <template x-for="parent in parentOptions" :key="parent.id">
                                        <option :value="String(parent.id)" x-text="parent.account_code + ' — ' + parent.account_name"></option>
                                    </template>
                                </select>
                                <p class="mt-1 text-xs text-rose-600" x-show="errors.parent_account_id" x-text="errors.parent_account_id"></p>
                            </div>
                            <div x-show="panelMode === 'edit'">
                                <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-400">Status</label>
                                <select x-model="form.is_active"
                                        :disabled="mustRemainActive"
                                        class="w-full rounded-lg border-gray-300 text-sm shadow-xs focus:border-indigo-500 focus:ring-indigo-500 disabled:cursor-not-allowed disabled:bg-gray-100 disabled:opacity-70 dark:border-gray-600 dark:bg-gray-800 dark:text-white dark:disabled:bg-gray-800/60">
                                    <option value="1">Active</option>
                                    <option value="0">Inactive</option>
                                </select>
                            </div>
                        </div>
                        <div>
                            <label class="mb-1 block text-xs font-medium text-gray-600 dark:text-gray-400">Description</label>
                            <textarea x-model="form.description" rows="3"
                                      class="w-full rounded-lg border-gray-300 text-sm shadow-xs focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-800 dark:text-white"
                                      placeholder="Optional notes"></textarea>
                            <p class="mt-1 text-xs text-rose-600" x-show="errors.description" x-text="errors.description"></p>
                        </div>
                        <p x-show="reportPlacementHint" x-cloak
                           class="rounded-lg border border-indigo-100 bg-indigo-50 px-3 py-2 text-xs text-indigo-900 dark:border-indigo-900 dark:bg-indigo-950/40 dark:text-indigo-200"
                           x-text="reportPlacementHint"></p>
                        <p x-show="form.account_type && form.account_type !== 'income' && form.account_type !== 'expense' && String(form.account_code).trim() !== '2500'" x-cloak
                           class="rounded-lg border border-amber-100 bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-200">
                            Asset, liability, and equity accounts are left out of Dashboard → Add transaction, except Director / Entity Loan (2500). Post other balance sheet accounts from journal entries or balance sheet entry.
                        </p>
                        <p x-show="isSystemAccount" x-cloak
                           class="text-xs text-gray-500 dark:text-gray-400">
                            System account — code, type, and category are fixed for posting and reports.
                        </p>
                        <p x-show="mustRemainActive" x-cloak
                           class="text-xs text-gray-500 dark:text-gray-400">
                            1150 Deposits Paid stays active for occasional manual journals.
                        </p>
                        <p x-show="panelMode === 'edit' && isSystemAccount && form.is_active === '0'" x-cloak
                           class="rounded-lg border border-amber-100 bg-amber-50 px-3 py-2 text-xs text-amber-900 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-200">
                            Inactive accounts are hidden from pickers and from P&amp;L, balance sheet, and Account Transactions.
                        </p>
                        <p class="break-words text-xs text-gray-500 dark:text-gray-400">
                            Opening positions are posted via
                            <a href="{{ route('financial-reports.journal-entries.index') }}" class="font-medium text-indigo-600 hover:underline dark:text-indigo-400">Journal entries</a>
                            (offset 3190 Opening Balance Equity). Chart <code class="text-[11px]">opening_balance</code> /
                            <code class="text-[11px]">current_balance</code> columns are unused and never drive reports.
                            Property deposits use Asset Purchase → 1500; account 1150 Deposits Paid is manual-journal only.
                        </p>
                        <p class="text-xs text-rose-600" x-show="formError" x-text="formError"></p>
                    </div>

                    <div class="flex flex-wrap items-center justify-end gap-2 border-t border-gray-200 bg-gray-50 px-5 py-4 dark:border-gray-800 dark:bg-gray-800/40">
                        <button type="button" @click="closePanel()"
                                class="inline-flex rounded-lg border border-gray-200 bg-white px-4 py-2 text-sm font-medium text-gray-700 shadow-xs hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                            Cancel
                        </button>
                        <button type="submit" :disabled="saving"
                                class="inline-flex items-center gap-1.5 rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-xs hover:bg-indigo-500 disabled:opacity-60">
                            <span x-text="saving ? 'Saving…' : (panelMode === 'create' ? 'Create account' : 'Update account')"></span>
                        </button>
                    </div>
                </form>
            </div>
        </div>
    </div>

    <script>
        function chartOfAccountsSpa(config) {
            return {
                accounts: config.accounts || [],
                accountTypes: config.accountTypes || {},
                accountCategories: config.accountCategories || {},
                reportPlacementHints: config.reportPlacementHints || {},
                storeUrl: config.storeUrl,
                csrfToken: config.csrfToken,
                canMutate: Boolean(config.canMutate),
                preserveJournalCountsOnSave: Boolean(config.preserveJournalCountsOnSave),
                businessEntityId: config.businessEntityId ? Number(config.businessEntityId) : null,
                businessEntityName: config.businessEntityName || '',
                parentAccounts: config.parentAccounts || [],
                categoryKeysByType: config.categoryKeysByType || {},
                ledgerBaseUrl: config.ledgerBaseUrl,
                ledgerStartDate: config.ledgerStartDate,
                ledgerEndDate: config.ledgerEndDate,
                ledgerScopeAll: Boolean(config.ledgerScopeAll),
                search: '',
                typeFilter: '',
                statusFilter: 'all',
                filtersOpen: false,
                sortColumn: 'account_code',
                sortDir: 'asc',
                panelOpen: false,
                panelMode: 'create',
                editingId: null,
                saving: false,
                toast: '',
                toastTone: 'success',
                toastTimer: null,
                formError: '',
                errors: {},
                form: {
                    account_code: '',
                    account_name: '',
                    account_type: '',
                    account_category: '',
                    parent_account_id: '',
                    description: '',
                    is_active: '1',
                },
                init() {
                    if (config.flashSuccess) {
                        this.showToast(config.flashSuccess, 'success');
                    }
                    if (config.flashError) {
                        this.showToast(config.flashError, 'error');
                    }
                    this.$watch('form.account_type', () => this.syncCategoryToType());
                    if (this.canMutate && config.openPanel === 'create') {
                        this.openCreate();
                    } else if (this.canMutate && config.openPanel === 'edit' && config.openAccountId) {
                        const account = this.accounts.find((item) => Number(item.id) === Number(config.openAccountId));
                        if (account) {
                            this.openEdit(account);
                        }
                    }
                },
                get hasActiveFilters() {
                    return this.search.trim() !== '' || this.typeFilter !== '' || this.statusFilter !== 'all';
                },
                get activeFilterCount() {
                    let count = 0;
                    if (this.search.trim() !== '') {
                        count += 1;
                    }
                    if (this.typeFilter !== '') {
                        count += 1;
                    }
                    if (this.statusFilter !== 'all') {
                        count += 1;
                    }
                    return count;
                },
                clearFilters() {
                    this.search = '';
                    this.typeFilter = '';
                    this.statusFilter = 'all';
                },
                get typeChips() {
                    const styles = {
                        asset: {
                            activeClass: 'bg-emerald-600 text-white ring-emerald-600',
                            idleClass: 'bg-emerald-50 text-emerald-800 ring-emerald-200 dark:bg-emerald-950/40 dark:text-emerald-200 dark:ring-emerald-900',
                        },
                        liability: {
                            activeClass: 'bg-rose-600 text-white ring-rose-600',
                            idleClass: 'bg-rose-50 text-rose-800 ring-rose-200 dark:bg-rose-950/40 dark:text-rose-200 dark:ring-rose-900',
                        },
                        equity: {
                            activeClass: 'bg-sky-600 text-white ring-sky-600',
                            idleClass: 'bg-sky-50 text-sky-800 ring-sky-200 dark:bg-sky-950/40 dark:text-sky-200 dark:ring-sky-900',
                        },
                        income: {
                            activeClass: 'bg-amber-600 text-white ring-amber-600',
                            idleClass: 'bg-amber-50 text-amber-900 ring-amber-200 dark:bg-amber-950/40 dark:text-amber-200 dark:ring-amber-900',
                        },
                        expense: {
                            activeClass: 'bg-gray-800 text-white ring-gray-800',
                            idleClass: 'bg-gray-100 text-gray-800 ring-gray-200 dark:bg-gray-800 dark:text-gray-200 dark:ring-gray-700',
                        },
                    };
                    return Object.entries(this.accountTypes).map(([key, label]) => ({
                        key,
                        label,
                        count: this.accounts.filter((account) => account.account_type === key).length,
                        ...(styles[key] || styles.expense),
                    }));
                },
                get parentOptions() {
                    const source = this.parentAccounts.length ? this.parentAccounts : this.accounts;
                    return source
                        .filter((account) => account.is_active !== false && Number(account.id) !== Number(this.editingId || 0))
                        .slice()
                        .sort((a, b) => String(a.account_code).localeCompare(String(b.account_code), undefined, { numeric: true }));
                },
                get categoryOptions() {
                    const keys = this.categoryKeysByType[this.form.account_type] || [];
                    return keys
                        .filter((key) => this.accountCategories[key])
                        .map((key) => [key, this.accountCategories[key]]);
                },
                get mustRemainActive() {
                    if (this.panelMode !== 'edit' || !this.editingId) {
                        return false;
                    }
                    const current = this.accounts.find((item) => Number(item.id) === Number(this.editingId));
                    return Boolean(current?.must_remain_active);
                },
                get panelScopeCopy() {
                    if (!this.businessEntityId) {
                        return 'Changes apply to the shared chart for all entities.';
                    }
                    if (this.panelMode === 'create') {
                        return 'This account is entity-only for ' + this.businessEntityName + '. It will not appear on the firm Chart of Accounts.';
                    }
                    const current = this.accounts.find((item) => Number(item.id) === Number(this.editingId));
                    if (current && current.scope === 'firm') {
                        return 'This is a firm account. Saving changes it for every company.';
                    }
                    return 'This account belongs only to ' + this.businessEntityName + '.';
                },
                get isSystemAccount() {
                    if (this.panelMode !== 'edit' || !this.editingId) {
                        return false;
                    }
                    const current = this.accounts.find((item) => Number(item.id) === Number(this.editingId));
                    return Boolean(current?.is_system_account);
                },
                get reportPlacementHint() {
                    const category = this.form.account_category;
                    if (!category) {
                        return '';
                    }
                    return this.reportPlacementHints[category] || '';
                },
                get filteredAccounts() {
                    const q = this.search.trim().toLowerCase();
                    let rows = this.accounts.filter((account) => {
                        if (this.typeFilter && account.account_type !== this.typeFilter) {
                            return false;
                        }
                        if (this.statusFilter === 'active' && !account.is_active) {
                            return false;
                        }
                        if (this.statusFilter === 'inactive' && account.is_active) {
                            return false;
                        }
                        if (!q) {
                            return true;
                        }
                        return [account.account_code, account.account_name, account.description || '', account.parent_account_code || '', account.parent_account_name || '']
                            .join(' ')
                            .toLowerCase()
                            .includes(q);
                    });

                    const column = this.sortColumn;
                    const dir = this.sortDir === 'asc' ? 1 : -1;
                    rows = rows.slice().sort((a, b) => {
                        let left = a[column];
                        let right = b[column];
                        if (typeof left === 'number' || typeof right === 'number') {
                            return ((Number(left) || 0) - (Number(right) || 0)) * dir;
                        }
                        left = String(left ?? '').toLowerCase();
                        right = String(right ?? '').toLowerCase();
                        return left.localeCompare(right, undefined, { numeric: true }) * dir;
                    });

                    return rows;
                },
                toggleSort(column) {
                    if (this.sortColumn === column) {
                        this.sortDir = this.sortDir === 'asc' ? 'desc' : 'asc';
                        return;
                    }
                    this.sortColumn = column;
                    this.sortDir = 'asc';
                },
                sortIndicator(column) {
                    if (this.sortColumn !== column) {
                        return '';
                    }
                    return this.sortDir === 'asc' ? '↑' : '↓';
                },
                syncCategoryToType() {
                    const allowed = this.categoryKeysByType[this.form.account_type] || [];
                    if (this.form.account_category && !allowed.includes(this.form.account_category)) {
                        this.form.account_category = '';
                    }
                },
                ledgerUrl(account) {
                    const url = new URL(this.ledgerBaseUrl, window.location.origin);
                    if (this.ledgerScopeAll) {
                        url.searchParams.set('scope', 'all');
                    }
                    url.searchParams.append('account_ids[]', String(account.id));
                    url.searchParams.set('start_date', this.ledgerStartDate);
                    url.searchParams.set('end_date', this.ledgerEndDate);
                    return url.toString();
                },
                typeBadgeClass(type) {
                    return {
                        asset: 'bg-emerald-50 text-emerald-800 ring-emerald-200 dark:bg-emerald-950/50 dark:text-emerald-200 dark:ring-emerald-900',
                        liability: 'bg-rose-50 text-rose-800 ring-rose-200 dark:bg-rose-950/50 dark:text-rose-200 dark:ring-rose-900',
                        equity: 'bg-sky-50 text-sky-800 ring-sky-200 dark:bg-sky-950/50 dark:text-sky-200 dark:ring-sky-900',
                        income: 'bg-amber-50 text-amber-900 ring-amber-200 dark:bg-amber-950/50 dark:text-amber-200 dark:ring-amber-900',
                        expense: 'bg-gray-100 text-gray-800 ring-gray-200 dark:bg-gray-800 dark:text-gray-200 dark:ring-gray-700',
                    }[type] || 'bg-gray-100 text-gray-800 ring-gray-200 dark:bg-gray-800 dark:text-gray-200 dark:ring-gray-700';
                },
                blankForm() {
                    return {
                        account_code: '',
                        account_name: '',
                        account_type: '',
                        account_category: '',
                        parent_account_id: '',
                        description: '',
                        is_active: '1',
                    };
                },
                openCreate() {
                    if (! this.canMutate) {
                        return;
                    }
                    this.panelMode = 'create';
                    this.editingId = null;
                    this.form = this.blankForm();
                    this.errors = {};
                    this.formError = '';
                    this.panelOpen = true;
                    this.replaceUrl({ panel: 'create' });
                },
                openEdit(account) {
                    if (! this.canMutate) {
                        return;
                    }
                    this.panelMode = 'edit';
                    this.editingId = account.id;
                    this.form = {
                        account_code: account.account_code || '',
                        account_name: account.account_name || '',
                        account_type: account.account_type || '',
                        account_category: account.account_category || '',
                        parent_account_id: account.parent_account_id ? String(account.parent_account_id) : '',
                        description: account.description || '',
                        is_active: account.is_active ? '1' : '0',
                    };
                    this.errors = {};
                    this.formError = '';
                    this.panelOpen = true;
                    this.replaceUrl({ panel: 'edit', account: account.id });
                },
                closePanel() {
                    this.panelOpen = false;
                    this.editingId = null;
                    this.errors = {};
                    this.formError = '';
                    this.replaceUrl({});
                },
                replaceUrl(params) {
                    const url = new URL(window.location.href);
                    url.searchParams.delete('panel');
                    url.searchParams.delete('account');
                    Object.entries(params).forEach(([key, value]) => {
                        if (value !== null && value !== undefined && value !== '') {
                            url.searchParams.set(key, String(value));
                        }
                    });
                    window.history.replaceState({}, '', url.toString());
                },
                showToast(message, tone = 'success') {
                    this.toast = message;
                    this.toastTone = tone;
                    if (this.toastTimer) {
                        clearTimeout(this.toastTimer);
                    }
                    this.toastTimer = setTimeout(() => {
                        this.toast = '';
                    }, 4000);
                },
                async saveAccount() {
                    this.saving = true;
                    this.errors = {};
                    this.formError = '';

                    const payload = {
                        account_code: this.form.account_code,
                        account_name: this.form.account_name,
                        account_type: this.form.account_type,
                        account_category: this.form.account_category,
                        parent_account_id: this.form.parent_account_id || null,
                        description: this.form.description || null,
                    };

                    let url = this.storeUrl;
                    let method = 'POST';
                    if (this.panelMode === 'edit') {
                        const current = this.accounts.find((item) => Number(item.id) === Number(this.editingId));
                        if (!current) {
                            this.formError = 'Account no longer exists.';
                            this.saving = false;
                            return;
                        }
                        url = current.update_url;
                        method = 'PUT';
                        payload.is_active = this.form.is_active;
                    } else if (this.businessEntityId) {
                        payload.business_entity_id = this.businessEntityId;
                    }

                    try {
                        const response = await fetch(url, {
                            method,
                            headers: {
                                'Content-Type': 'application/json',
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': this.csrfToken,
                                'X-Requested-With': 'XMLHttpRequest',
                            },
                            credentials: 'same-origin',
                            body: JSON.stringify(payload),
                        });

                        const data = await response.json().catch(() => ({}));

                        if (!response.ok) {
                            if (data.errors) {
                                this.errors = Object.fromEntries(
                                    Object.entries(data.errors).map(([key, messages]) => [key, Array.isArray(messages) ? messages[0] : messages])
                                );
                            }
                            this.formError = data.message || 'Could not save account.';
                            return;
                        }

                        if (data.account) {
                            const index = this.accounts.findIndex((item) => Number(item.id) === Number(data.account.id));
                            if (index >= 0) {
                                if (this.preserveJournalCountsOnSave) {
                                    data.account.journal_lines_count = this.accounts[index].journal_lines_count;
                                }
                                this.accounts.splice(index, 1, data.account);
                            } else {
                                if (this.preserveJournalCountsOnSave) {
                                    data.account.journal_lines_count = 0;
                                }
                                this.accounts.push(data.account);
                            }
                            this.upsertParentAccount(data.account);
                        }

                        this.showToast(data.message || 'Saved.');
                        this.closePanel();
                    } catch (e) {
                        this.formError = 'Network error while saving.';
                    } finally {
                        this.saving = false;
                    }
                },
                upsertParentAccount(account) {
                    if (!account || account.is_active === false) {
                        this.parentAccounts = this.parentAccounts.filter((item) => Number(item.id) !== Number(account?.id));
                        return;
                    }
                    const option = {
                        id: account.id,
                        account_code: account.account_code,
                        account_name: account.account_name,
                        business_entity_id: account.business_entity_id,
                        is_active: true,
                    };
                    const index = this.parentAccounts.findIndex((item) => Number(item.id) === Number(account.id));
                    if (index >= 0) {
                        this.parentAccounts.splice(index, 1, option);
                    } else {
                        this.parentAccounts.push(option);
                    }
                },
                async confirmDelete(account) {
                    if (!account.can_delete) {
                        return;
                    }
                    const confirmed = typeof window.showWorkspaceConfirm === 'function'
                        ? await window.showWorkspaceConfirm({
                            title: 'Delete account',
                            message: 'Delete ' + account.account_code + ' ' + account.account_name + '? This cannot be undone.',
                            confirmText: 'Delete',
                            cancelText: 'Cancel',
                            variant: 'danger',
                        })
                        : window.confirm('Delete this account? This cannot be undone.');
                    if (!confirmed) {
                        return;
                    }

                    try {
                        const response = await fetch(account.destroy_url, {
                            method: 'DELETE',
                            headers: {
                                'Accept': 'application/json',
                                'X-CSRF-TOKEN': this.csrfToken,
                                'X-Requested-With': 'XMLHttpRequest',
                            },
                            credentials: 'same-origin',
                        });
                        const data = await response.json().catch(() => ({}));
                        if (!response.ok) {
                            this.showToast(data.message || 'Could not delete account.', 'error');
                            return;
                        }
                        this.accounts = this.accounts.filter((item) => Number(item.id) !== Number(account.id));
                        this.parentAccounts = this.parentAccounts.filter((item) => Number(item.id) !== Number(account.id));
                        this.showToast(data.message || 'Deleted.');
                    } catch (e) {
                        this.showToast('Network error while deleting.', 'error');
                    }
                },
            };
        }
    </script>
</x-app-layout>
