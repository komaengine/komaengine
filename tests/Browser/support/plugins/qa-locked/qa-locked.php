<?php

namespace KomaQa\LockedChapter;

use App\Engine\Plugins\Contracts\Plugin;
use App\Models\Chapter;
use App\Models\User;
use App\Publishing\ChapterAccessDecision;
use App\Support\Facades\Hook;
use App\Support\Koma;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

/**
 * Browser QA fixture, layered onto a throwaway image only: locks the chapters
 * named in the `qa_locked_chapters` setting for signed-out readers, with a
 * panel and a "Members" badge, through the public chapter seams.
 */
class QaLockedChapterPlugin implements Plugin
{
    public function register(): void
    {
        Hook::addFilter('chapter.access', function (ChapterAccessDecision $decision, Chapter $chapter, ?User $viewer): ChapterAccessDecision {
            return $viewer === null && $this->locked($chapter) ? $decision->deny('sign_in_required') : $decision;
        });

        Hook::addFilter('reader.locked_panel', fn () => new HtmlString(
            '<p><strong>QA locked panel.</strong> Members read this chapter free after signing in.</p>',
        ));

        Hook::addFilter('chapter.badges', function (array $badges, Collection $chapters): array {
            foreach ($chapters as $chapter) {
                if ($this->locked($chapter)) {
                    $badges[$chapter->id] = ['Members'];
                }
            }

            return $badges;
        });
    }

    public function boot(): void
    {
        //
    }

    protected function locked(Chapter $chapter): bool
    {
        return in_array((int) $chapter->id, array_map('intval', (array) Koma::setting('qa_locked_chapters', [])), true);
    }
}
