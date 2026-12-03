<?php

namespace KomaEngine\PremiumChapters\Http;

use App\Models\Chapter;
use App\Models\Series;
use App\Publishing\ChapterAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use KomaEngine\PremiumChapters\Entitlements;
use KomaEngine\PremiumChapters\Paywall;
use KomaEngine\PremiumChapters\SiteTag;
use KomaEngine\PremiumChapters\StripeConnection;
use KomaEngine\PremiumChapters\StripeCredentials;
use RuntimeException;
use Stripe\Exception\ApiErrorException;

/**
 * Buy: a signed-in reader starts a Stripe Checkout for one locked chapter,
 * and comes back to the chapter. The routes carry KomaEngine's series
 * visibility and mature-content checks, as the reader does. Coming back
 * never trusts the URL: the session is read from Stripe with the site's
 * secret key and must be paid and name this reader and chapter.
 */
final class CheckoutController
{
    public const STATUS = 'premium-chapters.status';

    public function start(Request $request, Series $series, string $number, ChapterAccess $access, Paywall $paywall): RedirectResponse
    {
        $chapter = $this->chapter($series, $number);
        $user = $request->user();
        $reader = $this->readerUrl($series, $chapter);

        $decision = $access->decide($chapter, $user, ChapterAccess::READER);
        abort_if($decision->deniedByCore(), 404);
        if ($decision->allowed()) {
            return redirect($reader);
        }

        $offer = $paywall->offer($chapter);
        if (! Paywall::denied($decision) || $offer === null || ! $paywall->purchasable($offer)) {
            return redirect($reader)->with(self::STATUS, 'This chapter is not on sale right now.');
        }

        $ids = [
            ...SiteTag::metadata(),
            'koma_user_id' => (string) $user->getKey(),
            'koma_chapter_id' => (string) $chapter->getKey(),
        ];

        try {
            $session = StripeConnection::client(StripeCredentials::forSite()->get(StripeCredentials::SECRET_KEY))
                ->checkout->sessions->create([
                    'mode' => 'payment',
                    'line_items' => [[
                        'quantity' => 1,
                        'price_data' => [
                            'currency' => $offer['currency'],
                            'unit_amount' => $offer['price'],
                            'product_data' => ['name' => $series->title.' · Chapter '.$chapter->displayNumber()],
                        ],
                    ]],
                    'client_reference_id' => (string) $user->getKey(),
                    'metadata' => $ids,
                    // Refunds and disputes arrive on the payment, so it names the chapter too.
                    'payment_intent_data' => ['metadata' => $ids],
                    // New Stripe accounts default to Managed Payments, which makes
                    // Stripe the seller and needs a tax code on every product. The
                    // site's operator is the seller here, so it stays off.
                    'managed_payments' => ['enabled' => false],
                    // Stripe fills in {CHECKOUT_SESSION_ID}; it must reach Stripe unencoded.
                    'success_url' => route('plugin.premium-chapters.return', [$series, $chapter->displayNumber()]).'?session_id={CHECKOUT_SESSION_ID}',
                    'cancel_url' => $reader,
                ]);
        } catch (ApiErrorException $e) {
            // Stripe's message can quote part of a key, so log only its kind.
            report(new RuntimeException('Premium Chapters could not start a Stripe Checkout: '.class_basename($e).' (HTTP '.($e->getHttpStatus() ?? 'none').').'));

            return redirect($reader)->with(self::STATUS, 'Checkout could not start. Try again in a moment.');
        }

        return redirect()->away((string) $session->url);
    }

    public function finish(Request $request, Series $series, string $number, Entitlements $entitlements): RedirectResponse
    {
        $chapter = $this->chapter($series, $number);
        $reader = $this->readerUrl($series, $chapter);
        $sessionId = (string) $request->query('session_id', '');
        $pending = 'We have not received your payment yet. If you paid, this chapter unlocks within a few minutes.';

        if (preg_match('/^cs_[A-Za-z0-9_]{1,250}$/', $sessionId) !== 1) {
            return redirect($reader)->with(self::STATUS, $pending);
        }

        try {
            $session = StripeConnection::client(StripeCredentials::forSite()->get(StripeCredentials::SECRET_KEY))
                ->checkout->sessions->retrieve($sessionId);
        } catch (ApiErrorException) {
            return redirect($reader)->with(self::STATUS, $pending);
        }

        $entitlement = $entitlements->grantFromCheckout($session->toArray(), $request->user(), $chapter);

        return $entitlement !== null && $entitlement->revoked_at === null
            ? redirect($reader)
            : redirect($reader)->with(self::STATUS, $pending);
    }

    private function chapter(Series $series, string $number): Chapter
    {
        return $series->chapters()->published()->where('number', $number)->firstOrFail();
    }

    private function readerUrl(Series $series, Chapter $chapter): string
    {
        return route('reader', [$series, $chapter->displayNumber()]);
    }
}
