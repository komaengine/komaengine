<?php

namespace KomaEngine\PremiumChapters\Http;

use App\Models\Chapter;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use KomaEngine\PremiumChapters\Entitlements;
use KomaEngine\PremiumChapters\Plan;
use KomaEngine\PremiumChapters\SiteTag;
use KomaEngine\PremiumChapters\StripeConnection;
use KomaEngine\PremiumChapters\StripeCredentials;
use KomaEngine\PremiumChapters\Subscriptions;
use Stripe\Exception\ApiErrorException;

/**
 * Subscribe: a Stripe Checkout Session in subscription mode for the site's
 * plan, then the page Stripe sends the reader back to. Stripe's events (and
 * reconcile) keep the subscription current from then on; the return page
 * only saves the reader a wait for the first one. Readers come back to the
 * chapter they subscribed from, when they may open it, else to My purchases.
 */
final class SubscribeController
{
    public function start(Request $request, Entitlements $entitlements): RedirectResponse
    {
        $user = $request->user();
        $back = $this->backUrl($request->input('chapter'), $user);

        if ($entitlements->subscribes($user)) {
            return redirect($back)->with(CheckoutController::STATUS, 'Your subscription already unlocks every paid chapter.');
        }

        $plan = Plan::onSale();
        if ($plan === null) {
            return redirect($back)->with(CheckoutController::STATUS, 'Subscriptions are not on sale right now.');
        }

        $ids = [...SiteTag::metadata(), 'koma_user_id' => (string) $user->getKey()];
        $chapter = $this->returnChapter($request->input('chapter'), $user);
        $returnUrl = route('plugin.premium-chapters.subscribed', array_filter(['chapter' => $chapter?->getKey()]));

        try {
            $session = StripeConnection::client(StripeCredentials::forSite()->get(StripeCredentials::SECRET_KEY))
                ->checkout->sessions->create(array_filter([
                    'mode' => 'subscription',
                    'line_items' => [['price' => $plan['price'], 'quantity' => 1]],
                    'customer' => Subscriptions::customerFor($user),
                    'client_reference_id' => (string) $user->getKey(),
                    'metadata' => $ids,
                    // Stripe's subscription events carry these, so they name the reader.
                    'subscription_data' => ['metadata' => $ids],
                    // The site's operator is the seller, as for a chapter (see
                    // CheckoutController), so Managed Payments stays off.
                    'managed_payments' => ['enabled' => false],
                    // Stripe fills in {CHECKOUT_SESSION_ID}; it must reach Stripe unencoded.
                    'success_url' => $returnUrl.(str_contains($returnUrl, '?') ? '&' : '?').'session_id={CHECKOUT_SESSION_ID}',
                    'cancel_url' => $back,
                ], fn (mixed $value): bool => $value !== null));
        } catch (ApiErrorException $e) {
            StripeConnection::report('start a subscription Checkout', $e);

            return redirect($back)->with(CheckoutController::STATUS, 'Checkout could not start. Try again in a moment.');
        }

        return redirect()->away((string) $session->url);
    }

    public function finish(Request $request, Subscriptions $subscriptions, Entitlements $entitlements): RedirectResponse
    {
        $user = $request->user();
        $back = $this->backUrl($request->query('chapter'), $user);
        $sessionId = (string) $request->query('session_id', '');
        $pending = 'We have not received your payment yet. If you paid, your subscription starts within a few minutes.';

        if (preg_match('/^cs_[A-Za-z0-9_]{1,250}$/', $sessionId) !== 1) {
            return redirect($back)->with(CheckoutController::STATUS, $pending);
        }

        try {
            $stripe = StripeConnection::client(StripeCredentials::forSite()->get(StripeCredentials::SECRET_KEY));
            $session = $stripe->checkout->sessions->retrieve($sessionId)->toArray();
            $userId = (string) $user->getKey();

            if (($session['mode'] ?? null) !== 'subscription'
                || ($session['status'] ?? null) !== 'complete'
                || ! SiteTag::owns($session['metadata'] ?? null)
                || ($session['metadata']['koma_user_id'] ?? null) !== $userId
                || ($session['client_reference_id'] ?? null) !== $userId
                || ! is_string($session['subscription'] ?? null)) {
                return redirect($back)->with(CheckoutController::STATUS, $pending);
            }

            $subscriptions->sync(Subscriptions::fetch($stripe, $session['subscription']));
        } catch (ApiErrorException) {
            return redirect($back)->with(CheckoutController::STATUS, $pending);
        }

        return $entitlements->subscribes($user)
            ? redirect($back)->with(CheckoutController::STATUS, 'Your subscription is active. Every paid chapter is unlocked.')
            : redirect($back)->with(CheckoutController::STATUS, $pending);
    }

    private function backUrl(mixed $chapterId, User $user): string
    {
        $chapter = $this->returnChapter($chapterId, $user);

        return $chapter !== null
            ? route('reader', [$chapter->series, $chapter->displayNumber()])
            : route('plugin.premium-chapters.purchases');
    }

    /** A published chapter in a series the reader may see, so no hidden URL is ever revealed. */
    private function returnChapter(mixed $chapterId, User $user): ?Chapter
    {
        if (! is_string($chapterId) || ! ctype_digit($chapterId)) {
            return null;
        }

        $chapter = Chapter::query()->published()->with('series')->find((int) $chapterId);

        return $chapter?->series !== null && ($chapter->series->is_public || $user->can('edit_series')) ? $chapter : null;
    }
}
