{{-- Lives outside the nav: its backdrop blur would trap a fixed-position panel. --}}
<aside id="help-panel" hidden aria-labelledby="help-panel-title" tabindex="-1"
       data-help-panel
       data-help-panel-url="{{ route('help.panel') }}"
       data-help-index-url="{{ route('help.index') }}"
       data-help-route="{{ request()->route()?->getName() }}"
       class="fixed inset-y-0 right-0 z-[60] flex w-full flex-col border-l border-gray-200 bg-white shadow-2xl outline-hidden sm:max-w-md print:hidden">
    <div class="shrink-0 space-y-3 border-b border-gray-100 px-5 py-4">
        <div class="flex items-center justify-between gap-3">
            <h2 id="help-panel-title" class="flex items-center gap-2 text-lg font-semibold text-gray-900">
                <x-lucide-circle-help class="h-5 w-5 text-blue-600" aria-hidden="true" />
                {{ __('Help') }}
            </h2>
            <div class="flex items-center gap-1">
                <a href="{{ route('help.index') }}" target="_blank" rel="noopener" data-help-full-guide
                   class="inline-flex h-9 items-center gap-1.5 rounded-lg border border-gray-200 px-3 text-sm font-medium text-gray-600 hover:bg-gray-50">
                    {{ __('Full guide') }}
                    <x-lucide-external-link class="h-3.5 w-3.5" aria-hidden="true" />
                </a>
                <button type="button" data-help-close aria-label="{{ __('Close help') }}"
                        class="inline-flex h-9 w-9 items-center justify-center rounded-lg border border-gray-200 text-gray-500 hover:bg-gray-50">
                    <x-lucide-x class="h-4 w-4" aria-hidden="true" />
                </button>
            </div>
        </div>
        @include('help.partials.search-field', ['id' => 'help-panel-search'])
    </div>

    <div class="flex-1 overflow-y-auto overscroll-contain px-5 py-5" data-help-body></div>

    <template data-help-loading>
        <p class="py-10 text-center text-sm text-gray-500">{{ __('Loading help…') }}</p>
    </template>
    <template data-help-error>
        <div class="py-10 text-center text-sm text-gray-600">
            <p>{{ __('Help could not be loaded.') }}</p>
            <button type="button" data-help-retry class="mt-3 rounded-lg border border-gray-200 px-3 py-1.5 font-medium text-gray-700 hover:bg-gray-50">{{ __('Try again') }}</button>
        </div>
    </template>
</aside>
