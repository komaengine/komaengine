<?php

namespace Tests\Fixtures\Plugins\ReadingLog;

use App\Engine\Plugins\Contracts\Plugin;
use App\Models\User;
use App\Support\Koma;
use Illuminate\Routing\Router;
use Illuminate\Support\HtmlString;
use RuntimeException;

/**
 * Adds a "Reading log" account section with a "View all" route, and a
 * "Shelf" section whose route does not exist. `testing.reading_log.mode`
 * picks what the log returns: a view (the default), an Htmlable, a plain
 * string, null, a value of the wrong type, or an exception. Each reader's
 * entries come from `testing.reading_log.entries`, keyed by user ID.
 */
class ReadingLogPlugin implements Plugin
{
    public function register(): void
    {
        $context = Koma::plugins()->context('reading-log');

        $context->routes(function (Router $router): void {
            $router->get('history', fn () => 'Reading history')->middleware('auth')->name('history');
        });

        $context->accountSection('log', 'Reading log', function (User $reader) {
            $entries = config('testing.reading_log.entries.'.$reader->id, []);

            return match (config('testing.reading_log.mode', 'view')) {
                'htmlable' => new HtmlString('<p class="reading-log-html">'.e(implode(', ', $entries)).'</p>'),
                'string' => '<b>'.implode(', ', $entries).'</b>',
                'null' => null,
                'wrong' => 42,
                'throws' => throw new RuntimeException('The reading log is unreadable.'),
                default => view('reading-log::section', ['entries' => $entries]),
            };
        }, 'history');

        $context->accountSection('shelf', 'Shelf', fn (User $reader) => 'Shelf of '.$reader->name, 'plugin.reading-log.missing');
    }

    public function boot(): void {}
}
