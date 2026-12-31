@php
    $inPanel = $inPanel ?? false;
    $headingTag = $inPanel ? 'h3' : 'h2';
@endphp

<p class="text-xs font-semibold uppercase tracking-wide text-blue-600">{{ $topic['category'] }}</p>
<{{ $headingTag }} @class(['mt-1 font-bold tracking-tight text-gray-900', 'text-xl' => $inPanel, 'text-2xl sm:text-3xl' => ! $inPanel])>{{ $topic['title'] }}</{{ $headingTag }}>

@if ($topic['summary'] !== '')
    <p @class(['mt-2 text-gray-600', 'text-sm' => $inPanel, 'text-base' => ! $inPanel])>{{ $topic['summary'] }}</p>
@endif

@if ($topic['link_url'] && ! ($inPanel && $topic['link'] === request('route')))
    <a href="{{ $topic['link_url'] }}"
       class="mt-4 inline-flex items-center gap-1.5 rounded-lg bg-blue-600 px-3.5 py-2 text-sm font-semibold text-white shadow-xs hover:bg-blue-500">
        {{ $topic['link_label'] ?? __('Open this page') }}
        @if ($inPanel)
            <x-lucide-external-link class="h-4 w-4" aria-hidden="true" />
        @else
            <x-lucide-arrow-right class="h-4 w-4" aria-hidden="true" />
        @endif
    </a>
@endif

<div class="help-content mt-6 border-t border-gray-100 pt-6">
    {!! $guide->render($topic, $user) !!}
</div>
