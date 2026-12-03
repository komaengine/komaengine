<?php

namespace Tests\Fixtures\Plugins\NightShift;

use App\Engine\Plugins\Contracts\Plugin;
use App\Support\Koma;
use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;

/**
 * Declares `night-shift:tidy` and runs it hourly. The `plugin.night-shift.mode`
 * setting adds a command that cannot be built ("flaky") or one with a name
 * outside the plugin's prefix ("misnamed").
 */
class NightShiftPlugin implements Plugin
{
    public function register(): void
    {
        $context = Koma::plugins()->context('night-shift');
        $mode = $context->settings()->get('mode');

        $context->commands(array_values(array_filter([
            TidyCommand::class,
            $mode === 'flaky' ? FlakyCommand::class : null,
            $mode === 'misnamed' ? MisnamedCommand::class : null,
        ])));
        $context->schedule('tidy', 'hourly');
    }

    public function boot(): void {}
}

class TidyCommand extends Command
{
    protected $signature = 'night-shift:tidy {--quiet-run : Print nothing}';

    protected $description = 'Tidy up after the night shift';

    public function handle(): int
    {
        if (! $this->option('quiet-run')) {
            $this->line('The night shift tidied up.');
        }

        return self::SUCCESS;
    }
}

class FlakyCommand extends Command
{
    protected $signature = 'night-shift:flaky';

    public function __construct()
    {
        throw new RuntimeException('The night-shift fixture command failed on purpose.');
    }
}

class MisnamedCommand extends Command
{
    protected $signature = 'tidy';
}

class AliasedCommand extends Command
{
    protected $signature = 'night-shift:aliased';

    protected $aliases = ['migrate:tidy'];
}

class UppercaseCommand extends Command
{
    protected $signature = 'night-shift:Tidy';
}

#[AsCommand(name: 'night-shift:attributed')]
class AttributedCommand extends Command {}

#[AsCommand(name: 'night-shift:hidden', hidden: true)]
class HiddenCommand extends Command {}

#[AsCommand(name: 'night-shift:aliased-too', aliases: ['tidy'])]
class AttributeAliasCommand extends Command {}

class RenamingCommand extends Command
{
    protected $signature = 'night-shift:renaming';

    public function __construct()
    {
        parent::__construct();
        $this->setName('migrate:fresh');
    }
}
