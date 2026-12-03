<?php

namespace App\Community;

use App\Models\Chapter;
use App\Models\Comment;
use App\Models\Series;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * A reader's own comments for their account page: newest first, never
 * another reader's, and deleted comments left out.
 *
 * Each row names where the comment was posted only while the reader may still
 * see that series, as {@see \App\Http\Middleware\EnsureSeriesIsVisible}
 * decides, and links to that thread's comments. A comment on a chapter that
 * is no longer published links to its series instead.
 */
final class AccountComments
{
    public const SECTION_LIMIT = 10;

    public const PER_PAGE = 20;

    private const EXCERPT_LENGTH = 160;

    /**
     * The reader's newest comments, for the account page's section.
     *
     * @return Collection<int, array{id: int, excerpt: string, where: string|null, url: string|null, posted_at: \Carbon\CarbonInterface, status: string}>
     */
    public function latest(User $reader, int $limit = self::SECTION_LIMIT): Collection
    {
        $preview = $reader->can('edit_series');

        return $this->query($reader)
            ->limit($limit)
            ->get()
            ->map(fn (Comment $comment) => $this->row($comment, $preview));
    }

    /** Every comment by the reader, a page at a time, as rows like {@see latest()}. */
    public function paginate(User $reader, int $perPage = self::PER_PAGE): LengthAwarePaginator
    {
        $preview = $reader->can('edit_series');

        return $this->query($reader)
            ->paginate($perPage)
            ->through(fn (Comment $comment) => $this->row($comment, $preview));
    }

    /** @return Builder<Comment> */
    private function query(User $reader): Builder
    {
        return Comment::query()
            ->where('user_id', $reader->getKey())
            ->with(['commentable' => fn (MorphTo $morph) => $morph->morphWith([Chapter::class => ['series']])])
            ->orderByDesc('created_at')
            ->orderByDesc('id');
    }

    /** @return array{id: int, excerpt: string, where: string|null, url: string|null, posted_at: \Carbon\CarbonInterface, status: string} */
    private function row(Comment $comment, bool $preview): array
    {
        [$where, $url] = $this->location($comment->commentable, $preview);

        return [
            'id' => $comment->id,
            'excerpt' => Str::limit(Str::squish($comment->body), self::EXCERPT_LENGTH),
            'where' => $where,
            'url' => $url,
            'posted_at' => $comment->created_at,
            'status' => match (true) {
                $comment->isApproved() => 'Published',
                $comment->isPending() => 'Pending review',
                default => 'Not approved',
            },
        ];
    }

    /**
     * The thread's name and link, or nulls where the reader may no longer
     * see it. `$preview` is whether the reader may see private series, as
     * staff who edit series may.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function location(mixed $commentable, bool $preview): array
    {
        $series = match (true) {
            $commentable instanceof Series => $commentable,
            $commentable instanceof Chapter => $commentable->series,
            default => null,
        };

        if (! $series instanceof Series || (! $series->is_public && ! $preview)) {
            return [null, null];
        }

        if ($commentable instanceof Series) {
            return [$series->title, route('series.show', $series).'#comments'];
        }

        if (! $commentable->isPublished()) {
            return [$series->title, route('series.show', $series)];
        }

        return [
            $series->title.' · Chapter '.$commentable->displayNumber(),
            route('reader', [$series, $commentable->displayNumber()]).'#comments',
        ];
    }
}
