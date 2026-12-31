<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

/**
 * Reads the in-app user guide from Markdown files in resources/help.
 *
 * Each file starts with a front matter block of "key: value" lines. Files are
 * ordered by name, and a leading number such as "10-" is left out of the slug.
 */
final class HelpGuide
{
    private const TAB_MATCH_BONUS = 1000;

    /** @var Collection<string, array<string, mixed>>|null */
    private ?Collection $topics = null;

    public function __construct(private ?string $directory = null) {}

    /**
     * Every topic on disk, keyed by slug, regardless of who may see it.
     *
     * @return Collection<string, array<string, mixed>>
     */
    public function all(): Collection
    {
        if ($this->topics !== null) {
            return $this->topics;
        }

        $files = glob(rtrim($this->directory ?? resource_path('help'), '/\\').'/*.md') ?: [];
        sort($files, SORT_NATURAL);

        return $this->topics = collect($files)
            ->map(fn (string $file): array => $this->parse($file))
            ->keyBy('slug');
    }

    /**
     * @return Collection<string, array<string, mixed>>
     */
    public function visibleTo(User $user): Collection
    {
        $isAdmin = $user->isPrimaryAdministrator();

        return $this->all()->filter(fn (array $topic): bool => $isAdmin || ! $topic['admin_only']);
    }

    /**
     * @return Collection<string, Collection<string, array<string, mixed>>>
     */
    public function groupedFor(User $user): Collection
    {
        return $this->visibleTo($user)->groupBy('category', preserveKeys: true);
    }

    /**
     * Topics for the page the user is on, most specific first.
     *
     * @return Collection<string, array<string, mixed>>
     */
    public function forContext(User $user, ?string $routeName, ?string $tab = null): Collection
    {
        if (blank($routeName)) {
            return collect();
        }

        return $this->visibleTo($user)
            ->map(fn (array $topic): array => ['topic' => $topic, 'score' => $this->score($topic, $routeName, $tab)])
            ->filter(fn (array $match): bool => $match['score'] > 0)
            ->sortByDesc('score')
            ->map(fn (array $match): array => $match['topic']);
    }

    /**
     * @param  array<string, mixed>  $topic
     */
    public function render(array $topic, User $user): string
    {
        $visible = $this->visibleTo($user);

        $markdown = preg_replace_callback(
            '/\[([^\]]+)\]\((route|help):([^)\s]+)\)/',
            function (array $match) use ($visible): string {
                [, $label, $scheme, $target] = $match;

                $url = $scheme === 'help'
                    ? ($visible->has($target) ? self::topicUrl($target) : null)
                    : $this->routeUrl($target);

                return $url === null ? $label : "[{$label}]({$url})";
            },
            $topic['body'],
        ) ?? $topic['body'];

        return Str::markdown($markdown, [
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);
    }

    /**
     * Plain text used by the client-side search.
     *
     * @param  array<string, mixed>  $topic
     */
    public function searchText(array $topic): string
    {
        $body = preg_replace('/\]\([^)]*\)/', ' ', $topic['body']) ?? $topic['body'];
        $body = str_replace(['#', '*', '|', '[', '>', '`'], ' ', $body);

        return Str::lower(Str::squish(implode(' ', [
            $topic['title'], $topic['category'], $topic['summary'], $topic['keywords'], $body,
        ])));
    }

    public static function topicUrl(string $slug): string
    {
        return route('help.index').'#'.$slug;
    }

    /**
     * Resolve "route.name" or "route.name?key=value" to a URL, or null when it cannot be built.
     */
    public function routeUrl(?string $target): ?string
    {
        if (blank($target)) {
            return null;
        }

        [$name, $query] = array_pad(explode('?', $target, 2), 2, '');
        $route = Route::getRoutes()->getByName($name);

        if ($route === null || $route->parameterNames() !== []) {
            return null;
        }

        parse_str($query, $parameters);

        return route($name, $parameters);
    }

    /**
     * @param  array<string, mixed>  $topic
     */
    private function score(array $topic, string $routeName, ?string $tab): int
    {
        $best = 0;

        foreach ($topic['routes'] as $pattern) {
            if ($pattern === $routeName) {
                $best = max($best, 500);
            } elseif (Str::is($pattern, $routeName)) {
                $best = max($best, 1 + strlen(str_replace('*', '', $pattern)));
            }
        }

        if (filled($tab) && in_array("{$routeName}#{$tab}", $topic['tabs'], true)) {
            return $best + self::TAB_MATCH_BONUS;
        }

        return $best;
    }

    /**
     * @return array<string, mixed>
     */
    private function parse(string $file): array
    {
        $contents = str_replace("\r\n", "\n", (string) file_get_contents($file));
        $contents = preg_replace('/^\xEF\xBB\xBF/', '', $contents) ?? $contents;
        $slug = (string) preg_replace('/^\d+-/', '', pathinfo($file, PATHINFO_FILENAME));

        $meta = [];
        $body = $contents;

        if (preg_match('/\A---\n(.*?)\n---\n?(.*)\z/s', $contents, $matches) === 1) {
            $body = $matches[2];

            foreach (explode("\n", $matches[1]) as $line) {
                if (! str_contains($line, ':') || str_starts_with(ltrim($line), '#')) {
                    continue;
                }

                [$key, $value] = explode(':', $line, 2);
                $meta[trim($key)] = trim(trim($value), '"');
            }
        }

        $list = fn (string $key): array => array_values(array_filter(array_map('trim', explode(',', $meta[$key] ?? ''))));
        $link = ($meta['link'] ?? '') ?: null;

        return [
            'slug' => $slug,
            'title' => ($meta['title'] ?? '') ?: Str::headline($slug),
            'category' => ($meta['category'] ?? '') ?: 'General',
            'summary' => $meta['summary'] ?? '',
            'keywords' => $meta['keywords'] ?? '',
            'routes' => $list('routes'),
            'tabs' => $list('tabs'),
            'link' => $link,
            'link_label' => ($meta['link_label'] ?? '') ?: null,
            'link_url' => $this->routeUrl($link),
            'admin_only' => filter_var($meta['admin_only'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'body' => trim($body),
        ];
    }
}
