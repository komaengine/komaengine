<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/** Shared guard for the commands that change extension files. */
final class ExtensionCommand
{
    /**
     * Files written as root would stop the web user updating or deleting them
     * later, so the changing commands refuse to run as root.
     */
    public static function refuse(Command $command): ?int
    {
        if (! $command->getLaravel()->environment('testing')
            && function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $command->error('Refusing to run as root. Run this as the application user, for example with gosu www-data or sudo -u www-data.');

            return Command::FAILURE;
        }

        return null;
    }
}
