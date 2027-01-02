<?php

namespace KomaEngine\PremiumChapters;

use App\Models\Chapter;
use App\Models\User;
use App\Publishing\ChapterAccessDecision;
use App\Support\Koma;
use Illuminate\Support\Collection;
use KomaEngine\PremiumChapters\Models\Subscription;

/**
 * Which chapters are paid right now and who may read them anyway. Bound per
 * request: a reader page asks once per chapter and each page image asks
 * again, so prices and unlocks are looked up once.
 *
 * A paid chapter opens for a reader who unlocked it, for staff who manage
 * Premium Chapters or edit series, and for everyone once its free date has
 * passed. Everyone else is denied: signed out with `sign_in_required`, so
 * the locked page offers KomaEngine's own Sign in, and signed in with
 * `purchase_required`, each with the locked page's {@see message()}; the
 * panel holds only the buttons. KomaEngine asks only about chapters it
 * already allows, so a paid chapter that is unpublished or in a hidden
 * series stays hidden from buyers too.
 */
final class Paywall
{
    public const PURCHASE_REQUIRED = 'purchase_required';

    /** @var array<int, array{price: int, currency: ?string, sellable: bool, from: string, free_from: ?\Carbon\CarbonInterface}|null> */
    private array $offers = [];

    /** @var array<int, bool> */
    private array $unpaid = [];

    public function __construct(private readonly Entitlements $entitlements) {}

    public function decide(ChapterAccessDecision $decision, Chapter $chapter, ?User $viewer): ChapterAccessDecision
    {
        $offer = $this->offer($chapter);
        if ($offer === null) {
            return $decision;
        }

        if ($viewer !== null && ($this->isStaff($viewer) || $this->entitlements->has($viewer, $chapter))) {
            return $decision;
        }

        return $decision->deny(
            $viewer === null ? ChapterAccessDecision::SIGN_IN_REQUIRED : self::PURCHASE_REQUIRED,
            $this->message($offer, $viewer !== null, $viewer !== null && $this->owesSubscription($viewer)),
        );
    }

    /**
     * What the locked page says about a paid chapter: how to get it, and when
     * it becomes free. Prices, the plan, and the date are short, so it stays
     * well inside KomaEngine's 300 characters.
     *
     * @param  array{price: int, currency: ?string, sellable: bool, free_from: ?\Carbon\CarbonInterface}  $offer
     */
    public function message(array $offer, bool $signedIn, bool $owesSubscription = false): string
    {
        $price = Currencies::format($offer['price'], (string) $offer['currency']);
        $plan = ($plan = Plan::onSale()) !== null ? Plan::label($plan) : null;
        $buy = $this->purchasable($offer);

        $message = match (true) {
            $owesSubscription && $buy => "Your subscription is waiting for a payment. Pay it to read every paid chapter, or buy this chapter for {$price}.",
            $owesSubscription => 'Your subscription is waiting for a payment. Pay it to read this and every other paid chapter.',
            $buy && $plan !== null && $signedIn => "Buy this chapter for {$price}, or subscribe for {$plan} to read every paid chapter.",
            $buy && $plan !== null => "Sign in to buy this chapter for {$price}, or to subscribe for {$plan} and read every paid chapter.",
            $buy && $signedIn => "Buy this chapter for {$price} to read it.",
            $buy => "Sign in to buy this chapter for {$price}.",
            $plan !== null && $signedIn => "Subscribe for {$plan} to read this and every other paid chapter.",
            $plan !== null => "Sign in to subscribe for {$plan} and read this and every other paid chapter.",
            default => 'This chapter is paid and not on sale right now.',
        };

        if ($plan !== null && ! $owesSubscription && AdFree::isWorthSaying()) {
            $message .= ' Subscribers see no ads.';
        }

        return $offer['free_from'] === null
            ? $message
            : $message.' It is free for everyone from '.$offer['free_from']->format('j M Y').'.';
    }

    /**
     * Whether the reader has a subscription that waits for a payment, as after
     * a failed renewal. They are offered to pay it, never a second one.
     */
    public function owesSubscription(User $viewer): bool
    {
        return $this->unpaid[$viewer->getKey()] ??= Subscriptions::unpaidFor($viewer)->contains(fn (Subscription $unpaid): bool => ! Subscriptions::isMissing($unpaid))
            && StripeCredentials::forSite()->get(StripeCredentials::SECRET_KEY) !== '';
    }

    /**
     * Whether the paywall itself denied the chapter, so it may be offered for
     * sale. KomaEngine also names this module when it closes every chapter
     * because the module failed (`plugin_error`); nothing is sold then.
     */
    public static function denied(ChapterAccessDecision $decision): bool
    {
        return $decision->deniedBy() === PremiumChaptersPlugin::SLUG
            && in_array($decision->reason(), [ChapterAccessDecision::SIGN_IN_REQUIRED, self::PURCHASE_REQUIRED], true);
    }

    /**
     * The chapter's price while it is paid, or null once it is free.
     *
     * @return array{price: int, currency: ?string, sellable: bool, from: string, free_from: ?\Carbon\CarbonInterface}|null
     */
    public function offer(Chapter $chapter): ?array
    {
        return $this->offers(new Collection([$chapter]))[$chapter->id];
    }

    /**
     * @param  Collection<int, Chapter>  $chapters
     * @return array<int, array{price: int, currency: ?string, sellable: bool, from: string, free_from: ?\Carbon\CarbonInterface}|null>
     */
    public function offers(Collection $chapters): array
    {
        $missing = $chapters->reject(fn (Chapter $chapter): bool => array_key_exists($chapter->id, $this->offers));

        if ($missing->isNotEmpty()) {
            foreach (Pricing::forChapters($missing, self::currency()) as $id => $price) {
                $paid = $price['price'] !== null && ($price['free_from'] === null || now()->lt($price['free_from']));
                $this->offers[$id] = $paid ? $price : null;
            }
        }

        return $chapters->mapWithKeys(fn (Chapter $chapter): array => [$chapter->id => $this->offers[$chapter->id]])->all();
    }

    /** Staff read every chapter: page previews in the admin depend on it. */
    public function isStaff(User $viewer): bool
    {
        return $viewer->can(PremiumChaptersPlugin::CAPABILITY) || $viewer->can('edit_series');
    }

    /**
     * Whether Buy can start a Checkout for this offer: a price in the site
     * currency and a secret key to create the session with.
     *
     * @param  array{sellable: bool}  $offer
     */
    public function purchasable(array $offer): bool
    {
        return $offer['sellable'] && StripeCredentials::forSite()->get(StripeCredentials::SECRET_KEY) !== '';
    }

    public static function currency(): ?string
    {
        $currency = Koma::plugins()->context(PremiumChaptersPlugin::SLUG)->settings()->get('currency');

        return is_string($currency) && Currencies::has($currency) ? $currency : null;
    }
}
