<?php

namespace App\Models;

use App\Publishing\ChapterHistory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One thing that happened to a chapter, written only by {@see ChapterHistory}. */
class ChapterHistoryEntry extends Model
{
    public const UPLOADED = 'uploaded';

    public const PUBLISHED = 'published';

    public const PUBLISHED_ON_SCHEDULE = 'published_on_schedule';

    public const SCHEDULED = 'scheduled';

    public const UNPUBLISHED = 'unpublished';

    public const PAGES_CHANGED = 'pages_changed';

    public const SUBMITTED = 'submitted';

    public const WITHDRAWN = 'withdrawn';

    public const APPROVED = 'approved';

    public const RETURNED = 'returned';

    public const LABELS = [
        self::UPLOADED => 'Uploaded',
        self::PUBLISHED => 'Published',
        self::PUBLISHED_ON_SCHEDULE => 'Published on schedule',
        self::SCHEDULED => 'Scheduled',
        self::UNPUBLISHED => 'Returned to draft',
        self::PAGES_CHANGED => 'Pages changed',
        self::SUBMITTED => 'Submitted for review',
        self::WITHDRAWN => 'Withdrawn from review',
        self::APPROVED => 'Approved',
        self::RETURNED => 'Returned for changes',
    ];

    public const UPDATED_AT = null;

    protected $table = 'chapter_history';

    protected $guarded = ['*'];

    public function chapter(): BelongsTo
    {
        return $this->belongsTo(Chapter::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function label(): string
    {
        return self::LABELS[$this->action] ?? ucfirst(str_replace('_', ' ', $this->action));
    }
}
