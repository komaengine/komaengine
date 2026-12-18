<?php

namespace App\Models;

use App\Media\MediaUrls;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Page extends Model
{
    protected $fillable = [
        'chapter_id', 'sort_order', 'image_path', 'width', 'height', 'file_size',
    ];

    protected function casts(): array
    {
        return [
            'sort_order' => 'integer',
            'width' => 'integer',
            'height' => 'integer',
            'file_size' => 'integer',
        ];
    }

    public function chapter(): BelongsTo
    {
        return $this->belongsTo(Chapter::class);
    }

    /**
     * The page image's URL: on the CDN when one is set and the page is
     * public to everyone, else this site's (MediaUrls). Admin screens pass
     * `cdn: false`.
     */
    public function url(bool $cdn = true): string
    {
        return app(MediaUrls::class)->page($this, $cdn);
    }
}
