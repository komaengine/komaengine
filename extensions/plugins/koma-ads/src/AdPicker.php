<?php

namespace KomaEngine\KomaAds;

use App\Support\Koma;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

/**
 * Fills the ad spots of one page view, so it is made anew for each request.
 * Which of the ads that share a spot comes first is up to chance. Between the
 * pages of a chapter, the one that has waited longest comes next.
 */
final class AdPicker
{
    /** The kinds of page that may have ads. Not `locked`, and not `other`. */
    public const PAGES = ['home', 'browse', 'series', 'reader'];

    /** @var Collection<int, Ad>|null */
    private ?Collection $running = null;

    /** @var array<string, array<int, int>> spot => ad => when it was last chosen there */
    private array $turns = [];

    private int $turn = 0;

    private ?bool $hidden = null;

    /** @var array<int, true> which parts of the page have the script that counts views */
    private array $counting = [];

    /** @param  array<string, mixed>  $context */
    public function fill(Htmlable $content, string $spot, array $context): Htmlable
    {
        if (! in_array($context['page'], self::PAGES, true) || $this->hiddenFromViewer()) {
            return $content;
        }

        $ad = $this->running()
            ->filter(fn (Ad $ad): bool => $ad->fits($spot, $context))
            ->shuffle()
            ->sortBy(fn (Ad $ad): int => $this->turns[$spot][$ad->id] ?? 0)
            ->first();

        if ($ad === null) {
            return $content;
        }

        $this->turns[$spot][$ad->id] = ++$this->turn;
        $inner = $ad->isBanner() ? $this->banner($ad, $spot) : $ad->code;
        $style = $ad->height > 0 ? " style=\"min-height: {$ad->height}px\"" : '';

        return new HtmlString("{$content->toHtml()}<div class=\"koma-ad\"{$style}>{$inner}</div>");
    }

    /** Views by staff are not counted, so they get no script that would. */
    private function banner(Ad $ad, string $spot): string
    {
        $counted = ! KomaAdsPlugin::viewerIsStaff();
        // Once for the page as it loads, and once for the spots that the reader places later, or never.
        $later = (int) in_array($spot, Ad::PLACED_LATER, true);
        $script = $counted && ! isset($this->counting[$later]);
        $this->counting[$later] = true;

        return view('koma-ads::banner', compact('ad', 'counted', 'script'))->render();
    }

    /** Pasted code does not run in the browser of anyone who can open the admin, unless that is turned on. */
    private function hiddenFromViewer(): bool
    {
        return $this->hidden ??= KomaAdsPlugin::viewerIsStaff()
            && ! Koma::plugins()->context(KomaAdsPlugin::SLUG)->settings()->get(KomaAdsPlugin::SHOW_TO_STAFF, false);
    }

    /** @return Collection<int, Ad> */
    private function running(): Collection
    {
        return $this->running ??= Ad::query()->where('enabled', true)->get()
            ->filter(fn (Ad $ad): bool => $ad->state() === 'running');
    }
}
