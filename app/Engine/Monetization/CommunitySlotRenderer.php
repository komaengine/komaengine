<?php

namespace App\Engine\Monetization;

use App\Engine\Hooks\HookManager;
use App\Engine\Settings\Settings;
use App\Models\Chapter;
use App\Models\Series;
use App\Support\MatureContentAccess;
use Closure;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Contracts\View\Factory;
use Illuminate\Support\HtmlString;
use RuntimeException;
use Throwable;

/**
 * Asks plugins what to put in a theme's ad spots. Each plugin is asked by
 * itself, apart from the page being rendered: one that throws is reported and
 * adds nothing, and the page and the other plugins' ads stay as they were.
 */
final class CommunitySlotRenderer
{
    public const SLOT_FILTER = 'monetization.slot';

    public const AD_FREE_FILTER = 'monetization.ad_free';

    /** Request attribute the locked-chapter page sets, so that spots can tell it from the reader. */
    public const LOCKED = 'koma.slots.locked';

    /** Request attribute set while a plugin is asked, so that a spot in its own view stays empty. */
    private const ASKING = 'koma.slots.asking';

    public function __construct(
        private readonly Settings $settings,
        private readonly HookManager $hooks,
        private readonly MatureContentAccess $access,
        private readonly Factory $views,
    ) {}

    /**
     * The filled spots of one zone, keyed by how many of the chapter's pages
     * come before each. Only `reader-between` has more than one; a zone outside
     * the reader has its one spot at 0.
     *
     * @return array<int, Htmlable>
     */
    public function spots(string $slot, ?Series $series = null, ?Chapter $chapter = null): array
    {
        // The staff preview of a chapter is not a page view, so nothing is shown or counted.
        if (request()->routeIs('admin.series.chapters.preview')
            || request()->attributes->has(self::ASKING)
            || ! (bool) $this->settings->get('community_ads_enabled', false)
            || ! $this->hooks->hasFilter(self::SLOT_FILTER)
            || $this->adFree()) {
            return [];
        }

        $inReader = str_starts_with($slot, 'reader-');
        $pages = $inReader ? (int) $chapter?->pages->count() : 0;
        $positions = match (true) {
            ! $inReader => [0],
            $pages === 0 => [],
            $slot === 'reader-between' => $pages > 1 ? range(1, $pages - 1) : [],
            $slot === 'reader-after' => [$pages],
            default => [0],
        };

        $callbacks = $this->hooks->filterCallbacks(self::SLOT_FILTER);
        $context = $this->context($series, $chapter);
        $spots = [];

        foreach ($positions as $position) {
            $place = $context + ($inReader ? ['after_page' => $position, 'page_count' => $pages] : []);
            $html = '';

            foreach ($callbacks as $key => $callback) {
                try {
                    $html = $this->ask($callback, $html, $slot, $place);
                } catch (Throwable $exception) {
                    $this->reportFailure("filling the ad spot \"$slot\"", $exception);

                    // Asked again after every page, it would report the same fault hundreds of times.
                    unset($callbacks[$key]);
                }
            }

            if (trim($html) !== '') {
                $spots[$position] = new HtmlString($html);
            }
        }

        return $spots;
    }

    /**
     * One plugin's answer, given what the plugins before it left there. Only
     * Htmlable values may opt into trusted markup; strings are escaped.
     *
     * @param  array<string, mixed>  $context
     */
    private function ask(callable $callback, string $html, string $slot, array $context): string
    {
        [$answer, $printed] = $this->isolated(function () use ($callback, $html, $slot, $context): string {
            $content = $callback(new HtmlString($html), $slot, $context);

            return match (true) {
                $content instanceof Htmlable => (string) $content->toHtml(),
                is_string($content) => e($content),
                default => $html,
            };
        });

        return $printed.$answer;
    }

