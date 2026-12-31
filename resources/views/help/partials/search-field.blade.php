<div class="relative">
    <label for="{{ $id }}" class="sr-only">{{ __('Search help') }}</label>
    <x-lucide-search class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-gray-400" aria-hidden="true" />
    <input id="{{ $id }}" type="search" autocomplete="off" data-help-search
           placeholder="{{ __('Search help, e.g. reconcile or GST') }}"
           class="block w-full rounded-lg border-gray-300 bg-white py-2 pl-9 pr-3 text-sm text-gray-900 placeholder-gray-400 shadow-xs focus:border-blue-500 focus:ring-blue-500">
</div>
