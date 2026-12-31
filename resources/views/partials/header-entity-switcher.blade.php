@php
    $variant = $variant ?? 'desktop';
    $selectedName = $workingEntityName ?: __('All entities');
    $selectedId = $workingEntityId ?? null;
    $options = $workingEntityOptions ?? collect();
@endphp

@auth
    <div
        class="relative {{ $variant === 'mobile' ? 'w-full' : 'hidden sm:block' }}"
        data-working-entity-switcher="{{ $variant }}"
        x-data="{
            open: false,
            query: '',
            matches(name) {
                const needle = this.query.trim().toLowerCase();
                return needle === '' || name.toLowerCase().includes(needle);
            }
        }"
        @click.outside="open = false"
        @keydown.escape.window="open = false"
    >
        <button
            type="button"
            class="inline-flex max-w-[14rem] items-center gap-2 rounded-lg border border-gray-300 bg-white px-2.5 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 dark:border-gray-600 dark:bg-gray-800 dark:text-gray-200 dark:hover:bg-gray-700 {{ $variant === 'mobile' ? 'w-full max-w-none justify-between' : '' }}"
            @click="open = ! open"
            :aria-expanded="open"
            aria-haspopup="listbox"
        >
            <span class="truncate">{{ $selectedName }}</span>
            <x-lucide-chevron-down class="h-3.5 w-3.5 shrink-0 opacity-60" aria-hidden="true" />
        </button>

        <div
            x-show="open"
            x-cloak
            class="absolute z-50 mt-2 w-80 rounded-md bg-white p-2 shadow-lg ring-1 ring-black/5 dark:bg-gray-800 {{ $variant === 'mobile' ? 'left-0 right-0 w-auto' : 'right-0' }}"
            role="listbox"
        >
            <label class="sr-only" for="working-entity-search-{{ $variant }}">{{ __('Search entities') }}</label>
            <input
                id="working-entity-search-{{ $variant }}"
                type="search"
                x-model="query"
                placeholder="{{ __('Search entities') }}"
                class="mb-2 block w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm text-gray-900 dark:border-gray-600 dark:bg-gray-900 dark:text-gray-100"
                @click.stop
            >

            <form method="POST" action="{{ route('working-entity.update') }}">
                @csrf
                <button
                    type="submit"
                    class="mb-1 block w-full rounded-md px-3 py-2 text-left text-sm {{ $selectedId === null ? 'bg-blue-50 font-medium text-blue-700 dark:bg-blue-950/40 dark:text-blue-300' : 'text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-gray-700' }}"
                >
                    {{ __('All entities') }}
                </button>
            </form>

            <div class="max-h-64 overflow-y-auto">
                @foreach ($options as $entity)
                    <form
                        method="POST"
                        action="{{ route('working-entity.update') }}"
                        x-show="matches(@js($entity->legal_name))"
                    >
                        @csrf
                        <input type="hidden" name="entity_id" value="{{ $entity->id }}">
                        <button
                            type="submit"
                            class="block w-full rounded-md px-3 py-2 text-left text-sm {{ (int) $selectedId === (int) $entity->id ? 'bg-blue-50 font-medium text-blue-700 dark:bg-blue-950/40 dark:text-blue-300' : 'text-gray-700 hover:bg-gray-100 dark:text-gray-200 dark:hover:bg-gray-700' }}"
                        >
                            <span class="block truncate font-medium">{{ $entity->legal_name }}</span>
                            @if ($entity->entity_type)
                                <span class="mt-0.5 block text-xs text-gray-500 dark:text-gray-400">{{ $entity->entity_type }}</span>
                            @endif
                        </button>
                    </form>
                @endforeach
            </div>
        </div>
    </div>
@endauth
