<?php

namespace App\Console\Commands;

use App\Engine\Extensions\ExtensionDirectory;
use App\Engine\Extensions\ExtensionOperationException;
use App\Engine\Plugins\PluginManager;
use App\Engine\Themes\ThemeManager;
use Illuminate\Console\Command;

class ExtensionList extends Command
{
    protected $signature = 'koma:extension:list
        {--updates : also ask the KomaEngine directory for newer versions of installed extensions}';

    protected $description = 'List bundled and installed plugins and themes';

    public function handle(PluginManager $plugins, ThemeManager $themes, ExtensionDirectory $directory): int
    {
        $rows = [];
        $installed = [];

        foreach ($plugins->all() as $plugin) {
            $rows[] = ['plugin', $plugin['slug'], $plugin['version'], $plugin['source'], $plugin['enabled'] ? 'enabled' : 'disabled'];
            if ($plugin['source'] === 'installed') {
                $installed[] = ['type' => 'plugin', 'slug' => $plugin['slug'], 'version' => (string) $plugin['version']];
            }
        }

        foreach ($themes->all() as $theme) {
            $rows[] = ['theme', $theme['slug'], $theme['version'], $theme['source'], $theme['active'] ? 'active' : ''];
            if ($theme['source'] === 'installed') {
                $installed[] = ['type' => 'theme', 'slug' => $theme['slug'], 'version' => (string) $theme['version']];
            }
        }

        $updates = [];

        if ($this->option('updates')) {
            try {
                // Ask now, as Check for updates does, not the copy cached
                // for an hour by the last install or listing.
                $directory->index(refresh: true);
                $updates = $directory->updatesFor($installed);
            } catch (ExtensionOperationException $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }
        }

        $this->table(
            ['Type', 'Slug', 'Version', 'Source', 'State', ...($this->option('updates') ? ['Update'] : [])],
            array_map(fn (array $row) => $this->option('updates')
                ? [...$row, $updates["{$row[0]}:{$row[1]}"]['version'] ?? '']
                : $row, $rows),
        );

        foreach ([...$plugins->rejected(), ...$themes->rejected()] as $rejected) {
            $this->warn("Not loaded: {$rejected['folder']}: {$rejected['reason']}");
        }

        return self::SUCCESS;
    }
}
