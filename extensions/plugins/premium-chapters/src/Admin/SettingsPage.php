<?php

namespace KomaEngine\PremiumChapters\Admin;

use App\Engine\Plugins\PluginSettings;
use App\Support\Koma;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use KomaEngine\PremiumChapters\AdFree;
use KomaEngine\PremiumChapters\Currencies;
use KomaEngine\PremiumChapters\Models\ChapterPrice;
use KomaEngine\PremiumChapters\Models\SeriesDefault;
use KomaEngine\PremiumChapters\Paywall;
use KomaEngine\PremiumChapters\Plan;
use KomaEngine\PremiumChapters\PremiumChaptersPlugin;
use KomaEngine\PremiumChapters\StripeConnection;
use KomaEngine\PremiumChapters\StripeCredentials;
use KomaEngine\PremiumChapters\StripeEvents;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Stripe\Exception\ApiErrorException;

/**
 * Premium Chapters → Settings: the site currency, the Stripe keys, and the
 * subscription plan. The secret fields are write-only: they start empty,
 * saving leaves a stored secret alone when they are blank, and the page
 * shows only a hint. The route already requires the capability; mount and
 * each action check it again.
 */
#[Layout('components.layouts.admin')]
class SettingsPage extends Component
{
    private const SECRET_FIELDS = [
        StripeCredentials::SECRET_KEY => 'secretKey',
        StripeCredentials::WEBHOOK_SECRET => 'webhookSecret',
    ];

    public string $currency = '';

    public string $publishableKey = '';

    public string $secretKey = '';

    public string $webhookSecret = '';

    /** @var array{ok: bool, message: string}|null */
    public ?array $connection = null;

    /** What the last save or removal of the keys did, shown beside its button. */
    public ?string $saved = null;

    public string $planName = 'All paid chapters';

    public string $planAmount = '';

    public string $planInterval = 'month';

    /** @var array{ok: bool, message: string}|null */
    public ?array $planResult = null;

    public bool $adFree = true;

    /** What the last change of the box for ads did, shown beside it. */
    public ?string $adFreeSaved = null;

    public function mount(): void
    {
        Gate::authorize(PremiumChaptersPlugin::CAPABILITY);

        $this->currency = (string) $this->settings()->get('currency', '');
        $this->publishableKey = (string) $this->settings()->get(StripeCredentials::PUBLISHABLE_KEY, '');
        $this->adFree = AdFree::isOn();
        $this->fillPlan();
    }

    public function save(): void
    {
        Gate::authorize(PremiumChaptersPlugin::CAPABILITY);
        $this->reset('saved', 'planResult');

        $this->validate([
            'currency' => ['required', Rule::in(array_keys(Currencies::options()))],
            'publishableKey' => ['nullable', 'string', 'max:255'],
            // Spaces around a pasted key are dropped; one inside it is a bad copy.
            'secretKey' => ['nullable', 'string', 'max:255', 'regex:/^\s*\S*\s*$/'],
            'webhookSecret' => ['nullable', 'string', 'max:255', 'regex:/^\s*\S*\s*$/'],
        ], [
            'secretKey.regex' => 'A Stripe key has no spaces in it. Copy it again from the Stripe Dashboard.',
            'webhookSecret.regex' => 'A signing secret has no spaces in it. Copy it again from the Stripe Dashboard.',
            'currency.required' => 'Choose the currency this site sells in.',
        ]);

        $current = $this->settings()->get('currency');
        if (is_string($current) && $current !== $this->currency && self::pricesExist()) {
            $this->addError('currency', 'Prices are set in '.strtoupper($current).'. Remove them on the Pricing page before changing the currency.');

            return;
        }

        if (is_string($current) && $current !== $this->currency && Plan::current() !== null) {
            $this->addError('currency', 'The subscription plan is in '.strtoupper($current).'. Stop it below before changing the currency.');

            return;
        }

        $this->settings()->set('currency', $this->currency);

        $credentials = StripeCredentials::forSite();
        $secretKey = $credentials->get(StripeCredentials::SECRET_KEY);
        if (! $credentials->fromEnvironment(StripeCredentials::PUBLISHABLE_KEY)) {
            $credentials->store(StripeCredentials::PUBLISHABLE_KEY, $this->publishableKey);
        }

        foreach (self::SECRET_FIELDS as $name => $property) {
            if (trim($this->{$property}) !== '' && ! $credentials->fromEnvironment($name)) {
                $credentials->store($name, $this->{$property});
            }
        }

        $this->reset('secretKey', 'webhookSecret', 'connection');
        $this->saved = 'Settings saved.';

        if ($credentials->get(StripeCredentials::SECRET_KEY) !== $secretKey) {
            $this->checkPlan();
        }
    }

    /** Remove a stored secret key or webhook secret. */
    public function forget(string $name): void
    {
        Gate::authorize(PremiumChaptersPlugin::CAPABILITY);
        abort_unless(array_key_exists($name, self::SECRET_FIELDS), 404);

        StripeCredentials::forSite()->store($name, '');

        $this->reset('connection');
        $this->saved = $name === StripeCredentials::SECRET_KEY ? 'Secret key removed.' : 'Webhook signing secret removed.';
    }

    public function testConnection(StripeConnection $stripe): void
    {
        Gate::authorize(PremiumChaptersPlugin::CAPABILITY);

        $this->connection = $stripe->test(StripeCredentials::forSite()->get(StripeCredentials::SECRET_KEY));
        if ($this->connection['ok']) {
            $this->checkPlan();
        }
    }

