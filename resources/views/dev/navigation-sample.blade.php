@php
    $currentMenus = [
        [
            'label' => 'Dashboard',
            'items' => [],
        ],
        [
            'label' => 'Entities',
            'items' => [
                ['label' => 'Business entities', 'hint' => 'Company, trust, and ASIC records'],
                ['label' => 'Assets', 'hint' => 'Properties, cars, and other assets'],
                ['label' => 'Persons', 'hint' => 'Directors, trustees, and shareholders'],
                ['label' => 'ATO lodgements', 'hint' => 'Tax returns, BAS, and ASIC status'],
            ],
        ],
        [
            'label' => 'Accounting',
            'items' => [
                ['label' => 'Bank accounts', 'hint' => 'Account list, statements, and reconcile'],
                ['label' => 'Transactions', 'hint' => 'Income and expenses across entities'],
                ['label' => 'Invoices', 'hint' => 'Rent and other invoices owed to you'],
                ['label' => 'Chart of accounts', 'hint' => 'The books structure'],
                ['label' => 'Vendors', 'hint' => 'Payees used on transactions'],
            ],
        ],
        ['label' => 'Bank overview', 'items' => []],
        ['label' => 'Bills & tasks', 'items' => []],
        ['label' => 'Emails', 'items' => []],
        ['label' => 'Reports', 'items' => []],
        ['label' => 'Portfolio', 'items' => []],
    ];

    $proposedMenus = [
        ['label' => 'Dashboard', 'items' => []],
        ['label' => 'Invoices', 'items' => []],
        ['label' => 'Bills & tasks', 'items' => []],
        ['label' => 'Bank overview', 'items' => []],
        [
            'label' => 'Accounting',
            'items' => [
                ['label' => 'Bank accounts', 'hint' => 'Account list, statements, and reconcile'],
                ['label' => 'Transactions', 'hint' => 'Income and expenses across entities'],
                ['label' => 'Chart of accounts', 'hint' => 'The books structure'],
                ['label' => 'Journal entries', 'hint' => 'Manual journals and opening balances'],
                ['label' => 'Vendors', 'hint' => 'Payees used on transactions'],
            ],
        ],
        [
            'label' => 'Tax',
            'items' => [
                ['label' => 'GST', 'hint' => 'BAS worksheet by quarter or year'],
                ['label' => 'ATO lodgements', 'hint' => 'Tax returns, BAS, and ASIC status'],
            ],
        ],
        [
            'label' => 'Reports',
            'items' => [
                ['label' => 'Entity summary', 'hint' => 'Cross-entity sales, tax, profit, and loans'],
                ['label' => 'Profit & loss', 'hint' => 'Income and expenses for a period'],
                ['label' => 'Balance sheet', 'hint' => 'Assets, liabilities, and equity'],
                ['label' => 'Cash flow', 'hint' => 'Operating, investing, and financing'],
                ['label' => 'Account transactions', 'hint' => 'Line-level movements by account'],
                ['label' => 'All reports', 'hint' => 'The current reports page'],
            ],
        ],
        [
            'label' => 'Entities',
            'items' => [
                ['label' => 'Business entities', 'hint' => 'Company, trust, and ASIC records'],
                ['label' => 'Assets', 'hint' => 'Properties, cars, and other assets'],
                ['label' => 'Persons', 'hint' => 'Directors, trustees, and shareholders'],
            ],
        ],
        ['label' => 'Portfolio', 'items' => []],
        ['label' => 'Emails', 'items' => []],
    ];

    $xeroMenus = [
        ['label' => 'Dashboard', 'items' => []],
        [
            'label' => 'Invoices',
            'items' => [
                ['label' => 'Invoices', 'hint' => 'Money owed to you'],
            ],
        ],
        [
            'label' => 'Bills',
            'items' => [
                ['label' => 'Unpaid bills', 'hint' => 'Would hide reminders and ASIC dates'],
            ],
        ],
        [
            'label' => 'Tax',
            'items' => [
                ['label' => 'GST', 'hint' => 'BAS worksheet'],
                ['label' => 'ATO lodgements', 'hint' => 'Lodgement status'],
            ],
        ],
        [
            'label' => 'Accounting',
            'items' => [
                ['label' => 'Bank accounts', 'hint' => 'Books and bank setup'],
                ['label' => 'Chart of accounts', 'hint' => 'Account list'],
                ['label' => 'Journal entries', 'hint' => 'Manual journals'],
            ],
        ],
        [
            'label' => 'Contacts',
            'items' => [
                ['label' => 'Persons', 'hint' => 'Directors and trustees'],
                ['label' => 'Vendors', 'hint' => 'Payees'],
            ],
        ],
        [
            'label' => 'Reports',
            'items' => [
                ['label' => 'Profit & loss', 'hint' => 'Usual reports'],
                ['label' => 'Balance sheet', 'hint' => 'Usual reports'],
            ],
        ],
        ['label' => 'Entities', 'items' => []],
        ['label' => 'Portfolio', 'items' => []],
        ['label' => 'Emails', 'items' => []],
        ['label' => 'Bank overview', 'items' => []],
    ];

    $jobs = [
        [
            'id' => 'invoices',
            'title' => 'Open invoices',
            'why' => 'Daily money in. Rent invoices live here.',
            'current' => ['Accounting', 'Invoices'],
            'proposed' => ['Invoices'],
            'href' => route('invoices.index'),
        ],
        [
            'id' => 'bills',
            'title' => 'See unpaid bills',
            'why' => 'Already one click. The page also holds reminders and due dates.',
            'current' => ['Bills & tasks'],
            'proposed' => ['Bills & tasks'],
            'href' => route('bills-tasks.index', ['tab' => 'unpaid']),
        ],
        [
            'id' => 'gst',
            'title' => 'Prepare GST / BAS',
            'why' => 'GST figures and lodgement status belong together.',
            'current' => ['Reports', 'GST card'],
            'proposed' => ['Tax', 'GST'],
            'href' => route('financial-reports.gst'),
        ],
        [
            'id' => 'ato',
            'title' => 'Check ATO lodgements',
            'why' => 'Today this sits under Entities, away from GST.',
            'current' => ['Entities', 'ATO lodgements'],
            'proposed' => ['Tax', 'ATO lodgements'],
            'href' => route('financial-reports.ato-lodgements'),
        ],
        [
            'id' => 'pnl',
            'title' => 'Open profit & loss',
            'why' => 'A Reports menu skips the reports page.',
            'current' => ['Reports', 'Profit & loss card'],
            'proposed' => ['Reports', 'Profit & loss'],
            'href' => route('financial-reports.profit-loss'),
        ],
        [
            'id' => 'journals',
            'title' => 'Open journal entries',
            'why' => 'Journals are bookkeeping, so they fit under Accounting.',
            'current' => ['Reports', 'Journal entries card'],
            'proposed' => ['Accounting', 'Journal entries'],
            'href' => route('financial-reports.journal-entries.index'),
        ],
        [
            'id' => 'vendors',
            'title' => 'Find a vendor',
            'why' => 'Vendors stay with Accounting. A Contacts menu is optional.',
            'current' => ['Accounting', 'Vendors'],
            'proposed' => ['Accounting', 'Vendors'],
            'href' => route('vendors.index'),
        ],
        [
            'id' => 'persons',
            'title' => 'Find a director or trustee',
            'why' => 'Persons stay under Entities because they hold roles and ASIC dates.',
            'current' => ['Entities', 'Persons'],
            'proposed' => ['Entities', 'Persons'],
            'href' => route('persons.index'),
        ],
    ];

    $reviews = [
        [
            'title' => 'Put Invoices on the top bar',
            'verdict' => 'Take',
            'tone' => 'take',
            'detail' => 'Invoices currently sit under Accounting, so they take two clicks. A top-level Invoices link puts money in next to Bills & tasks.',
        ],
        [
            'title' => 'Rename Bills & tasks to Bills',
            'verdict' => 'Leave',
            'tone' => 'leave',
            'detail' => 'Unpaid bills are already one click away. The same page also holds reminders, ASIC dates, and asset due dates such as rego and council rates.',
        ],
        [
            'title' => 'Give Tax its own menu',
            'verdict' => 'Take',
            'tone' => 'take',
            'detail' => 'GST is under Reports and ATO lodgements are under Entities. A Tax menu keeps the BAS work in one place. The lodgements page also tracks tax returns and ASIC.',
        ],
        [
            'title' => 'Keep Accounting for the books',
            'verdict' => 'Take',
            'tone' => 'take',
            'detail' => 'Bank accounts, transactions, chart of accounts, and journals belong together. Journal entries currently sit only on the reports page. Vendors can stay here.',
        ],
        [
            'title' => 'One Contacts menu',
            'verdict' => 'Skip for now',
            'tone' => 'skip',
            'detail' => 'Persons are directors, trustees, and shareholders. Vendors are payees. Tenants live on each asset. Combining the lists would still take two clicks.',
        ],
        [
            'title' => 'Reports menu with usual reports',
            'verdict' => 'Take',
            'tone' => 'take',
            'detail' => 'Profit and loss, balance sheet, and cash flow can open from the menu. Aged receivables and payables do not exist yet, so they cannot be linked.',
        ],
        [
            'title' => 'Entity switcher in the header',
            'verdict' => 'Later',
            'tone' => 'later',
            'detail' => 'This would save the most time across 35 entities. Each page currently has its own filter, and some pages have none. Try the sample switcher below to see the idea.',
        ],
    ];
