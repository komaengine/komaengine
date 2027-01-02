<?php

namespace App\Models;

use App\Media\MediaUrls;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Page extends Model
{
    /** The watermark columns of a page without one. */
    public const UNMARKED = ['clean_path' => null, 'clean_size' => null, 'mark' => null];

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
            'clean_size' => 'integer',
        ];
    }

    public function chapter(): BelongsTo
    {
        return $this->belongsTo(Chapter::class);
    }

    /**
     * The image as it was uploaded or imported. Readers get `image_path`, which
     * is this file too unless the page carries a watermark (PageMarker).
     */
    public function originalPath(): ?string
    {
        return $this->clean_path ?? $this->image_path;
    }

    /**
     * Every file this page has, for deleting them with it.
     *
     * @return list<string>
     */
    public function files(): array
    {
        return array_values(array_unique(array_filter([$this->image_path, $this->clean_path])));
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
