<?php

namespace App\Console\Commands;

use App\Engine\Extensions\ExtensionInstaller;
use App\Engine\Extensions\ExtensionOperationException;
use Illuminate\Console\Command;

class ExtensionUpdate extends Command
{
    protected $signature = 'koma:extension:update
        {type : plugin or theme}
        {slug : the installed package to update from the KomaEngine directory}';

    protected $description = 'Update an installed plugin or theme to the version the KomaEngine directory lists';

    public function handle(ExtensionInstaller $installer): int
    {
        if (($refused = ExtensionCommand::refuse($this)) !== null) {
            return $refused;
        }

        $type = (string) $this->argument('type');

        if (! in_array($type, ['plugin', 'theme'], true)) {
            $this->error('The type must be plugin or theme.');

            return self::INVALID;
        }

        try {
            $package = $installer->update($type, (string) $this->argument('slug'));
        } catch (ExtensionOperationException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Updated {$type} {$package->slug} to {$package->version} (verified, sha256 {$package->sha256}).");

        if ($type === 'plugin') {
            $this->line('Queue workers were asked to restart. If the plugin is enabled and has new database updates, run php artisan migrate --force once.');
        }

        return self::SUCCESS;
    }
}
