<?php

namespace KomaEngine\KomaAds;

use App\Engine\Plugins\Contracts\Plugin;
use App\Support\Facades\Hook;
use App\Support\Koma;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Routing\Router;
use KomaEngine\KomaAds\Admin\AdEditor;
use KomaEngine\KomaAds\Admin\AdsPage;
use KomaEngine\KomaAds\Admin\BannerEditor;
use KomaEngine\KomaAds\Admin\CountsPage;

/**
 * Koma Ads: an administrator pastes an ad network's code under System → Ads,
 * or adds a sponsor's banner, and chooses the spots, the days, and the pages in
 * a chapter where it shows. Built only on KomaEngine's public plugin seams.
 */
class KomaAdsPlugin implements Plugin
{
    public const SLUG = 'koma-ads';

    /** KomaEngine's own permission. Administrators have it; no other role does by default. */
    public const CAPABILITY = 'configure_monetization';

    /** Setting: whether people who can open the admin see ads too. */
    public const SHOW_TO_STAFF = 'show_to_staff';

    public function register(): void
    {
        $context = Koma::plugins()->context(self::SLUG);

        app()->scoped(AdPicker::class);

        $list = $context->adminPage('ads', 'ads', AdsPage::class, self::CAPABILITY, 'Ads');
        $add = $context->adminPage('add', 'ads/add', AdEditor::class, self::CAPABILITY, 'Add an ad');
        $addBanner = $context->adminPage('add-banner', 'banners/add', BannerEditor::class, self::CAPABILITY, 'Add a banner');
        $others = [
            $context->adminPage('edit', 'ads/{ad}', AdEditor::class, self::CAPABILITY, 'Edit an ad'),
            $context->adminPage('edit-banner', 'banners/{ad}', BannerEditor::class, self::CAPABILITY, 'Edit a banner'),
            $context->adminPage('counts', 'banners/{ad}/counts', CountsPage::class, self::CAPABILITY, 'Views and clicks'),
        ];

        $context->routes(function (Router $router): void {
            // Without a session, so that no cookie travels with a file that may be cached for a year.
            $router->get('image/{file}', [BannerController::class, 'image'])
                ->where('file', BannerImage::NAME)->withoutMiddleware('web')->name('image');
            $router->post('seen/{ad}', [BannerController::class, 'seen'])
                ->whereNumber('ad')->name('seen');
            $router->get('go/{ad}', [BannerController::class, 'go'])
                ->whereNumber('ad')->name('go');
        });

        Hook::addFilter('admin.menu', function (array $menu) use ($list, $add, $addBanner, $others): array {
            $menu['system'][] = [
                'route' => $list,
                'label' => 'Ads',
                'can' => self::CAPABILITY,
                'icon' => '<path d="M3 11v2a1 1 0 0 0 1 1h2l5 4V6L6 10H4a1 1 0 0 0-1 1z"/><path d="M15 9a4 4 0 0 1 0 6"/><path d="M18 6a8 8 0 0 1 0 12"/>',
                'children' => [
                    ['route' => $list, 'label' => 'All ads', 'can' => self::CAPABILITY, 'match' => $others],
                    ['route' => $add, 'label' => 'Add an ad', 'can' => self::CAPABILITY],
                    ['route' => $addBanner, 'label' => 'Add a banner', 'can' => self::CAPABILITY],
                ],
            ];

            return $menu;
        });

        Hook::addFilter('monetization.slot', fn (Htmlable $content, string $slot, array $context): Htmlable => app(AdPicker::class)->fill($content, $slot, $context));
    }

    public function boot(): void
    {
        //
    }

    /** Whether the page is for somebody who can open the admin. */
    public static function viewerIsStaff(): bool
    {
        return auth()->user()?->can('access-admin') ?? false;
    }
}
