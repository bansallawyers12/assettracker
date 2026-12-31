<div data-help-results hidden>
    <p class="text-sm text-gray-500" role="status" data-help-results-count></p>
    <ul class="mt-3 divide-y divide-gray-100">
        @foreach ($categories as $topics)
            @foreach ($topics as $result)
                <li data-help-result
                    data-help-title="{{ \Illuminate\Support\Str::lower($result['title']) }}"
                    data-help-keywords="{{ \Illuminate\Support\Str::lower($result['keywords']) }}"
                    data-help-text="{{ $guide->searchText($result) }}">
                    <a href="{{ \App\Support\HelpGuide::topicUrl($result['slug']) }}" class="block rounded-lg px-2 py-3 hover:bg-gray-50">
                        <span class="block text-xs font-medium text-blue-600">{{ $result['category'] }}</span>
                        <span class="block text-sm font-semibold text-gray-900">{{ $result['title'] }}</span>
                        <span class="block text-sm text-gray-600">{{ $result['summary'] }}</span>
                    </a>
                </li>
            @endforeach
        @endforeach
    </ul>
</div>
