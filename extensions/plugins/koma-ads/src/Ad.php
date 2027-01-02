<?php

namespace KomaEngine\KomaAds;

use App\Media\Migration\MediaWriteFreeze;
use Illuminate\Database\Eloquent\Model;

/**
 * One ad, and where and when it may show. It is either the code pasted for it
 * or a banner: a sponsor's image, link, and text. The first and last day are
 * plain dates, read in the site's time zone.
 */
class Ad extends Model
{
    /** Spot => [its name in the admin, where that is]. */
    public const SPOTS = [
        'header' => ['Below the header', 'On the home, browse, and series pages.'],
        'footer' => ['In the footer', 'On the home, browse, and series pages.'],
        'home' => ['Home page', 'After the latest updates, or at the end of the page.'],
        'browse' => ['Browse page', 'Below the results.'],
        'series' => ['Series pages', 'Between the chapters and the comments.'],
        'reader-before' => ['Reader, above the first page', 'Vertical reading only.'],
        'reader-between' => ['Reader, between pages', 'Vertical reading only.'],
        'reader-after' => ['Reader, below the chapter', 'Above the comments, in every reading mode.'],
    ];

    /** The reader places these once vertical reading starts, when document.write() no longer works. */
    public const PLACED_LATER = ['reader-before', 'reader-between'];

    protected $table = 'plugin_koma_ads_ads';

    protected $fillable = [
        'name', 'code', 'image', 'image_width', 'image_height', 'link', 'alt', 'enabled', 'spots', 'after_page', 'every_pages', 'on_mature', 'height', 'starts_on', 'ends_on',
    ];

    protected function casts(): array
    {
        return [
            'image_width' => 'integer',
            'image_height' => 'integer',
            'enabled' => 'boolean',
            'spots' => 'array',
            'after_page' => 'integer',
            'every_pages' => 'integer',
            'on_mature' => 'boolean',
            'height' => 'integer',
        ];
    }

    public function isBanner(): bool
    {
        return $this->image !== null;
    }

    public function imageUrl(): string
    {
        return route('plugin.koma-ads.image', basename($this->image));
    }

    /** Deletes it, and for a banner also its image and its totals. */
    public function discard(): void
    {
        if (! $this->isBanner()) {
            $this->delete();

            return;
        }

        BannerImage::alone(function (): void {
            app(MediaWriteFreeze::class)->assertWritable();
            $image = $this->imageNow();
            // The database deletes the totals along with it.
            $this->delete();
            BannerImage::forget($image);
        });
    }

    /** Its image, which somebody else may have replaced since it was read. */
    public function imageNow(): ?string
    {
        return self::query()->whereKey($this->id)->value('image') ?? $this->image;
    }

    /** @return 'off'|'ended'|'scheduled'|'running' */
    public function state(): string
    {
        $today = now(config('app.timezone'))->toDateString();

        return match (true) {
            ! $this->enabled => 'off',
            $this->ends_on !== null && $this->ends_on < $today => 'ended',
            $this->starts_on !== null && $this->starts_on > $today => 'scheduled',
            default => 'running',
        };
    }

    /**
     * Whether it may fill a spot of the page that `$context` describes.
     *
     * @param  array<string, mixed>  $context  what KomaEngine tells `monetization.slot`
     */
    public function fits(string $spot, array $context): bool
    {
        if (! in_array($spot, $this->spots, true) || ($context['mature'] && ! $this->on_mature)) {
            return false;
        }

        if ($spot !== 'reader-between') {
            return true;
        }

        $since = $context['after_page'] - ($this->after_page ?? 1);

        return $since === 0 || ($since > 0 && $this->every_pages > 0 && $since % $this->every_pages === 0);
    }

    /** Its places in words, for the list of ads. */
    public function places(): string
    {
        return collect(self::SPOTS)->only($this->spots)->map(fn (array $spot, string $name): string => $spot[0].match (true) {
            $name !== 'reader-between' => '',
            $this->every_pages > 0 => " (after page {$this->after_page}, then every {$this->every_pages})",
            default => " (after page {$this->after_page})",
        })->implode(' · ');
    }

    /** Whether it writes to the page while that loads, from a spot that is only filled later. */
    public function writesTooLate(): bool
    {
        return ! $this->isBanner() && array_intersect($this->spots, self::PLACED_LATER) !== [] && CodeCheck::writes($this->code);
    }
}
