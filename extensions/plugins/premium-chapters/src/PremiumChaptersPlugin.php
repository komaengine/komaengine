<?php

namespace KomaEngine\PremiumChapters;

use App\Engine\Plugins\Contracts\Plugin;
use App\Http\Middleware\EnsureMatureContentAccess;
use App\Http\Middleware\EnsureSeriesIsVisible;
use App\Models\Chapter;
use App\Models\User;
use App\Publishing\ChapterAccessDecision;
use App\Support\Facades\Hook;
use App\Support\Koma;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Routing\Router;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use KomaEngine\PremiumChapters\Admin\PricingPage;
use KomaEngine\PremiumChapters\Admin\SalesPage;
use KomaEngine\PremiumChapters\Admin\SettingsPage;
use KomaEngine\PremiumChapters\Console\ReconcileCommand;
use KomaEngine\PremiumChapters\Http\CheckoutController;
use KomaEngine\PremiumChapters\Http\PurchasesController;
use KomaEngine\PremiumChapters\Http\SubscribeController;
use KomaEngine\PremiumChapters\Http\WebhookController;

/**
 * Premium Chapters: paid chapters, sold one at a time or all together by a
 * site subscription, through the site's own Stripe account with Stripe
 * Checkout. Staff set prices and the plan under Series & Chapters → Premium
 * Chapters; readers buy or subscribe from the locked page and find their
 * unlocks under Purchases on their account page and on My purchases. Refunds
 * and disputes lock a purchase again, and an hourly reconcile repairs anything
 * a webhook missed. Built only on KomaEngine's public plugin seams.
 */
class PremiumChaptersPlugin implements Plugin
{
    public const SLUG = 'premium-chapters';

    public const CAPABILITY = 'premium-chapters.manage';

    /** Where Stripe will send events: /webhooks/premium-chapters/stripe. */
    public const WEBHOOK_PATH = 'stripe';

