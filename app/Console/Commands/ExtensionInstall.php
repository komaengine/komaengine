<?php

namespace App\Console\Commands;

use App\Engine\Extensions\ExtensionInstaller;
use App\Engine\Extensions\ExtensionOperationException;
use Illuminate\Console\Command;

class ExtensionInstall extends Command
{
    protected $signature = 'koma:extension:install
        {type : plugin or theme}
        {slug? : install this package from the KomaEngine directory}
        {--file= : install a package ZIP from this server instead}';

    protected $description = 'Install a plugin or theme from the KomaEngine directory or a ZIP file';

    public function handle(ExtensionInstaller $installer): int
    {
        if (($refused = ExtensionCommand::refuse($this)) !== null) {
            return $refused;
        }

        $type = (string) $this->argument('type');
        $slug = $this->argument('slug');
        $file = $this->option('file');

        if (! in_array($type, ['plugin', 'theme'], true) || (($slug === null) === ($file === null))) {
            $this->error('Give the type (plugin or theme) and either a slug from the directory or --file=PATH.');

            return self::INVALID;
        }

        try {
            $package = $file !== null
                ? $installer->installFromUpload($type, (string) $file)
                : $installer->installFromDirectory($type, (string) $slug);
        } catch (ExtensionOperationException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Installed {$type} {$package->slug} {$package->version} ("
            .($package->verified ? 'verified' : 'uploaded, not verified').", sha256 {$package->sha256}).");
        $this->line($type === 'plugin'
            ? 'Enable it under Admin → Plugins, or it stays off.'
            : 'Activate it under Admin → Themes when you are ready.');

        return self::SUCCESS;
    }
}
