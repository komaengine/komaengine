<?php

namespace App\Console\Commands;

use App\Engine\Extensions\ExtensionInstaller;
use App\Engine\Extensions\ExtensionOperationException;
use Illuminate\Console\Command;

class ExtensionDelete extends Command
{
    protected $signature = 'koma:extension:delete
        {type : plugin or theme}
        {slug : the installed package to delete}';

    protected $description = "Delete an installed plugin or theme's files (its data stays)";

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
            $installer->delete($type, (string) $this->argument('slug'));
        } catch (ExtensionOperationException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->info("Deleted the {$type} {$this->argument('slug')}. Its database tables and settings stay.");

        return self::SUCCESS;
    }
}