    /**
     * Say so beside the plan when the Stripe account in use does not have it,
     * as after changing test keys to live ones: readers could not subscribe.
     */
    private function checkPlan(): void
    {
        $this->reset('planResult');
        $secretKey = StripeCredentials::forSite()->get(StripeCredentials::SECRET_KEY);
        if ($secretKey === '' || Plan::current() === null) {
            return;
        }

        try {
            if (app(Plan::class)->isMissingFrom(StripeConnection::client($secretKey))) {
                $this->fillPlan();
                $this->planResult = ['ok' => false, 'message' => 'Readers cannot subscribe: this plan is not on sale in the Stripe account the saved key belongs to. That happens when test keys are changed to live ones. Click Save plan to create it there.'];
            }
        } catch (ApiErrorException) {
            // Test connection says what is wrong with the key.
        }
    }

    /** Create the plan's Product and Price in Stripe, replacing the previous pair. */
    public function savePlan(Plan $plan): void
    {
        Gate::authorize(PremiumChaptersPlugin::CAPABILITY);

        $this->validate([
            'planName' => ['required', 'string', 'max:100'],
            'planAmount' => ['required', 'string', 'max:20'],
            'planInterval' => ['required', Rule::in(array_keys(Plan::INTERVALS))],
        ], [
            'planName.*' => 'Name the plan in up to 100 characters; readers see it in Stripe Checkout.',
            'planAmount.required' => 'Enter what the plan costs.',
            'planInterval.*' => 'Choose monthly or yearly billing.',
        ]);

        $currency = Paywall::currency();
        $secretKey = StripeCredentials::forSite()->get(StripeCredentials::SECRET_KEY);
        $amount = $currency !== null ? Currencies::toMinor($this->planAmount, $currency) : null;

        if ($currency === null) {
            $this->addError('planAmount', 'Choose and save the site currency first.');
        } elseif ($secretKey === '') {
            $this->addError('planAmount', 'Save the Stripe secret key first.');
        } elseif ($amount === null || $amount <= 0) {
            $this->addError('planAmount', 'Enter a price above zero in '.strtoupper($currency).', like '.(Currencies::decimals($currency) === 0 ? '500' : '4.99').'.');
        } else {
            $this->planResult = $plan->save(StripeConnection::client($secretKey), trim($this->planName), $amount, $currency, $this->planInterval);
            $this->fillPlan();
        }
    }

    /** Take the plan off sale and archive it in Stripe; subscribers keep theirs. */
    public function stopPlan(Plan $plan): void
    {
        Gate::authorize(PremiumChaptersPlugin::CAPABILITY);

        $secretKey = StripeCredentials::forSite()->get(StripeCredentials::SECRET_KEY);
        $this->planResult = $plan->stop($secretKey !== '' ? StripeConnection::client($secretKey) : null);
        $this->fillPlan();
    }

    /** Saved at once: it is about this site only, and the plan in Stripe stays as it is. */
    public function updatedAdFree(): void
    {
        Gate::authorize(PremiumChaptersPlugin::CAPABILITY);

        AdFree::turn($this->adFree);
        $this->adFreeSaved = $this->adFree ? 'Saved. Subscribers see no ads.' : 'Saved. Subscribers see ads like everyone else.';
    }

    public function render(): View
    {
        $credentials = StripeCredentials::forSite();
        $secrets = [];

        foreach ([
            StripeCredentials::SECRET_KEY => 'Secret key',
            StripeCredentials::WEBHOOK_SECRET => 'Webhook signing secret',
        ] as $name => $label) {
            $secrets[$name] = [
                'label' => $label,
                'property' => self::SECRET_FIELDS[$name],
                'hint' => $credentials->hint($name),
                'environment' => $credentials->fromEnvironment($name) ? $credentials->environmentVariable($name) : null,
                'unreadable' => $credentials->unreadable($name),
            ];
        }

        $plan = Plan::current();

        return view('premium-chapters::settings-page', [
            'currencies' => Currencies::options(),
            'currencyLocked' => match (true) {
                ! is_string($this->settings()->get('currency')) => null,
                self::pricesExist() => 'Prices are set in this currency. Remove them on the Pricing page to change it.',
                $plan !== null => 'The subscription plan is in this currency. Stop it below to change the currency.',
                default => null,
            },
            'plan' => $plan,
            'planLabel' => $plan !== null ? Plan::label($plan) : null,
            'intervals' => Plan::INTERVALS,
            'adFreeAvailable' => AdFree::isAvailable(),
            'webhookEvents' => StripeEvents::HANDLED,
            'publishableEnvironment' => $credentials->fromEnvironment(StripeCredentials::PUBLISHABLE_KEY)
                ? $credentials->environmentVariable(StripeCredentials::PUBLISHABLE_KEY)
                : null,
            'secrets' => $secrets,
            'webhookUrl' => PremiumChaptersPlugin::webhookUrl(),
        ]);
    }

    /** Any price set in the site currency (a free chapter has none). */
    public static function pricesExist(): bool
    {
        return SeriesDefault::query()->whereNotNull('price')->exists()
            || ChapterPrice::query()->where('price', '>', 0)->exists();
    }

    private function fillPlan(): void
    {
        $plan = Plan::current();
        if ($plan !== null) {
            $this->planName = $plan['name'];
            $this->planAmount = Currencies::toAmount($plan['amount'], $plan['currency']);
            $this->planInterval = $plan['interval'];
        }
    }

    private function settings(): PluginSettings
    {
        return Koma::plugins()->context(PremiumChaptersPlugin::SLUG)->settings();
    }
}
