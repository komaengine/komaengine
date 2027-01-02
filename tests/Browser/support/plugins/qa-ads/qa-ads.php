<?php

namespace KomaQa\Ads;

use App\Engine\Plugins\Contracts\Plugin;
use App\Models\User;
use App\Support\Facades\Hook;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;

/**
 * Browser QA fixture, layered onto a throwaway image only: fills every ad spot
 * once Community advertising is on, except for member@koma.test. Its banner is
 * wider than a phone, calls itself a page, and runs a script that writes to the
 * document, as pasted ad code may.
 */
class QaAdsPlugin implements Plugin
{
    public function register(): void
    {
        Hook::addFilter('monetization.slot', function (Htmlable $content, string $slot, array $context): Htmlable {
            // Themes leave the header and footer spots to the plugin, so there the banner must fit by itself.
            $width = in_array($slot, ['header', 'footer'], true) ? '100%' : '970px';
            $place = isset($context['after_page']) ? " {$context['after_page']}/{$context['page_count']}" : '';

            return new HtmlString(
                '<div class="page" style="display:block;width:'.$width.';height:60px;background:#1e3a8a;color:#fff">QA ad '.$slot.$place.'</div>'
                .'<script>(window.qaAds = window.qaAds || []).push('.json_encode($slot).');document.write("<i hidden data-written></i>");</script>',
            );
        });

        Hook::addFilter('monetization.ad_free', fn (bool $adFree, ?User $viewer): bool => $adFree || $viewer?->email === 'member@koma.test');
    }

    public function boot(): void
    {
        //
    }
}
