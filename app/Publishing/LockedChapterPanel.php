<?php

namespace App\Publishing;

use App\Engine\Hooks\HookManager;
use App\Models\Chapter;
use App\Models\User;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * The plugin panel on a locked chapter, through the `reader.locked_panel`
 * filter. As with Community slots, an Htmlable return is trusted markup, a
 * string is escaped text, and anything else shows nothing. A callback that
 * throws is reported and the page renders without a panel; the chapter stays
 * locked either way.
 */
final class LockedChapterPanel
{
    public const FILTER = 'reader.locked_panel';

    public function __construct(private readonly HookManager $hooks) {}

    public function render(ChapterAccessDecision $decision, Chapter $chapter, ?User $viewer): ?Htmlable
    {
        try {
            $content = $this->hooks->applyFilters(self::FILTER, new HtmlString(''), $decision, $chapter, $viewer);
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }

        if ($content instanceof Htmlable) {
            return trim($content->toHtml()) === '' ? null : $content;
        }

        if (is_string($content) && trim($content) !== '') {
            return new HtmlString(e($content));
        }

        return null;
    }
}
