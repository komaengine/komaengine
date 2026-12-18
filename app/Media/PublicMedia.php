<?php

namespace App\Media;

use App\Models\Chapter;
use App\Models\Series;
use App\Publishing\ChapterAccess;
use App\Publishing\ChapterAccessDecision;
use App\Support\MatureContentAccess;

/**
 * Rule E (O5, docs/storage.md): which media is public to everyone, so that a
 * CDN may link and keep it. It is decided for a visitor who is signed out
 * and has confirmed nothing, never from the request at hand:
 *
 * - a cover: its series is public and not behind the mature-content gate
 *   (or the gate is off for the site);
 * - a page: the same, its chapter is published, and ChapterAccess allows
 *   that visitor the page images (every chapter.access plugin, a failing
 *   one denying);
 * - the site logo and icon always qualify (MediaUrls).
 *
 * Everything else, such as a paid, members-only, private, age-gated, or
 * unpublished page, keeps the origin URL and private, no-store. Bound per
 * request, so each chapter's decision is asked for once.
 */
final class PublicMedia
{
    /** @var array<int, bool> whether a signed-out visitor may load each chapter's pages */
    private array $chapters = [];

    public function __construct(
        private readonly ChapterAccess $access,
        private readonly MatureContentAccess $mature,
    ) {}

    public function series(Series $series): bool
    {
        return (bool) $series->is_public && ! $this->mature->gates($series);
    }

    /**
     * Whether a chapter's pages are public to everyone. `$anonymous` is the
     * MEDIA decision for a signed-out visitor when the caller already has
     * it, so plugins are not asked twice.
     */
    public function chapter(Chapter $chapter, ?ChapterAccessDecision $anonymous = null): bool
    {
        $series = $chapter->series;
        if (! $series instanceof Series || ! $this->series($series) || ! $chapter->isPublished()) {
            return false;
        }

        if ($anonymous !== null) {
            return $anonymous->allowed();
        }

        return $this->chapters[$chapter->getKey()]
            ??= $this->access->decide($chapter, null, ChapterAccess::MEDIA)->allowed();
    }
}
