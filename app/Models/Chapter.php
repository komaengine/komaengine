<?php

namespace App\Models;

use App\Publishing\ChapterHistory;
use App\Support\Facades\Hook;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

class Chapter extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_SCHEDULED = 'scheduled';

    public const STATUS_PUBLISHED = 'published';

    public const STATUSES = [
        self::STATUS_DRAFT,
        self::STATUS_SCHEDULED,
        self::STATUS_PUBLISHED,
    ];

    /** The largest number the column holds: decimal(8, 2). */
    public const MAX_NUMBER = '999999.99';

    public const REVIEW_SUBMITTED = 'submitted';

    public const REVIEW_RETURNED = 'returned';

    /** Written with every status change: only a draft can be in review. */
    public const NOT_IN_REVIEW = [
        'review_state' => null,
        'review_submitted_at' => null,
        'review_publish_at' => null,
    ];

    /**
     * `uploaded_by` and the review columns are left out on purpose: only an
     * upload sets the first, and only ChapterReview the others.
     */
    protected $fillable = [
        'series_id', 'number', 'title', 'scanlation_group', 'language',
        'status', 'published_at', 'views',
    ];

    protected function casts(): array
    {
        return [
            'number' => 'decimal:2',
            'published_at' => 'datetime',
            'views' => 'integer',
            'review_submitted_at' => 'datetime',
            'review_publish_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saved(fn (Chapter $chapter) => Hook::doAction('chapter.saved', $chapter));
        static::deleted(fn (Chapter $chapter) => Hook::doAction('chapter.deleted', $chapter));
    }

    public function series(): BelongsTo
    {
        return $this->belongsTo(Series::class);
    }

    /** Whether this person uploaded it and may still upload chapters. */
    public function isUploadOf(?User $user): bool
    {
        return $user !== null
            && $this->uploaded_by !== null
            && (int) $this->uploaded_by === (int) $user->getKey()
            && $user->can('upload_chapters');
    }

    /**
     * Whether it is this person's own draft: their upload, neither published
     * nor scheduled. The one rule that lets someone without `edit_series` see
     * or change a chapter in the admin.
     */
    public function isDraftOf(?User $user): bool
    {
        return $this->status === self::STATUS_DRAFT && $this->isUploadOf($user);
    }

    public function pages(): HasMany
    {
        return $this->hasMany(Page::class)->orderBy('sort_order');
    }

    /** Whoever uploaded it; null before 1.5.0, for an import, or once they are deleted. */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /** Newest first. */
    public function history(): HasMany
    {
        return $this->hasMany(ChapterHistoryEntry::class)->orderByDesc('id');
    }

    /** The last time an editor sent it back, with the note saying what to fix. */
    public function lastReturn(): HasOne
    {
        return $this->hasOne(ChapterHistoryEntry::class)
            ->ofMany(['id' => 'max'], fn (Builder $query) => $query->where('action', ChapterHistoryEntry::RETURNED));
    }

    /** The last time it went out to readers, or an editor made it a draft again. */
    public function lastRelease(): HasOne
    {
        return $this->hasOne(ChapterHistoryEntry::class)
            ->ofMany(['id' => 'max'], fn (Builder $query) => $query->whereIn('action', [
                ChapterHistoryEntry::PUBLISHED,
                ChapterHistoryEntry::PUBLISHED_ON_SCHEDULE,
                ChapterHistoryEntry::UNPUBLISHED,
            ]));
    }

    /**
     * Whether an editor has this draft in hand: it was published before, or
     * taken off the schedule. Its uploader may still correct it, but only an
     * editor publishes or deletes it. Readers may have bought or discussed it.
     */
    public function wasReleased(): bool
    {
        return $this->lastRelease !== null;
    }

    public function comments(): MorphMany
    {
        return $this->morphMany(Comment::class, 'commentable');
    }

    public function scopePublished(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_PUBLISHED)
            ->where(function (Builder $q) {
                $q->whereNull('published_at')->orWhere('published_at', '<=', now());
            });
    }

    public function scopeScheduled(Builder $query): Builder
    {
        return $query->where('status', self::STATUS_SCHEDULED)
            ->whereNotNull('published_at');
    }

    public function scopeDue(Builder $query): Builder
    {
        return $query->scheduled()->where('published_at', '<=', now());
    }

    public function isPublished(): bool
    {
        return $this->status === self::STATUS_PUBLISHED
            && ($this->published_at === null || $this->published_at->lessThanOrEqualTo(now()));
    }

    public function isScheduled(): bool
    {
        return $this->status === self::STATUS_SCHEDULED
            && $this->published_at !== null;
    }

    /**
     * Publish the chapter and fire the `chapter.published` hook so plugins
     * (Discord announcer, feeds, cache purge, …) can react.
     */
    public function publish(): void
    {
        $wasPublished = $this->isPublished();

        $this->saveRelease([
            'status' => self::STATUS_PUBLISHED,
            'published_at' => $wasPublished ? $this->published_at : now(),
            ...self::NOT_IN_REVIEW,
        ], $wasPublished ? null : ChapterHistoryEntry::PUBLISHED);

        if (! $wasPublished) {
            Hook::doAction('chapter.published', $this);
        }
    }

    public function scheduleFor(CarbonInterface $publishAt): void
    {
        // Eloquent stores the clock time as it is and reads it back in the
        // application's zone, which the Timezone setting chooses.
        $publishAt = CarbonImmutable::instance($publishAt)->setTimezone(config('app.timezone'));

        if ($publishAt->lessThanOrEqualTo(now())) {
            throw new InvalidArgumentException('A scheduled publication time must be in the future.');
        }

        $this->saveRelease([
            'status' => self::STATUS_SCHEDULED,
            'published_at' => $publishAt,
            ...self::NOT_IN_REVIEW,
        ], ChapterHistoryEntry::SCHEDULED);

        Hook::doAction('chapter.scheduled', $this);
    }

    public function unpublish(): void
    {
        $wasDraft = $this->status === self::STATUS_DRAFT && $this->published_at === null;

        $this->saveRelease([
            'status' => self::STATUS_DRAFT,
            'published_at' => null,
            // A draft is already unpublished, so one in review stays there.
            ...($wasDraft ? [] : self::NOT_IN_REVIEW),
        ], $wasDraft ? null : ChapterHistoryEntry::UNPUBLISHED);
    }

    /**
     * Atomically claim and publish a due chapter. The status predicate makes
     * repeated or concurrent command runs no-ops after the first claim.
     */
    public function publishDue(): bool
    {
        $claimed = static::query()
            ->whereKey($this->getKey())
            ->where('status', self::STATUS_SCHEDULED)
            ->whereNotNull('published_at')
            ->where('published_at', '<=', now())
            ->update([
                'status' => self::STATUS_PUBLISHED,
                'updated_at' => now(),
                ...self::NOT_IN_REVIEW,
            ]);

        if ($claimed !== 1) {
            return false;
        }

        $this->refresh();
        app(ChapterHistory::class)->record($this, ChapterHistoryEntry::PUBLISHED_ON_SCHEDULE, null);
        Hook::doAction('chapter.saved', $this);
        Hook::doAction('chapter.published', $this);

        return true;
    }

    /**
     * Save with the history entry, or neither. Plugins hear of it afterwards:
     * one that fails must not cost the entry, which decides what the uploader
     * may still do ({@see wasReleased()}).
     *
     * @param  array<string, mixed>  $attributes
     */
    protected function saveRelease(array $attributes, ?string $action): void
    {
        $this->getConnection()->transaction(function () use ($attributes, $action): void {
            $this->forceFill($attributes)->saveQuietly();

            if ($action !== null) {
                app(ChapterHistory::class)->record($this, $action, Auth::user());
            }
        });

        Hook::doAction('chapter.saved', $this);
    }

    /**
     * A trimmed chapter number: 10.00 -> "10", 10.50 -> "10.5".
     */
    public function displayNumber(): string
    {
        return rtrim(rtrim(number_format((float) $this->number, 2, '.', ''), '0'), '.');
    }

    /** The chapter with its series, for messages: "Harbor Lights, chapter 3". */
    public function fullName(): string
    {
        return $this->series->title.', chapter '.$this->displayNumber();
    }

    public function label(): string
    {
        $label = 'Chapter '.$this->displayNumber();

        return $this->title ? $label.' · '.$this->title : $label;
    }
}
