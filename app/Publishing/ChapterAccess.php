<?php

namespace App\Publishing;

use App\Engine\Hooks\HookManager;
use App\Engine\Plugins\PluginManager;
use App\Models\Chapter;
use App\Models\User;
use InvalidArgumentException;
use Throwable;
use UnexpectedValueException;

/**
 * Decides whether a viewer may read a chapter's pages or take part in its
 * comments. Series visibility and the mature gate are route middleware that
 * run first; this service owns the chapter-level rule and the
 * `chapter.access` filter that lets plugins restrict it further.
 *
 * Core denies a chapter that is not published, except that page media stays
 * visible to anyone who can edit series, and to whoever uploaded it while it
 * is their own draft, for the admin page manager and the preview. An
 * uploader's own draft ends there: callbacks restrict readers, so a chapter
 * with a price does not hide it from the person who uploaded it. Otherwise,
 * only when core allows does each `chapter.access` callback run,
 * one at a time in priority order. A callback may deny, with its own message
 * for the locked page; the first denial stops the chain, so no later callback
 * can reopen or reword it. A callback that throws or returns anything but a
 * decision denies: the failure is reported and shown on the Plugins screen,
 * and the plugin stays enabled. While a plugin that declares `guards_access`
 * is failing to start, no callback runs and every chapter core allows is
 * denied.
 */
class ChapterAccess
{
    public const FILTER = 'chapter.access';

    /** Opening the chapter in the reader. */
    public const READER = 'reader';

    /** Loading one of the chapter's page images. */
    public const MEDIA = 'media';

    /** Posting, editing, deleting, or reporting a comment on the chapter. */
    public const COMMENT = 'comment';

    public function __construct(
        protected HookManager $hooks,
        protected PluginManager $plugins,
    ) {}

    public function decide(Chapter $chapter, ?User $viewer, string $context): ChapterAccessDecision
    {
        if (! in_array($context, [self::READER, self::MEDIA, self::COMMENT], true)) {
            throw new InvalidArgumentException("Unknown chapter access context [{$context}].");
        }

        $editorPreview = $context === self::MEDIA && $viewer?->can('edit_series');
        $ownDraft = $context === self::MEDIA && ! $editorPreview && $chapter->isDraftOf($viewer);
        if (! $chapter->isPublished() && ! $editorPreview && ! $ownDraft) {
            return ChapterAccessDecision::denial(ChapterAccessDecision::UNPUBLISHED, ChapterAccessDecision::CORE);
        }

        // A guard that failed to start would have denied some chapters, and
        // core cannot tell which, so it denies them all.
        $failedGuard = array_key_first($this->plugins->failedGuards());
        if ($failedGuard !== null) {
            return ChapterAccessDecision::denial(ChapterAccessDecision::PLUGIN_ERROR, $failedGuard);
        }

        $allowed = ChapterAccessDecision::allow();

        if ($ownDraft) {
            return $allowed;
        }

        foreach ($this->hooks->filterCallbacks(self::FILTER) as $callback) {
            try {
                $result = $callback($allowed, $chapter, $viewer, $context);
            } catch (Throwable $exception) {
                return $this->failed($callback, $exception);
            }

            if (! $result instanceof ChapterAccessDecision) {
                return $this->failed($callback, new UnexpectedValueException(
                    'The chapter.access filter returned '.get_debug_type($result).' instead of a ChapterAccessDecision.',
                ));
            }

            if ($result->denied()) {
                return ChapterAccessDecision::denial((string) $result->reason(), $this->ownerOf($callback), $result->message());
            }
        }

        return $allowed;
    }

    protected function failed(callable $callback, Throwable $exception): ChapterAccessDecision
    {
        report($exception);
        $owner = $this->plugins->ownerOf($callback);

        if ($owner !== null) {
            try {
                $this->plugins->recordRuntimeFailure($owner, 'chapter access', $exception->getMessage());
            } catch (Throwable $recording) {
                report($recording);
            }
        }

        return ChapterAccessDecision::denial(ChapterAccessDecision::PLUGIN_ERROR, $owner ?? 'unknown');
    }

    /** The plugin slug that registered a callback, or `unknown`. */
    protected function ownerOf(callable $callback): string
    {
        return $this->plugins->ownerOf($callback) ?? 'unknown';
    }
}
