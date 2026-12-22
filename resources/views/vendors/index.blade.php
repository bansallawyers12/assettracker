<x-app-layout>
    <div
        class="vendors-workspace py-8"
        data-workspace-url="{{ route('vendors.workspace') }}"
        data-create-form-url="{{ route('vendors.form.create') }}"
        data-edit-form-url-template="{{ url('/vendors/__ID__/form/edit') }}"
        data-destroy-url-template="{{ url('/vendors/__ID__') }}"
        data-merge-url-template="{{ url('/vendors/__ID__/merge') }}"
        data-open-panel="{{ request('panel') }}"
        data-open-vendor-id="{{ request('vendor') }}"
    >
        <div class="w-full space-y-6 px-4 sm:px-6 lg:px-8">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                <div class="min-w-0">
                    <h1 class="text-3xl font-bold text-gray-900 dark:text-gray-100">{{ __('Vendors') }}</h1>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                        {{ __('Supplier records used on expenses and bills. Edit a vendor here and linked transactions update everywhere.') }}
                    </p>
                </div>
                @can('create', \App\Models\BusinessEntity::class)
                    <button
                        type="button"
                        data-vendor-action="create"
                        class="inline-flex shrink-0 items-center gap-1.5 whitespace-nowrap rounded-lg bg-indigo-600 px-4 py-2 text-sm font-semibold text-white shadow-xs hover:bg-indigo-500"
                    >
                        <x-lucide-plus class="h-4 w-4" aria-hidden="true" />
                        {{ __('Add Vendor') }}
                    </button>
                @endcan
            </div>

            @if (session('success'))
                <div class="rounded-lg border border-green-400 bg-green-100 px-4 py-3 text-green-800 dark:border-green-700 dark:bg-green-900/30 dark:text-green-200" role="status">
                    {{ session('success') }}
                </div>
            @endif
            @if (session('error'))
                <div class="rounded-lg border border-red-400 bg-red-100 px-4 py-3 text-red-800 dark:border-red-700 dark:bg-red-900/30 dark:text-red-200" role="alert">
                    {{ session('error') }}
                </div>
            @endif

            <div data-vendors-unlinked>
                @include('vendors.partials.unlinked', [
                    'unlinkedGroups' => $unlinkedGroups,
                    'vendors' => $vendorOptions,
                    'unlinkedSort' => $unlinkedSort,
                    'searchQuery' => $searchQuery,
                ])
            </div>

            <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-xs dark:border-gray-700 dark:bg-gray-900">
                <div class="flex flex-col gap-3 border-b border-gray-100 px-5 py-4 dark:border-gray-800 lg:flex-row lg:items-center lg:justify-between">
                    <div>
                        <h2 class="text-sm font-semibold text-gray-900 dark:text-white">{{ __('Vendor list') }}</h2>
                        <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">{{ __('Search by name, contact, email, phone, or ABN.') }}</p>
                    </div>
                    <div class="flex flex-col gap-2 sm:flex-row sm:items-center">
                        <form method="GET" action="{{ route('vendors.index') }}" class="flex min-w-0 flex-1 items-center gap-2" data-vendors-search>
                            @if (request('sort'))
                                <input type="hidden" name="sort" value="{{ request('sort') }}">
                            @endif
                            @if (request('order'))
                                <input type="hidden" name="order" value="{{ request('order') }}">
                            @endif
                            <label for="vendors_search" class="sr-only">{{ __('Search vendors') }}</label>
                            <input
                                id="vendors_search"
                                type="search"
                                name="q"
                                value="{{ $searchQuery }}"
                                placeholder="{{ __('Name, contact, email, phone, ABN') }}"
                                class="block w-full min-w-[16rem] rounded-md border-gray-300 text-sm shadow-xs focus:border-indigo-500 focus:ring-indigo-500 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100"
                                data-vendors-search-input
                            >
                            <button type="submit" class="inline-flex items-center justify-center rounded-md bg-indigo-600 px-3 py-2 text-xs font-semibold text-white hover:bg-indigo-500">
                                {{ __('Search') }}
                            </button>
                        </form>
                        @can('create', \App\Models\BusinessEntity::class)
                            <form method="POST" action="{{ route('vendors.sync-all-names') }}" data-vendor-bulk-form>
                                @csrf
                                <button type="submit"
                                        class="inline-flex w-full items-center justify-center gap-1.5 whitespace-nowrap rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700">
                                    <x-lucide-refresh-cw class="h-4 w-4" aria-hidden="true" />
                                    {{ __('Refresh linked names') }}
                                </button>
                            </form>
                        @endcan
                    </div>
                </div>
                <div data-vendors-list>
                    @include('vendors.partials.list', [
                        'vendors' => $vendors,
                        'unlinkedGroups' => $unlinkedGroups,
                        'tableSort' => $tableSort,
                        'searchQuery' => $searchQuery,
                    ])
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
