<?php

namespace KomaEngine\PremiumChapters\Http;

use App\Models\Chapter;
use App\Models\User;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use KomaEngine\PremiumChapters\Entitlements;
use KomaEngine\PremiumChapters\Models\Subscription;
use KomaEngine\PremiumChapters\Plan;
use KomaEngine\PremiumChapters\SiteTag;
use KomaEngine\PremiumChapters\StripeConnection;
use KomaEngine\PremiumChapters\StripeCredentials;
use KomaEngine\PremiumChapters\Subscriptions;
use RuntimeException;
use Stripe\Checkout\Session;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;

/**
 * Subscribe: a Stripe Checkout Session in subscription mode for the site's
 * plan, then the page Stripe sends the reader back to. Stripe's events (and
 * reconcile) keep the subscription current from then on; the return page
 * only saves the reader a wait for the first one. Readers come back to the
 * chapter they subscribed from, when they may open it, else to My purchases.
 */
final class SubscribeController
{
    private const LAST_CHECKOUT = 'premium-chapters:subscribe-checkout:';

    private const LOCK = 'premium-chapters:subscribe:';

    /** Longer than Stripe's client waits for an answer. */
    private const LOCK_SECONDS = 120;

    private const LOCK_WAIT = 10;

    /** One at a time per reader, so two clicks at once cannot open two Checkouts. */
    public function start(Request $request, Subscriptions $subscriptions, Entitlements $entitlements): RedirectResponse
    {
        $user = $request->user();
        $back = $this->backUrl($request->input('chapter'), $user);

        try {
            return Cache::lock(self::LOCK.$user->getKey(), self::LOCK_SECONDS)
                ->block(self::LOCK_WAIT, fn (): RedirectResponse => $this->subscribe($request, $user, $back, $subscriptions, $entitlements));
        } catch (LockTimeoutException) {
            return redirect($back)->with(CheckoutController::STATUS, 'Checkout could not start. Try again in a moment.');
        }
    }