@endphp

<x-app-layout :skip-workspace-panels="true">
    <div
        class="w-full px-4 sm:px-6 lg:px-8 py-8 space-y-8"
        data-navigation-sample
        x-data="{
            layout: 'proposed',
            jobId: 'invoices',
            entityId: '',
            entityQuery: '',
            openMenu: null,
            previewTitle: 'Click a menu item above',
            previewHint: 'The live app is unchanged. This bar is only a preview.',
            previewHref: null,
            menus: {
                current: {{ Js::from($currentMenus) }},
                proposed: {{ Js::from($proposedMenus) }},
                xero: {{ Js::from($xeroMenus) }},
            },
            jobs: {{ Js::from($jobs) }},
            entities: {{ Js::from($entities->map(fn ($entity) => [
                'id' => (string) $entity->id,
                'name' => $entity->legal_name,
                'type' => $entity->entity_type,
            ])->values()) }},
            get activeMenus() {
                return this.menus[this.layout] ?? this.menus.proposed;
            },
            get activeJob() {
                return this.jobs.find((job) => job.id === this.jobId) ?? this.jobs[0];
            },
            get selectedEntity() {
                return this.entities.find((entity) => entity.id === this.entityId) ?? null;
            },
            get filteredEntities() {
                const query = this.entityQuery.trim().toLowerCase();
                if (query === '') {
                    return this.entities;
                }
                return this.entities.filter((entity) => entity.name.toLowerCase().includes(query) || (entity.type ?? '').toLowerCase().includes(query));
            },
            setLayout(layout) {
                this.layout = layout;
                this.openMenu = null;
                this.previewTitle = 'Click a menu item above';
                this.previewHint = 'The live app is unchanged. This bar is only a preview.';
                this.previewHref = null;
            },
            chooseItem(menuLabel, item) {
                this.openMenu = null;
                this.previewTitle = item ? item.label : menuLabel;
                this.previewHint = item ? item.hint : 'This would open the ' + menuLabel + ' page.';
                const job = this.jobs.find((entry) => entry.title.toLowerCase().includes((item ? item.label : menuLabel).toLowerCase()) || (item && entry.proposed.includes(item.label)));
                this.previewHref = job ? job.href : null;
            },
            pathFor(kind) {
                return kind === 'current' ? this.activeJob.current : this.activeJob.proposed;
            }
        }"
    >
        <div class="rounded-xl border border-amber-200 bg-amber-50 p-4 text-sm text-amber-900 dark:border-amber-900/50 dark:bg-amber-950/30 dark:text-amber-100">
            <p class="font-semibold">Sample preview only</p>
            <p class="mt-1 text-amber-800 dark:text-amber-200/90">
                The recommended bar is now the live top bar. This page still shows the earlier layouts for comparison.
                Entity names come from your current list. No records are changed.
            </p>
        </div>

        <div class="flex flex-col gap-4 lg:flex-row lg:items-end lg:justify-between">
            <div class="max-w-3xl">
                <p class="text-xs font-semibold uppercase tracking-wider text-indigo-600 dark:text-indigo-400">Navigation sample</p>
                <h1 class="mt-2 text-3xl font-bold text-gray-900 dark:text-gray-100">Current bar and a practical first cut</h1>
                <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">
                    Xero groups the top bar around daily money jobs. This sample keeps your Entities, Portfolio, Emails, Bank overview, and Bills &amp; tasks names, and moves the jobs you open most often.
                </p>
            </div>
            <a
                href="{{ route('dashboard') }}"
                class="inline-flex shrink-0 items-center justify-center whitespace-nowrap rounded-lg border border-gray-300 bg-white px-4 py-2 text-sm font-semibold text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700"
            >
                Back to dashboard
            </a>
        </div>

        <section class="space-y-3" aria-labelledby="review-heading">
            <h2 id="review-heading" class="text-lg font-semibold text-gray-900 dark:text-gray-100">Review of the Xero ideas</h2>
            <div class="grid grid-cols-1 gap-3 lg:grid-cols-2">
                @foreach ($reviews as $review)
                    <article class="rounded-2xl border border-gray-200 bg-white p-4 shadow-xs dark:border-gray-700 dark:bg-gray-800">
                        <div class="flex items-start justify-between gap-3">
                            <h3 class="text-sm font-semibold text-gray-900 dark:text-gray-100">{{ $review['title'] }}</h3>
                            <span @class([
                                'shrink-0 rounded-full px-2 py-0.5 text-xs font-semibold',
                                'bg-emerald-50 text-emerald-700 dark:bg-emerald-950/50 dark:text-emerald-300' => $review['tone'] === 'take',
                                'bg-gray-100 text-gray-700 dark:bg-gray-700 dark:text-gray-200' => $review['tone'] === 'leave',
                                'bg-amber-50 text-amber-800 dark:bg-amber-950/50 dark:text-amber-200' => $review['tone'] === 'skip',
                                'bg-indigo-50 text-indigo-700 dark:bg-indigo-950/50 dark:text-indigo-300' => $review['tone'] === 'later',
                            ])>{{ $review['verdict'] }}</span>
                        </div>
                        <p class="mt-2 text-sm text-gray-600 dark:text-gray-400">{{ $review['detail'] }}</p>
                    </article>
                @endforeach
            </div>
        </section>

        <section class="space-y-4" aria-labelledby="preview-heading">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div>
                    <h2 id="preview-heading" class="text-lg font-semibold text-gray-900 dark:text-gray-100">Try the top bar</h2>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Switch layouts, then click a menu. Dropdowns open in the preview only.</p>
                </div>
                <div class="flex flex-wrap gap-2" data-navigation-layout-switcher>
                    <button type="button" class="rounded-lg px-3 py-2 text-sm font-semibold" :class="layout === 'current' ? 'bg-gray-900 text-white dark:bg-white dark:text-gray-900' : 'border border-gray-300 bg-white text-gray-700 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200'" @click="setLayout('current')">Current</button>
                    <button type="button" class="rounded-lg px-3 py-2 text-sm font-semibold" :class="layout === 'proposed' ? 'bg-indigo-600 text-white' : 'border border-gray-300 bg-white text-gray-700 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200'" @click="setLayout('proposed')">Recommended</button>
                    <button type="button" class="rounded-lg px-3 py-2 text-sm font-semibold" :class="layout === 'xero' ? 'bg-gray-900 text-white dark:bg-white dark:text-gray-900' : 'border border-gray-300 bg-white text-gray-700 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200'" @click="setLayout('xero')">Fuller Xero-style</button>
                </div>
            </div>

            <div class="overflow-visible rounded-2xl border border-gray-200 bg-white shadow-xs dark:border-gray-700 dark:bg-gray-900" data-navigation-preview-bar>
                <div class="flex flex-wrap items-center gap-1 border-b border-gray-200 px-3 py-2 dark:border-gray-700">
                    <template x-for="menu in activeMenus" :key="layout + '-' + menu.label">
                        <div class="relative">
                            <button
                                type="button"
                                class="inline-flex items-center gap-1 rounded-lg px-2.5 py-2 text-sm font-medium text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-gray-800"
                                @click="menu.items.length ? (openMenu = openMenu === menu.label ? null : menu.label) : chooseItem(menu.label, null)"
                            >
                                <span x-text="menu.label"></span>
                                <span x-show="menu.items.length" class="text-xs opacity-60">▾</span>
                            </button>
                            <div
                                x-show="openMenu === menu.label"
                                x-cloak
                                @click.outside="openMenu = null"
                                class="absolute left-0 z-20 mt-1 w-64 rounded-md bg-white py-1 shadow-lg ring-1 ring-black/5 dark:bg-gray-800"
                            >
                                <template x-for="item in menu.items" :key="item.label">
                                    <button type="button" class="block w-full px-4 py-2 text-left text-sm text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-gray-700" @click="chooseItem(menu.label, item)">
                                        <span class="font-medium" x-text="item.label"></span>
                                        <span class="mt-0.5 block text-xs text-gray-500 dark:text-gray-400" x-text="item.hint"></span>
                                    </button>
                                </template>
                            </div>
                        </div>
                    </template>

                    <div class="relative ml-auto" data-navigation-entity-switcher>
                        <button
                            type="button"
                            class="inline-flex max-w-[16rem] items-center gap-2 rounded-lg border border-gray-300 bg-gray-50 px-3 py-2 text-sm font-medium text-gray-800 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-100"
                            @click="openMenu = openMenu === 'entity' ? null : 'entity'"
                        >
                            <span class="truncate" x-text="selectedEntity ? selectedEntity.name : 'All entities'"></span>
                            <span class="text-xs opacity-60">▾</span>
                        </button>
                        <div
                            x-show="openMenu === 'entity'"
                            x-cloak
                            @click.outside="openMenu = null"
                            class="absolute right-0 z-20 mt-1 w-96 rounded-md bg-white p-2 shadow-lg ring-1 ring-black/5 dark:bg-gray-800"
                        >
                            <input
                                type="search"
                                x-model="entityQuery"
                                placeholder="Search entities"
                                class="mb-2 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100"
                            >
                            <button type="button" class="block w-full rounded-md px-3 py-2 text-left text-sm hover:bg-gray-100 dark:hover:bg-gray-700" @click="entityId = ''; openMenu = null">All entities</button>
                            <div class="max-h-64 overflow-y-auto">
                                <template x-for="entity in filteredEntities" :key="entity.id">
                                    <button type="button" class="block w-full rounded-md px-3 py-2 text-left text-sm hover:bg-gray-100 dark:hover:bg-gray-700" @click="entityId = entity.id; openMenu = null">
                                        <span class="block truncate font-medium" x-text="entity.name"></span>
                                        <span class="mt-0.5 block text-xs text-gray-500" x-text="entity.type"></span>
                                    </button>
                                </template>
                            </div>
                        </div>
                    </div>
                </div>

                <div class="grid gap-4 p-4 lg:grid-cols-[minmax(0,1fr)_18rem]">
                    <div class="rounded-xl border border-dashed border-gray-300 bg-gray-50 p-4 dark:border-gray-600 dark:bg-gray-950/40" data-navigation-preview-panel>
                        <p class="text-xs font-semibold uppercase tracking-wider text-gray-500">Preview result</p>
                        <h3 class="mt-2 text-xl font-semibold text-gray-900 dark:text-gray-100" x-text="previewTitle"></h3>
                        <p class="mt-1 text-sm text-gray-600 dark:text-gray-400" x-text="previewHint"></p>
                        <p class="mt-3 text-sm text-gray-700 dark:text-gray-300">
                            Showing
                            <span class="font-semibold" x-text="selectedEntity ? selectedEntity.name : 'all entities'"></span><span x-show="layout !== 'current'"> if the header switcher were live.</span><span x-show="layout === 'current'">. The current app does not keep one entity across pages.</span>
                        </p>
                        <a
                            x-show="previewHref"
                            :href="previewHref"
                            class="mt-4 inline-flex rounded-lg bg-indigo-600 px-3 py-2 text-sm font-semibold text-white hover:bg-indigo-500"
                        >
                            Open the real page
                        </a>
                    </div>
                    <div class="rounded-xl border border-gray-200 p-4 text-sm text-gray-600 dark:border-gray-700 dark:text-gray-400">
                        <p class="mb-2 text-xs text-amber-700 dark:text-amber-300" x-show="layout !== 'current'">This preview wraps onto a second line when the bar is crowded. A live change would need a More menu on smaller screens.</p>
                        <p class="font-semibold text-gray-900 dark:text-gray-100" x-text="layout === 'current' ? 'Current grouping' : (layout === 'proposed' ? 'Recommended grouping' : 'Fuller Xero-style grouping')"></p>
                        <p class="mt-2" x-show="layout === 'current'">Invoices, vendors, and the chart of accounts share Accounting. GST is on the reports page. ATO lodgements sit under Entities.</p>
                        <p class="mt-2" x-show="layout === 'proposed'">Invoices is one click. Tax holds GST and lodgements. Accounting keeps the books. Bills &amp; tasks, Bank overview, Entities, Portfolio, and Emails stay.</p>
                        <p class="mt-2" x-show="layout === 'xero'">This version also adds Contacts and renames Bills &amp; tasks. It is closer to Xero, and it hides work this app already does.</p>
                    </div>
                </div>
            </div>
        </section>

        <section class="space-y-4" aria-labelledby="jobs-heading">
            <div>
                <h2 id="jobs-heading" class="text-lg font-semibold text-gray-900 dark:text-gray-100">Click a daily job</h2>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Each card shows the path today and the path in the recommended bar.</p>
            </div>
            <div class="grid grid-cols-1 gap-3 md:grid-cols-2 xl:grid-cols-4">
                <template x-for="job in jobs" :key="job.id">
                    <button
                        type="button"
                        class="rounded-2xl border p-4 text-left shadow-xs"
                        :class="jobId === job.id ? 'border-indigo-400 bg-indigo-50 dark:border-indigo-500 dark:bg-indigo-950/30' : 'border-gray-200 bg-white dark:border-gray-700 dark:bg-gray-800'"
                        @click="jobId = job.id"
                    >
                        <p class="text-sm font-semibold text-gray-900 dark:text-gray-100" x-text="job.title"></p>
                        <p class="mt-1 text-xs text-gray-500 dark:text-gray-400" x-text="job.why"></p>
                    </button>
                </template>
            </div>

            <div class="grid grid-cols-1 gap-4 lg:grid-cols-2" data-navigation-job-paths>
                <article class="rounded-2xl border border-gray-200 bg-white p-5 dark:border-gray-700 dark:bg-gray-800">
                    <p class="text-xs font-semibold uppercase tracking-wider text-gray-500">Today</p>
                    <ol class="mt-3 flex flex-wrap items-center gap-2">
                        <template x-for="(step, index) in pathFor('current')" :key="'current-' + step">
                            <li class="flex items-center gap-2">
                                <span class="rounded-lg bg-gray-100 px-2.5 py-1 text-sm font-medium text-gray-800 dark:bg-gray-700 dark:text-gray-100" x-text="step"></span>
                                <span x-show="index < pathFor('current').length - 1" class="text-gray-400">→</span>
                            </li>
                        </template>
                    </ol>
                    <p class="mt-3 text-sm text-gray-600 dark:text-gray-400" x-text="pathFor('current').length + (pathFor('current').length === 1 ? ' click' : ' clicks')"></p>
                </article>
                <article class="rounded-2xl border border-indigo-200 bg-white p-5 dark:border-indigo-800 dark:bg-gray-800">
                    <p class="text-xs font-semibold uppercase tracking-wider text-indigo-600 dark:text-indigo-400">Recommended</p>
                    <ol class="mt-3 flex flex-wrap items-center gap-2">
                        <template x-for="(step, index) in pathFor('proposed')" :key="'proposed-' + step">
                            <li class="flex items-center gap-2">
                                <span class="rounded-lg bg-indigo-50 px-2.5 py-1 text-sm font-medium text-indigo-800 dark:bg-indigo-950/50 dark:text-indigo-200" x-text="step"></span>
                                <span x-show="index < pathFor('proposed').length - 1" class="text-indigo-300">→</span>
                            </li>
                        </template>
                    </ol>
                    <p class="mt-3 text-sm text-gray-600 dark:text-gray-400" x-text="pathFor('proposed').length + (pathFor('proposed').length === 1 ? ' click' : ' clicks')"></p>
                    <a :href="activeJob.href" class="mt-4 inline-flex text-sm font-semibold text-indigo-600 hover:underline">Open the current page</a>
                </article>
            </div>
            <div class="flex flex-wrap gap-3 text-sm">
                <a href="{{ route('invoices.index') }}" class="font-semibold text-indigo-600 hover:underline">Open invoices</a>
                <a href="{{ route('bills-tasks.index', ['tab' => 'unpaid']) }}" class="font-semibold text-indigo-600 hover:underline">Open unpaid bills</a>
                <a href="{{ route('financial-reports.gst') }}" class="font-semibold text-indigo-600 hover:underline">Open GST</a>
                <a href="{{ route('financial-reports.ato-lodgements') }}" class="font-semibold text-indigo-600 hover:underline">Open ATO lodgements</a>
            </div>
        </section>
    </div>
</x-app-layout>
