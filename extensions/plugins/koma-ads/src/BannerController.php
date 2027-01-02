<?php

namespace KomaEngine\KomaAds;

use App\Media\MediaDelivery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * What a reader's browser asks for about banners: the image, one more view,
 * and the way to the sponsor. Nothing about the reader is kept.
 */
final class BannerController
{
    private const TYPES = ['webp' => 'image/webp', 'png' => 'image/png', 'jpg' => 'image/jpeg'];

    /** How much one address can add to a banner's totals in a minute. */
    private const LIMITS = ['views' => 60, 'clicks' => 30];

    public function image(string $file, MediaDelivery $media): Response
    {
        return $media->immutableFile(BannerImage::DIRECTORY.'/'.$file, self::TYPES[pathinfo($file, PATHINFO_EXTENSION)]);
    }

    public function seen(Request $request, string $ad): Response
    {
        $this->count($request, $this->banner($ad), 'views');

        return response()->noContent();
    }

    /** To the banner's own link, whatever else the request says. */
    public function go(Request $request, string $ad): RedirectResponse
    {
        $banner = $this->banner($ad);
        // Browsers may fetch a link before anybody clicks it, and other sites may use it as the address of a picture.
        $clicked = $request->isMethod('GET')
            && $request->header('Sec-Fetch-Dest', 'document') === 'document'
            && ! str_contains($request->header('Sec-Purpose', '').$request->header('Purpose', ''), 'prefetch');

        if ($clicked) {
            $this->count($request, $banner, 'clicks');
        }

        // Laravel sends readers back to the last page they opened, unless a script asked for it. This is no such page.
        $request->headers->set('X-Requested-With', 'XMLHttpRequest');

        return redirect()->away($banner->link)->withHeaders([
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    /** One that has ended may still be on a page that a reader opened before that. */
    private function banner(string $id): Ad
    {
        $banner = Ad::query()->whereNotNull('image')->findOrFail((int) $id);
        abort_unless(in_array($banner->state(), ['running', 'ended'], true), 404);

        return $banner;
    }

    /**
     * Adds one to a total of today, except for staff and over the limit. The
     * reader gets the same answer either way, and also when that fails.
     *
     * @param  'views'|'clicks'  $what
     */
    private function count(Request $request, Ad $banner, string $what): void
    {
        if ($banner->state() !== 'running' || KomaAdsPlugin::viewerIsStaff()) {
            return;
        }

        // Addresses share 256 groups, so the cache holds little, and nothing that tells whose address it was.
        $group = substr(hash_hmac('sha256', $banner->id.'|'.$request->ip(), config('app.key')), 0, 2);

        try {
            RateLimiter::attempt("koma-ads-$what-$group", self::LIMITS[$what], fn () => Totals::add($banner, $what));
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
