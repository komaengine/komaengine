<?php

namespace KomaEngine\PremiumChapters\Models;

use App\Models\Chapter;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use KomaEngine\PremiumChapters\EarlyAccess;

/**
 * One chapter's own price or free date, over its series' defaults. A null
 * price uses the series price and 0 makes the chapter free. `free_from` is
 * one of:
 *
 * - null: the series' early-access days decide, from publication;
 * - {@see KEEP_PAID}: staff emptied the date, so the chapter stays paid;
 * - midnight: a day staff chose, which stays whatever happens;
 * - any other time: a date {@see EarlyAccess} set when the chapter was
 *   published, and sets again if it is taken down and published again.
 */
class ChapterPrice extends Model
{
    /**
     * A day no chapter reaches, so the choice needs no column of its own: a
     * plugin update runs no migration by itself, and a missing column would
     * lock every paid chapter until someone ran it. MySQL's TIMESTAMP ends in
     * January 2038.
     */
    public const KEEP_PAID = '2037-12-31';

    protected $table = 'plugin_premium_chapters_chapter_prices';

    protected $primaryKey = 'chapter_id';

    public $incrementing = false;

    protected $fillable = ['chapter_id', 'price', 'currency', 'free_from'];

    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'free_from' => 'datetime',
        ];
    }

    /** Staff emptied Free from: no early access opens the chapter. */
    public function keepsPaid(): bool
    {
        return $this->free_from?->format('Y-m-d') === self::KEEP_PAID;
    }

    /** The chapter's own free date, or null when it has none. */
    public function freeDate(): ?CarbonInterface
    {
        return $this->keepsPaid() ? null : $this->free_from;
    }

    /** Whether staff decided when the chapter opens, rather than early access. */
    public function freeDateIsStaffs(): bool
    {
        return $this->free_from !== null && $this->free_from->equalTo($this->free_from->copy()->startOfDay());
    }

    public function chapter(): BelongsTo
    {
        return $this->belongsTo(Chapter::class);
    }
}
