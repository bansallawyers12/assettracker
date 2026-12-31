<x-app-layout :skip-workspace-panels="true">
    <div class="w-full px-4 py-8 sm:px-6 lg:px-8" data-help-page>
        <div class="mx-auto max-w-6xl">
            <div class="flex flex-col gap-4 sm:flex-row sm:items-end sm:justify-between">
                <div>
                    <h1 class="text-3xl font-bold text-gray-900">{{ __('Help') }}</h1>
                    <p class="mt-1 text-sm text-gray-500">{{ __('Guides for setting up and using :app.', ['app' => config('app.name')]) }}</p>
                </div>
                <div class="w-full sm:max-w-sm">
                    @include('help.partials.search-field', ['id' => 'help-page-search'])
                </div>
            </div>

            <div class="mt-6 grid gap-6 lg:grid-cols-[16rem_minmax(0,1fr)]">
                <div class="lg:hidden">
                    <label for="help-topic-picker" class="sr-only">{{ __('Choose a topic') }}</label>
                    <select id="help-topic-picker" data-help-picker
                            class="block w-full rounded-lg border-gray-300 text-sm shadow-xs focus:border-blue-500 focus:ring-blue-500">
                        @foreach ($categories as $category => $topics)
                            <optgroup label="{{ $category }}">
                                @foreach ($topics as $topic)
                                    <option value="{{ $topic['slug'] }}">{{ $topic['title'] }}</option>
                                @endforeach
                            </optgroup>
                        @endforeach
                    </select>
                </div>

                <nav aria-label="{{ __('Help topics') }}" class="hidden lg:block">
                    <div class="sticky top-24 max-h-[calc(100vh-7rem)] space-y-5 overflow-y-auto pr-2">
                        @foreach ($categories as $category => $topics)
                            <div>
                                <p class="px-3 text-xs font-semibold uppercase tracking-wider text-gray-400">{{ $category }}</p>
                                <ul class="mt-1.5 space-y-0.5">
                                    @foreach ($topics as $topic)
                                        <li>
                                            <a href="#{{ $topic['slug'] }}" data-help-nav="{{ $topic['slug'] }}" class="help-nav-link">{{ $topic['title'] }}</a>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endforeach
                    </div>
                </nav>

                <div class="min-w-0 rounded-2xl border border-gray-200 bg-white p-5 shadow-xs sm:p-8">
                    @include('help.partials.search-results')

                    <div data-help-browse>
                        @php($ordered = $categories->flatten(1)->values())
                        @forelse ($ordered as $index => $topic)
                            <article id="{{ $topic['slug'] }}" data-help-topic="{{ $topic['slug'] }}" class="scroll-mt-24">
                                @include('help.partials.topic', ['topic' => $topic])

                                <div class="mt-10 flex justify-between gap-4 border-t border-gray-100 pt-5 text-sm">
                                    @if ($previous = $ordered->get($index - 1))
                                        <a href="#{{ $previous['slug'] }}" class="group text-gray-600 hover:text-blue-700">
                                            <span class="block text-xs text-gray-400">{{ __('Previous') }}</span>
                                            {{ $previous['title'] }}
                                        </a>
                                    @else
                                        <span></span>
                                    @endif
                                    @if ($next = $ordered->get($index + 1))
                                        <a href="#{{ $next['slug'] }}" class="group text-right text-gray-600 hover:text-blue-700">
                                            <span class="block text-xs text-gray-400">{{ __('Next') }}</span>
                                            {{ $next['title'] }}
                                        </a>
                                    @endif
                                </div>
                            </article>
                        @empty
                            <p class="text-sm text-gray-500">{{ __('No help topics have been added yet.') }}</p>
                        @endforelse
                    </div>
                </div>
            </div>
        </div>
    </div>
</x-app-layout>