    private function subscribe(Request $request, User $user, string $back, Subscriptions $subscriptions, Entitlements $entitlements): RedirectResponse
    {
        if ($entitlements->subscribes($user)) {
            return redirect($back)->with(CheckoutController::STATUS, 'Your subscription already unlocks every paid chapter.');
        }

        $secretKey = StripeCredentials::forSite()->get(StripeCredentials::SECRET_KEY);
        if ($secretKey === '') {
            return redirect($back)->with(CheckoutController::STATUS, 'Subscriptions are not on sale right now.');
        }

        $stripe = StripeConnection::client($secretKey);
        try {
            $open = $this->lastCheckout($stripe, $user, $subscriptions);
        } catch (ApiErrorException $e) {
            // It may have been paid, so another one has to wait for the answer.
            StripeConnection::report('read a subscription Checkout', $e);

            return redirect($back)->with(CheckoutController::STATUS, 'Checkout could not start. Try again in a moment.');
        }
        if ($entitlements->subscribes($user)) {
            return redirect($back)->with(CheckoutController::STATUS, 'Your subscription is active. Every paid chapter is unlocked.');
        }

        foreach (Subscriptions::unpaidFor($user) as $unpaid) {
            if (($answer = $this->payExisting($stripe, $unpaid, $subscriptions, $back)) !== null) {
                return $answer;
            }
        }

        $plan = Plan::onSale();
        if ($plan === null) {
            return redirect($back)->with(CheckoutController::STATUS, 'Subscriptions are not on sale right now.');
        }

        $ids = [...SiteTag::metadata(), 'koma_user_id' => (string) $user->getKey()];
        $chapter = $this->returnChapter($request->input('chapter'), $user);
        $returnUrl = route('plugin.premium-chapters.subscribed', array_filter(['chapter' => $chapter?->getKey()]));

        try {
            // Two open Checkouts could both be paid.
            if ($open !== null) {
                if ($open['price'] === $plan['price'] && $open['return'] === $returnUrl) {
                    return redirect()->away($open['url']);
                }
                $stripe->checkout->sessions->expire($open['id']);
            }

            $session = $this->startCheckout($stripe, array_filter([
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
            // Only the plan is left to be missing: see startCheckout().
            if (StripeConnection::isMissing($e)) {
                report(new RuntimeException('Premium Chapters cannot sell the subscription: its plan is not in the Stripe account the site uses. Save the plan again under Premium Chapters → Settings.'));

                return redirect($back)->with(CheckoutController::STATUS, 'Subscriptions are not on sale right now.');
            }
            StripeConnection::report('start a subscription Checkout', $e);

            return redirect($back)->with(CheckoutController::STATUS, 'Checkout could not start. Try again in a moment.');
        }

        // Stripe closes an unused Checkout after a day.
        Cache::put(self::LAST_CHECKOUT.$user->getKey(), ['id' => (string) $session->id, 'price' => $plan['price'], 'return' => $returnUrl], now()->addDay());

        return redirect()->away((string) $session->url);
    }

    /**
     * The Checkout the reader started before, when it is still open, so
     * another click or tab does not leave two to pay. If they paid it and
     * the site has not heard yet, their subscription is recorded now.
     *
     * @return array{id: string, price: string, return: string, url: string}|null
     *
     * @throws ApiErrorException
     */
    private function lastCheckout(StripeClient $stripe, User $user, Subscriptions $subscriptions): ?array
    {
        $last = Cache::get(self::LAST_CHECKOUT.$user->getKey());
        if (! is_array($last)) {
            return null;
        }

        try {
            $session = $stripe->checkout->sessions->retrieve($last['id'])->toArray();
            if (($session['status'] ?? null) === 'complete' && is_string($session['subscription'] ?? null)) {
                $subscriptions->sync(Subscriptions::fetch($stripe, $session['subscription']));
            }
        } catch (ApiErrorException $e) {
            // Made with other keys: nothing of this account's to pay twice.
            if (StripeConnection::isMissing($e)) {
                return null;
            }

            throw $e;
        }

        return ($session['status'] ?? null) === 'open' && is_string($session['url'] ?? null)
            ? [...$last, 'url' => $session['url']]
            : null;
    }

    /**
     * A reader whose subscription waits for a payment, as after a failed
     * renewal, pays that one on Stripe's page for its invoice: a second
     * Checkout would leave them with two subscriptions once the first is
     * paid. Stripe is asked first, as the site may have missed how it ended.
     * Null when nothing is left to pay for, so the reader may start again.
     */
    private function payExisting(StripeClient $stripe, Subscription $unpaid, Subscriptions $subscriptions, string $back): ?RedirectResponse
    {
        try {
            $subscription = Subscriptions::fetch($stripe, $unpaid->stripe_subscription_id, withInvoice: true);
        } catch (ApiErrorException $e) {
            // Made with other keys, such as test keys: nobody is billed for it here.
            if (StripeConnection::isMissing($e)) {
                return null;
            }
            StripeConnection::report('read a subscription', $e);

            return redirect($back)->with(CheckoutController::STATUS, 'Your subscription is waiting for a payment, and Stripe could not be reached. Try again in a moment.');
        }

        $subscriptions->sync($subscription);
        $status = $subscription['status'] ?? null;

        if (in_array($status, Subscriptions::LIVE_STATUSES, true)) {
            return redirect($back)->with(CheckoutController::STATUS, 'Your subscription is active. Every paid chapter is unlocked.');
        }

        if (in_array($status, Subscriptions::FINAL_STATUSES, true)) {
            return null;
        }

        $invoice = $subscription['latest_invoice'] ?? null;

        return is_array($invoice) && ($invoice['status'] ?? null) === 'open' && is_string($invoice['hosted_invoice_url'] ?? null)
            ? redirect()->away($invoice['hosted_invoice_url'])
            : redirect($back)->with(CheckoutController::STATUS, 'Your subscription is waiting for a payment that cannot be made here. Contact this site before you subscribe again.');
    }

    /**
     * Start a Checkout, for a new Stripe customer when the reader's earlier
     * one is gone: it was deleted, or made with other keys.
     *
     * @param  array<string, mixed>  $params
     */
    private function startCheckout(StripeClient $stripe, array $params): Session
    {
        try {
            return $stripe->checkout->sessions->create($params);
        } catch (ApiErrorException $e) {
            if (! isset($params['customer']) || ! StripeConnection::isMissing($e)) {
                throw $e;
            }
        }

        return $stripe->checkout->sessions->create(array_diff_key($params, ['customer' => true]));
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