    /** Whether any plugin says that this reader sees no ads. In doubt, they see none. */
    private function adFree(): bool
    {
        return $this->once('ad_free', function (): bool {
            try {
                foreach ($this->hooks->filterCallbacks(self::AD_FREE_FILTER) as $callback) {
                    // Each is asked from the start, so that none can take back another's yes.
                    if ($this->isolated(fn (): bool => (bool) $callback(false, request()->user()))[0]) {
                        return true;
                    }
                }

                return false;
            } catch (Throwable $exception) {
                $this->reportFailure('saying whether a reader is ad-free', $exception);

                return true;
            }
        });
    }

    /** @return array{route_name: string|null, page: string, mature: bool, series_id?: int, chapter_id?: int} */
    private function context(?Series $series, ?Chapter $chapter): array
    {
        $route = request()->route()?->getName();
        $page = match ($route) {
            'home', 'browse' => $route,
            'series.show' => 'series',
            'reader' => request()->attributes->getBoolean(self::LOCKED) ? 'locked' : 'reader',
            default => 'other',
        };

        $context = [
            'route_name' => $route,
            'page' => $page,
            'mature' => $series === null
                ? $this->once('mature', fn (): bool => $this->mayNameMature($page))
                : $series->content_rating !== 'safe',
        ];

        if ($series !== null) {
            $context['series_id'] = (int) $series->getKey();
        }

        if ($chapter !== null) {
            $context['chapter_id'] = (int) $chapter->getKey();
        }

        return $context;
    }

    /**
     * Whether a page that is not about one series may show or name mature ones.
     * The home and browse pages leave them out until the visitor confirms their
     * age. Other pages do not: the account page names every series its reader
     * has commented on, and a plugin's page may show anything.
     */
    private function mayNameMature(string $page): bool
    {
        $mature = Series::query()->where('content_rating', '!=', 'safe');

        if ($page === 'other') {
            return $mature->exists();
        }

        return ! $this->access->hidesMature(request()) && $mature->published()->exists();
    }

    /**
     * Run plugin code in the middle of a page without letting it touch the page.
     * A view it renders shares Laravel's one list of sections with the page, and
     * a view that fails empties that list even when the plugin catches the
     * error, so the page's own state is put back either way. What the plugin
     * pushed onto a stack is kept.
     *
     * @return array{mixed, string} what it returned, and what it printed
     */
    private function isolated(Closure $plugin): array
    {
        $level = ob_get_level();
        $page = (fn (): array => get_object_vars($this))->call($this->views);
        $completed = false;

        request()->attributes->set(self::ASKING, true);
        (function (): void {
            $this->sections = [];
            $this->sectionStack = [];
        })->call($this->views);
        ob_start();

        try {
            $result = $plugin();
            $printed = '';
            while (ob_get_level() > $level) {
                $printed = ob_get_clean().$printed;
            }
            $completed = true;

            return [$result, $printed];
        } finally {
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            request()->attributes->remove(self::ASKING);
            (function () use ($page, $completed): void {
                // The count is back to zero when a view inside has failed.
                $kept = $completed && $this->renderCount === $page['renderCount']
                    ? ['pushes', 'prepends', 'renderedOnce', 'shared']
                    : [];
                foreach (array_diff_key($page, array_flip($kept)) as $name => $value) {
                    $this->{$name} = $value;
                }
            })->call($this->views);
        }
    }

    /** Under a name of its own: Laravel does not log some kinds, such as a missing model. */
    private function reportFailure(string $doing, Throwable $exception): void
    {
        report(new RuntimeException("A plugin failed while $doing: {$exception->getMessage()}", previous: $exception));
    }

    /** An answer that holds for the whole request, so it is worked out once. */
    private function once(string $name, Closure $answer): bool
    {
        $known = request()->attributes;
        $name = 'koma.slots.'.$name;

        if (! $known->has($name)) {
            $known->set($name, $answer());
        }

        return $known->get($name);
    }
}
