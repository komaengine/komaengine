<?php

namespace App\Engine\Extensions;

use App\Engine\Settings\Settings;

/**
 * The last 50 extension installs, updates, and deletes, newest first, kept in
 * settings so they appear in backups with the rest of the site.
 */
final class ExtensionHistory
{
    public const SETTING = 'extension_history';

    /** Where each installed extension came from, for its label on the admin screens. */
    public const SOURCES_SETTING = 'extension_sources';

    public const KEEP = 50;

    public function __construct(private readonly Settings $settings) {}

    /**
     * @param  'install'|'update'|'delete'  $action
     * @param  'plugin'|'theme'  $type
     * @param  'directory'|'upload'|null  $source
     */
    public function record(string $action, string $type, string $slug, ?string $version, ?string $source, bool $verified): void
    {
        $entry = [
            'at' => now()->utc()->toIso8601String(),
            'user_id' => auth()->id(),
            'action' => $action,
            'type' => $type,
            'slug' => $slug,
            'version' => $version,
            'source' => $source,
            'verified' => $verified,
        ];

        $sources = $this->sources();
        $key = "{$type}:{$slug}";

        if ($action === 'delete') {
            unset($sources[$key]);
        } else {
            $sources[$key] = ['source' => $source, 'verified' => $verified, 'version' => $version];
        }

        $this->settings->setMany([
            self::SETTING => array_slice([$entry, ...$this->all()], 0, self::KEEP),
            self::SOURCES_SETTING => $sources,
        ]);
    }

    /**
     * How an installed extension arrived, or null for one placed by hand or by
     * a restore.
     *
     * @return array{source: ?string, verified: bool, version: ?string}|null
     */
    public function sourceOf(string $type, string $slug): ?array
    {
        $source = $this->sources()["{$type}:{$slug}"] ?? null;

        return is_array($source) ? $source + ['source' => null, 'verified' => false, 'version' => null] : null;
    }

    /** @return array<string, array<string, mixed>> */
    private function sources(): array
    {
        $stored = $this->settings->get(self::SOURCES_SETTING, []);

        return is_array($stored) ? $stored : [];
    }

    /** @return list<array<string, mixed>> */
    public function all(): array
    {
        $stored = $this->settings->get(self::SETTING, []);

        return is_array($stored) ? array_values(array_filter($stored, 'is_array')) : [];
    }
}
