@php($onHelpPage = request()->routeIs('help.*'))
<a href="{{ route('help.index') }}"
   title="{{ __('Help') }}"
   aria-label="{{ __('Help') }}"
   @unless ($onHelpPage) data-help-trigger aria-controls="help-panel" aria-expanded="false" @endunless
   @class([
       'inline-flex h-9 w-9 shrink-0 items-center justify-center rounded-lg transition-colors print:hidden',
       'bg-blue-50 text-blue-700' => $onHelpPage,
       'text-gray-500 hover:bg-gray-100 hover:text-gray-900 aria-expanded:bg-blue-50 aria-expanded:text-blue-700' => ! $onHelpPage,
   ])>
    <x-lucide-circle-help class="h-5 w-5" aria-hidden="true" />
</a>
