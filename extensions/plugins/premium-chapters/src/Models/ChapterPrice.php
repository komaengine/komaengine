<?php

namespace KomaEngine\PremiumChapters\Models;

use App\Models\Chapter;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One chapter's own price or free date, over its series' defaults. A null
 * price uses the series price and 0 makes the chapter free; a null
 * `free_from` uses the series' early-access days.
 */
class ChapterPrice extends Model
{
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

    public function chapter(): BelongsTo
    {
        return $this->belongsTo(Chapter::class);
    }
}
