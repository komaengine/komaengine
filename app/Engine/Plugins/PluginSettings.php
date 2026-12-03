<?php

namespace App\Engine\Plugins;

use App\Engine\Settings\Settings;
use InvalidArgumentException;

/**
 * One plugin's settings, stored in core's settings table under
 * `plugin.<slug>.<key>`. The accessor adds the prefix itself, so a plugin
 * cannot read or write any other key through it. Settings survive disabling
 * the plugin.
 *
 * Secrets are encrypted with the application key, as core's mail password
 * is. Show an operator {@see self::secretHint()}, never the stored value.
 */
final class PluginSettings
{
    public function __construct(
        private readonly string $slug,
        private readonly Settings $settings,
    ) {}

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->settings->get($this->key($key), $default);
    }

    public function has(string $key): bool
    {
        return $this->settings->has($this->key($key));
    }

    public function set(string $key, mixed $value): void
    {
        $this->settings->set($this->key($key), $value);
    }

    /** @param  array<string, mixed>  $values */
    public function setMany(array $values): void
    {
        $prefixed = [];

        foreach ($values as $key => $value) {
            $prefixed[$this->key((string) $key)] = $value;
        }

        $this->settings->setMany($prefixed);
    }

    public function forget(string $key): void
    {
        $this->settings->forget($this->key($key));
    }

    public function getSecret(string $key, string $default = ''): string
    {
        return $this->settings->getSecret($this->key($key), $default);
    }

    /** Store a credential encrypted; null or an empty string clears it. */
    public function setSecret(string $key, ?string $value): void
    {
        $this->settings->setSecret($this->key($key), $value);
    }

    public function hasSecret(string $key): bool
    {
        return $this->settings->hasSecret($this->key($key));
    }

    /**
     * A stored secret as an operator may see it: its last four characters
     * behind a mask, or null when none is stored.
     */
    public function secretHint(string $key): ?string
    {
        $secret = $this->getSecret($key);

        if ($secret === '') {
            return null;
        }

        return '••••'.(mb_strlen($secret) > 8 ? mb_substr($secret, -4) : '');
    }

    /** The full settings key for one of this plugin's keys. */
    public function key(string $key): string
    {
        if (preg_match('/^[a-z0-9_]+(?:[.-][a-z0-9_]+)*$/', $key) !== 1) {
            throw new InvalidArgumentException("Plugin setting keys must be lowercase letters, digits, and underscores, optionally joined by dots or hyphens: [{$key}].");
        }

        return 'plugin.'.$this->slug.'.'.$key;
    }
}
