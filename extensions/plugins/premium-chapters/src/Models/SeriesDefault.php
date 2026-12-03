<?php

namespace KomaEngine\PremiumChapters\Models;

use App\Models\Series;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A series' default chapter price and early-access window. */
class SeriesDefault extends Model
{
    protected $table = 'plugin_premium_chapters_series_defaults';

    protected $primaryKey = 'series_id';

    public $incrementing = false;

    protected $fillable = ['series_id', 'price', 'currency', 'early_access_days'];

    protected function casts(): array
    {
        return [
            'price' => 'integer',
            'early_access_days' => 'integer',
        ];
    }

    public function series(): BelongsTo
    {
        return $this->belongsTo(Series::class);
    }
}