    public function register(): void
    {
        $context = Koma::plugins()->context(self::SLUG);

        // One lookup per request, shared by every hook below.
        app()->scoped(Entitlements::class);
        app()->scoped(Paywall::class);

        $manage = $context->capability('manage', 'Manage Premium Chapters', ['Administrator']);
        $sales = $context->adminPage('sales', 'sales', SalesPage::class, $manage, 'Premium Chapters sales');
        $pricing = $context->adminPage('pricing', 'pricing', PricingPage::class, $manage, 'Premium Chapters pricing');
        $settings = $context->adminPage('settings', 'settings', SettingsPage::class, $manage, 'Premium Chapters settings');

        Hook::addFilter('admin.menu', function (array $menu) use ($manage, $sales, $pricing, $settings): array {
            $item = [
                'route' => $sales,
                'label' => 'Premium Chapters',
                'can' => $manage,
                'icon' => '<path d="M20.6 13.4 13.4 20.6a2 2 0 0 1-2.8 0L2 12V2h10l8.6 8.6a2 2 0 0 1 0 2.8z"/><path d="M7 7h.01"/>',
                'children' => [
                    ['route' => $sales, 'label' => 'Sales', 'can' => $manage],
                    ['route' => $pricing, 'label' => 'Pricing', 'can' => $manage],
                    ['route' => $settings, 'label' => 'Settings', 'can' => $manage],
                ],
            ];

            // Before 1.5.0 an item inside a section could not have links of its own.
            if (! self::runsOn('1.5.0')) {
                $menu['system'][] = $item;

                return $menu;
            }

            // KomaEngine adds the children of every entry for its section, so this
            // holds even when another plugin returned the menu without the section.
            $menu['primary'][] = ['route' => 'admin.series.index', 'children' => [$item]];

            return $menu;
        });

        // Not asked before 1.5.0.
        Hook::addFilter('monetization.ad_free', fn (bool $adFree, ?User $viewer): bool => $adFree || AdFree::for($viewer));

        // Series early access fixes each chapter's free date when it is published.
        Hook::addAction('chapter.published', fn (Chapter $chapter) => EarlyAccess::fix($chapter));
        Hook::addAction('chapter.saved', fn (Chapter $chapter) => EarlyAccess::clear($chapter));

        Hook::addFilter('chapter.access', fn (
            ChapterAccessDecision $decision,
            Chapter $chapter,
            ?User $viewer,
            string $context,
        ): ChapterAccessDecision => app(Paywall::class)->decide($decision, $chapter, $viewer));

        Hook::addFilter('reader.locked_panel', function (Htmlable $content, ChapterAccessDecision $decision, Chapter $chapter, ?User $viewer): Htmlable {
            $offer = Paywall::denied($decision) ? app(Paywall::class)->offer($chapter) : null;
            if ($offer === null) {
                return $content;
            }

            return new HtmlString(view('premium-chapters::locked-panel', [
                'price' => Currencies::format($offer['price'], (string) $offer['currency']),
                'signedIn' => $viewer !== null,
                'purchasable' => app(Paywall::class)->purchasable($offer),
                'buyUrl' => route('plugin.premium-chapters.buy', [$chapter->series, $chapter->displayNumber()]),
                'purchasesUrl' => route('plugin.premium-chapters.purchases'),
                'plan' => ($plan = Plan::onSale()) !== null ? Plan::label($plan) : null,
                'owes' => $viewer !== null && app(Paywall::class)->owesSubscription($viewer),
                'subscribeUrl' => route('plugin.premium-chapters.subscribe'),
                'chapterId' => $chapter->getKey(),
                'status' => session(CheckoutController::STATUS),
            ])->render());
        });

        Hook::addFilter('chapter.badges', function (array $badges, Collection $chapters, ?User $viewer): array {
            $offers = array_filter(app(Paywall::class)->offers($chapters));
            $owned = $viewer === null ? [] : app(Entitlements::class)->ownedChapterIds($viewer, array_keys($offers));

            foreach ($offers as $id => $offer) {
                $badges[$id][] = match (true) {
                    in_array($id, $owned, true) => 'Unlocked',
                    $offer['sellable'] => Currencies::format($offer['price'], (string) $offer['currency']),
                    default => 'Premium',
                };
            }

            return $badges;
        });

        $context->routes(function (Router $router): void {
            // The reader's own checks, so nothing hidden from a reader can be bought.
            $router->middleware(['auth', EnsureSeriesIsVisible::class, EnsureMatureContentAccess::class])->group(function (Router $router): void {
                $router->post('buy/{series:slug}/{number}', [CheckoutController::class, 'start'])
                    ->middleware('throttle:10,1')
                    ->name('buy');
                $router->get('bought/{series:slug}/{number}', [CheckoutController::class, 'finish'])->name('return');
            });
            $router->middleware('auth')->group(function (Router $router): void {
                $router->get('purchases', PurchasesController::class)->name('purchases');
                $router->post('subscribe', [SubscribeController::class, 'start'])
                    ->middleware('throttle:10,1')
                    ->name('subscribe');
                $router->get('subscribed', [SubscribeController::class, 'finish'])->name('subscribed');
            });
        });

        // Purchases on the reader's account page, with View all to My purchases.
        $context->accountSection(
            'purchases',
            'Purchases',
            fn (User $reader) => PurchasesController::accountSection($reader),
            route: 'purchases',
        );

        $context->webhooks(function (Router $router): void {
            $router->post(self::WEBHOOK_PATH, WebhookController::class)->name('stripe');
        });

        $context->commands([ReconcileCommand::class]);
        $context->schedule('reconcile', 'hourly');
    }

    public function boot(): void
    {
        //
    }

    /** Whether this KomaEngine is the given version, a candidate for it, or later. This plugin also runs on earlier ones. */
    public static function runsOn(string $version): bool
    {
        return version_compare(explode('-', (string) config('koma.version'))[0], $version, '>=');
    }

    /** The endpoint to enter in Stripe → Developers → Webhooks. */
    public static function webhookUrl(): string
    {
        return url('webhooks/'.self::SLUG.'/'.self::WEBHOOK_PATH);
    }
}
