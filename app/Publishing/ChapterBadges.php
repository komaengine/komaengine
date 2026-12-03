<?php

namespace App\Publishing;

use App\Engine\Hooks\HookManager;
use App\Models\Chapter;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Throwable;

/**
 * Labels that plugins attach to chapters in a rendered list, through the
 * `chapter.badges` filter. Themes ask once per list, so a plugin can look up
 * every chapter in one query.
 *
 * The filter receives an empty array, the list's chapters, and the viewer, and
 * returns `[chapter_id => ['Label', …]]`. Only chapters in the list keep
 * labels, and only non-empty strings count; themes print them escaped. A
 * callback that throws is reported and the list renders without badges.
 */
final class ChapterBadges
{
    public const FILTER = 'chapter.badges';

    /** Labels kept per chapter, so a plugin cannot crowd a list row. */
    public const MAX_PER_CHAPTER = 3;

    /** Characters kept per label. */
    public const MAX_LENGTH = 32;

    public function __construct(private readonly HookManager $hooks) {}

    /**
     * @param  iterable<mixed>  $chapters
     * @return array<int, list<string>>
     */
    public function for(iterable $chapters, ?User $viewer): array
    {
        $chapters = Collection::make($chapters)
            ->filter(fn (mixed $chapter): bool => $chapter instanceof Chapter)
            ->values();

        if ($chapters->isEmpty() || ! $this->hooks->hasFilter(self::FILTER)) {
            return [];
        }

        try {
            $result = $this->hooks->applyFilters(self::FILTER, [], $chapters, $viewer);
        } catch (Throwable $exception) {
            report($exception);

            return [];
        }

        if (! is_array($result)) {
            return [];
        }

        $badges = [];

        foreach ($chapters as $chapter) {
            $labels = Collection::wrap($result[$chapter->getKey()] ?? [])
                ->filter(fn (mixed $label): bool => is_string($label) && trim($label) !== '')
                ->map(fn (string $label): string => Str::limit(trim($label), self::MAX_LENGTH, '…'))
                ->unique()
                ->take(self::MAX_PER_CHAPTER)
                ->values()
                ->all();

            if ($labels !== []) {
                $badges[$chapter->getKey()] = $labels;
            }
        }

        return $badges;
    }
}
