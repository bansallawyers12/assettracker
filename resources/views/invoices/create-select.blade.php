<x-app-layout>
    <x-slot name="header">
        <div class="flex flex-col gap-4 lg:flex-row lg:items-start lg:justify-between">
            <div class="min-w-0">
                <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Portfolio</p>
                <h2 class="mt-1 text-2xl font-bold text-gray-900 dark:text-white">New Invoice</h2>
                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Choose the entity that will issue this invoice.</p>
            </div>
            <a href="{{ route('invoices.index') }}"
               class="inline-flex items-center gap-1.5 rounded-lg border border-gray-200 bg-white px-3.5 py-2 text-sm font-medium text-gray-700 shadow-xs hover:bg-gray-50 dark:border-gray-700 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700">
                All Invoices
            </a>
        </div>
    </x-slot>

    <div class="py-8 w-full px-4 sm:px-6 lg:px-8">
        <div class="overflow-hidden rounded-xl border border-gray-200 bg-white shadow-xs dark:border-gray-800 dark:bg-gray-900">
            @if ($entities->isEmpty())
                <p class="px-6 py-10 text-center text-sm text-gray-500 dark:text-gray-400">No operational entities are available for invoicing.</p>
            @else
                <ul class="divide-y divide-gray-100 dark:divide-gray-800">
                    @foreach ($entities as $entity)
                        <li>
                            <a href="{{ route('business-entities.invoices.create', $entity) }}"
                               class="flex items-center justify-between gap-3 px-6 py-4 text-sm font-medium text-gray-900 hover:bg-indigo-50/40 dark:text-gray-100 dark:hover:bg-indigo-950/20">
                                <span>{{ $entity->legal_name }}</span>
                                <span class="text-indigo-600 dark:text-indigo-400">Create Invoice</span>
                            </a>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>
</x-app-layout>
