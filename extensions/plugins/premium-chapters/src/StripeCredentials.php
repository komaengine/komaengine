<?php

namespace KomaEngine\PremiumChapters;

use App\Engine\Plugins\PluginSettings;
use App\Support\Koma;
use Illuminate\Support\Env;

/**
 * The site's Stripe keys. Staff enter them on Premium Chapters → Settings,
 * where the secret key and webhook secret are stored encrypted with
 * `APP_KEY`. A server environment variable, when set, takes the place of
 * the stored value, for Docker sites that keep secrets in their environment.
 * Nothing here returns a secret for display: pages show `hint()`.
 */
final class StripeCredentials
{
    public const PUBLISHABLE_KEY = 'stripe_publishable_key';

    public const SECRET_KEY = 'stripe_secret_key';

    public const WEBHOOK_SECRET = 'stripe_webhook_secret';

    /** @var array<string, string> */
    private const ENVIRONMENT = [
        self::PUBLISHABLE_KEY => 'PREMIUM_CHAPTERS_STRIPE_PUBLISHABLE_KEY',
        self::SECRET_KEY => 'PREMIUM_CHAPTERS_STRIPE_SECRET_KEY',
        self::WEBHOOK_SECRET => 'PREMIUM_CHAPTERS_STRIPE_WEBHOOK_SECRET',
    ];

    private const SECRETS = [self::SECRET_KEY, self::WEBHOOK_SECRET];

    public function __construct(private readonly PluginSettings $settings) {}

    public static function forSite(): self
    {
        return new self(Koma::plugins()->context(PremiumChaptersPlugin::SLUG)->settings());
    }

    /** The value in use, from the environment or the settings; '' when unset. */
    public function get(string $name): string
    {
        $environment = $this->environmentValue($name);

        if ($environment !== '') {
            return $environment;
        }

        return in_array($name, self::SECRETS, true)
            ? $this->settings->getSecret($name)
            : (string) $this->settings->get($name, '');
    }

    public function fromEnvironment(string $name): bool
    {
        return $this->environmentValue($name) !== '';
    }

    public function environmentVariable(string $name): string
    {
        return self::ENVIRONMENT[$name];
    }

    /** Save one from the settings page; '' clears a secret. */
    public function store(string $name, string $value): void
    {
        $value = trim($value);

        if (in_array($name, self::SECRETS, true)) {
            $this->settings->setSecret($name, $value === '' ? null : $value);

            return;
        }

        $value === '' ? $this->settings->forget($name) : $this->settings->set($name, $value);
    }

    /** "••••abcd" for a secret in use, or null when there is none. */
    public function hint(string $name): ?string
    {
        $value = $this->get($name);

        if ($value === '') {
            return null;
        }

        return '••••'.(mb_strlen($value) > 8 ? mb_substr($value, -4) : '');
    }

    /**
     * A secret is stored but cannot be decrypted, as after a restore onto a
     * site with another `APP_KEY`. Staff must enter it again.
     */
    public function unreadable(string $name): bool
    {
        return in_array($name, self::SECRETS, true)
            && ! $this->fromEnvironment($name)
            && $this->settings->has($name)
            && (string) $this->settings->get($name, '') !== ''
            && $this->settings->getSecret($name) === '';
    }

    private function environmentValue(string $name): string
    {
        return trim((string) Env::get(self::ENVIRONMENT[$name], ''));
    }
}
