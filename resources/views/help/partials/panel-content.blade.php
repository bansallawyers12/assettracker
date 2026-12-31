<div data-help-content data-help-current="{{ $topic['slug'] ?? '' }}">
    @include('help.partials.search-results')

    <div data-help-browse>
        @if ($topic)
            @include('help.partials.topic', ['topic' => $topic, 'inPanel' => true])

            @if ($related->isNotEmpty())
                <div class="mt-8 rounded-xl bg-blue-50/60 p-4">
                    <p class="text-sm font-semibold text-gray-900">{{ __('Also relevant to this page') }}</p>
                    <ul class="mt-2 space-y-1.5">
                        @foreach ($related as $item)
                            <li>
                                <a href="{{ \App\Support\HelpGuide::topicUrl($item['slug']) }}" class="text-sm font-medium text-blue-700 hover:underline">{{ $item['title'] }}</a>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif
        @else
            <p class="text-sm text-gray-600">{{ __('There is no guide for this page yet. Search above or choose a topic.') }}</p>
        @endif

        <details @class(['mt-8 border-t border-gray-100 pt-5' => $topic, 'mt-5' => ! $topic]) @if (! $topic) open @endif>
            <summary class="cursor-pointer text-sm font-semibold text-gray-900">{{ __('All help topics') }}</summary>
            <div class="mt-4 space-y-5">
                @foreach ($categories as $category => $topics)
                    <div>
                        <p class="px-3 text-xs font-semibold uppercase tracking-wider text-gray-400">{{ $category }}</p>
                        <ul class="mt-1.5">
                            @foreach ($topics as $item)
                                <li>
                                    <a href="{{ \App\Support\HelpGuide::topicUrl($item['slug']) }}" class="help-nav-link"
                                       @if (($topic['slug'] ?? null) === $item['slug']) aria-current="page" @endif>{{ $item['title'] }}</a>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
            </div>
        </details>
    </div>
</div>
