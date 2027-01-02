<?php

namespace App\Publishing;

use App\Models\Chapter;
use App\Models\ChapterHistoryEntry;
use App\Models\User;

/** The only writer of a chapter's history. */
class ChapterHistory
{
    /** One person's page edits within this many minutes are one entry. */
    protected const PAGE_EDITS_MINUTES = 60;

    /**
     * @param  User|null  $by  who did it; null for the scheduler, an import, a command, or a plugin
     */
    public function record(Chapter $chapter, string $action, ?User $by, ?string $note = null): void
    {
        if ($action === ChapterHistoryEntry::PAGES_CHANGED && $this->continuesPageEdits($chapter, $by)) {
            return;
        }

        (new ChapterHistoryEntry)->forceFill([
            'chapter_id' => $chapter->getKey(),
            'user_id' => $by?->getKey(),
            'user_name' => $by?->name,
            'action' => $action,
            'note' => $note,
        ])->save();
    }

    protected function continuesPageEdits(Chapter $chapter, ?User $by): bool
    {
        $latest = $chapter->history()->first();

        if ($latest?->action !== ChapterHistoryEntry::PAGES_CHANGED
            || $latest->user_id !== $by?->getKey()
            || $latest->created_at->lessThan(now()->subMinutes(self::PAGE_EDITS_MINUTES))) {
            return false;
        }

        return $latest->forceFill(['created_at' => now()])->save();
    }
}
