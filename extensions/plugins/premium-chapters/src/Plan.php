<?php

namespace KomaEngine\PremiumChapters;

use App\Engine\Plugins\PluginSettings;
use App\Support\Koma;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;

/**
 * The site's one subscription plan (P0 decision 8): a name, an amount in the
 * site currency, and monthly or yearly billing. Saving creates a Product and
 * a recurring Price in the site's Stripe account and archives the previous
 * pair, so new subscribers get the new plan while current subscribers keep
 * the price they signed up at, as Stripe does. Stopping archives the pair;
 * current subscriptions carry on until they end.
 */
final class Plan
{
    public const INTERVALS = ['month' => 'a month', 'year' => 'a year'];

    private const SETTING = 'plan';

    /** @return array{name: string, amount: int, currency: string, interval: string, product: string, price: string}|null */
    public static function current(): ?array
    {
        $plan = self::settings()->get(self::SETTING);

        return is_array($plan) && is_string($plan['price'] ?? null) && is_int($plan['amount'] ?? null)
            && is_string($plan['currency'] ?? null) && isset(self::INTERVALS[$plan['interval'] ?? ''])
            ? $plan
            : null;
    }

    /** "USD 9.99 a month". */
    public static function label(array $plan): string
    {
        return Currencies::format($plan['amount'], $plan['currency']).' '.self::INTERVALS[$plan['interval']];
    }

    /**
     * The plan readers can subscribe to now: one in the site currency, with
     * a secret key to start Checkout with.
     *
     * @return array{name: string, amount: int, currency: string, interval: string, product: string, price: string}|null
     */
    public static function onSale(): ?array
    {
        $plan = self::current();

        return $plan !== null && $plan['currency'] === Paywall::currency()
            && StripeCredentials::forSite()->get(StripeCredentials::SECRET_KEY) !== ''
            ? $plan
            : null;
    }

    /** @return array{ok: bool, message: string} */
    public function save(StripeClient $stripe, string $name, int $amount, string $currency, string $interval): array
    {
        $previous = self::current();
        if ($previous !== null && [$previous['name'], $previous['amount'], $previous['currency'], $previous['interval']] === [$name, $amount, $currency, $interval]) {
            try {
                if (! $this->isMissingFrom($stripe)) {
                    return ['ok' => true, 'message' => 'The plan is unchanged.'];
                }
            } catch (ApiErrorException $e) {
                StripeConnection::report('read the plan', $e);

                return ['ok' => false, 'message' => 'Stripe could not be read, so nothing changed. Check the secret key with Test connection, then try again.'];
            }

            $previous = null;
        }

        $metadata = SiteTag::metadata();
        $product = null;

        try {
            $product = $stripe->products->create(['name' => $name, 'metadata' => $metadata]);
            $price = $stripe->prices->create([
                'product' => $product->id,
                'currency' => $currency,
                'unit_amount' => $amount,
                'recurring' => ['interval' => $interval],
                'metadata' => $metadata,
            ]);
        } catch (ApiErrorException $e) {
            StripeConnection::report('save the plan', $e);
            if ($product !== null) {
                $this->archive($stripe, null, (string) $product->id);
            }

            return ['ok' => false, 'message' => 'Stripe did not accept the plan, so nothing changed. Check the secret key with Test connection, then try again.'];
        }

        self::settings()->set(self::SETTING, [
            'name' => $name,
            'amount' => $amount,
            'currency' => $currency,
            'interval' => $interval,
            'product' => (string) $product->id,
            'price' => (string) $price->id,
        ]);

        if ($previous !== null && ! $this->archive($stripe, $previous['price'], $previous['product'])) {
            return ['ok' => true, 'message' => 'Plan saved. The previous plan could not be archived in Stripe; archive it in the Stripe Dashboard so nobody new can buy it.'];
        }

        return ['ok' => true, 'message' => $previous === null
            ? 'Plan saved. Readers can now subscribe.'
            : 'Plan saved. New subscribers get the new plan; current subscribers keep theirs.'];
    }

    /**
     * Without a client (no secret key), the plan only comes off sale here.
     *
     * @return array{ok: bool, message: string}
     */
    public function stop(?StripeClient $stripe): array
    {
        $plan = self::current();
        if ($plan === null) {
            return ['ok' => true, 'message' => 'There is no plan to stop.'];
        }

        self::settings()->forget(self::SETTING);

        return ['ok' => true, 'message' => $this->archive($stripe, $plan['price'], $plan['product'])
            ? 'Subscriptions are no longer on sale. Current subscribers keep theirs until it ends.'
            : 'Subscriptions are no longer on sale here, but the plan could not be archived in Stripe; archive it in the Stripe Dashboard.'];
    }

    /**
     * Whether the plan on sale cannot be sold with this Stripe account: its
     * Price belongs to another account, as test-mode ones do once the site
     * uses live keys, or it or its Product was archived in the Stripe
     * Dashboard.
     *
     * @throws ApiErrorException when Stripe cannot be read
     */
    public function isMissingFrom(StripeClient $stripe): bool
    {
        $plan = self::current();
        if ($plan === null) {
            return false;
        }

        try {
            $price = $stripe->prices->retrieve($plan['price'], ['expand' => ['product']])->toArray();

            return ($price['active'] ?? false) !== true || ($price['product']['active'] ?? true) !== true;
        } catch (ApiErrorException $e) {
            return StripeConnection::isMissing($e) ? true : throw $e;
        }
    }

    /**
     * Archive a Price and its Product; false when Stripe refused or cannot be
     * reached. One this account does not have cannot be bought here either,
     * so it needs no archiving.
     */
    private function archive(?StripeClient $stripe, ?string $price, string $product): bool
    {
        if ($stripe === null) {
            return false;
        }

        try {
            if ($price !== null) {
                $stripe->prices->update($price, ['active' => false]);
            }
            $stripe->products->update($product, ['active' => false]);
        } catch (ApiErrorException $e) {
            if (StripeConnection::isMissing($e)) {
                return true;
            }
            StripeConnection::report('archive a plan', $e);

            return false;
        }

        return true;
    }

    private static function settings(): PluginSettings
    {
        return Koma::plugins()->context(PremiumChaptersPlugin::SLUG)->settings();
    }
}
