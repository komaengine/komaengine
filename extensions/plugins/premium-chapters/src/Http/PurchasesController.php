<?php

namespace KomaEngine\PremiumChapters\Http;

use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use KomaEngine\PremiumChapters\AdFree;
use KomaEngine\PremiumChapters\Entitlements;
use KomaEngine\PremiumChapters\Models\Entitlement;
use KomaEngine\PremiumChapters\Paywall;
use KomaEngine\PremiumChapters\Plan;
use KomaEngine\PremiumChapters\Subscriptions;

/**
 * My purchases: the signed-in reader's subscription and own chapter
 * unlocks, in the active theme, with Subscribe when they have none. The
 * reader's account page shows the newest of them as its Purchases section.
 */
final class PurchasesController
{
    /** How many unlocks the account page's Purchases section lists. */
    public const ACCOUNT_ROWS = 5;

    public function __invoke(Request $request, Entitlements $entitlements, Paywall $paywall): View
    {
        $user = $request->user();
        $plan = Plan::onSale();

        return view('premium-chapters::purchases', [
            'subscription' => Subscriptions::latestFor($user),
            'subscribes' => $entitlements->subscribes($user),
            'owes' => ! $entitlements->subscribes($user) && $paywall->owesSubscription($user),
            'plan' => $plan !== null ? Plan::label($plan) : null,
            'adFree' => AdFree::isWorthSaying(),
            'status' => session(CheckoutController::STATUS),
            'entitlements' => self::unlocks($user)->get(),
        ]);
    }

    /**
     * The account page's Purchases section: the reader's live subscription
     * and five newest unlocks, or nothing when they have neither.
     */
    public static function accountSection(User $reader): ?View
    {
        $subscribes = app(Entitlements::class)->subscribes($reader);
        $entitlements = self::unlocks($reader)->limit(self::ACCOUNT_ROWS)->get();

        if (! $subscribes && $entitlements->isEmpty()) {
            return null;
        }

        return view('premium-chapters::account-purchases', [
            'subscription' => $subscribes ? Subscriptions::latestFor($reader) : null,
            'entitlements' => $entitlements,
        ]);
    }

    /** The reader's own chapter unlocks, revoked ones included, newest first. */
    private static function unlocks(User $user): Builder
    {
        return Entitlement::query()
            ->where('kind', Entitlement::KIND_CHAPTER)
            ->where('user_id', $user->getKey())
            ->with('chapter.series')
            ->orderByDesc('granted_at')->orderByDesc('id');
    }
}
