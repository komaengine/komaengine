<?php

namespace App\Console\Commands;

use App\Engine\Updates\CoreUpdateException;
use App\Engine\Updates\CoreUpdater;
use Illuminate\Console\Command;

/**
 * Advances a requested core update by at most one phase, then returns. The
 * scheduler runs it every minute, so each phase gets a fresh process. With
 * no update under way it checks that one file is absent and that storage/app
 * is there, and stops; storage/app is missing only while a stopped switch or
 * rollback has left storage/ in the folder beside the site.
 */
class RunCoreUpdate extends Command
{
    protected $signature = 'koma:update:run
        {--cancel : Cancel a requested or staged update and delete what it downloaded and unpacked}';

    protected $description = 'Advance a requested core update by one step, or cancel it';

    public function handle(): int
    {
        if (! is_file(storage_path('app/updates/state.json'))) {
            if ($this->option('cancel')) {
                $this->error('No update has been requested.');

                return self::FAILURE;
            }

            if (is_dir(storage_path('app'))) {
                return self::SUCCESS;
            }
        }

        $updater = $this->laravel->make(CoreUpdater::class);

        if ($this->option('cancel')) {
            try {
                $state = $updater->cancel('the command line');
            } catch (CoreUpdateException $exception) {
                $this->error($exception->getMessage());

                return self::FAILURE;
            }

            $this->info("The update to {$state['to']} is cancelled; its download and unpacked files are deleted.");

            return self::SUCCESS;
        }

        $outcome = $updater->run();

        if ($outcome !== null) {
            $this->line($outcome);
        }

        return self::SUCCESS;
    }
}
