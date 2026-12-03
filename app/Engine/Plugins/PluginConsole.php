<?php

namespace App\Engine\Plugins;

use Illuminate\Console\Application as Artisan;
use Illuminate\Console\Command;
use Illuminate\Console\Parser;
use Illuminate\Console\Scheduling\Schedule;
use InvalidArgumentException;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Throwable;

/**
 * Artisan commands and scheduled tasks that plugins declare through
 * {@see PluginContext::commands()} and {@see PluginContext::schedule()}.
 *
 * Every command is named `<slug>:<name>`, so it can never replace a core
 * command or another plugin's. Commands are added when Artisan starts, and
 * scheduled tasks when the scheduler builds its list, in every process, but
 * only while the plugin is enabled. A scheduled task runs in the background
 * and never overlaps itself, so it cannot hold up core's own tasks.
 */
final class PluginConsole
{
    /**
     * Command namespaces that core and its packages use. A plugin with one of
     * these slugs could replace a core command, so it cannot add commands.
     * A test fails when a dependency brings a namespace that is not listed.
     */
    public const RESERVED_NAMESPACES = [
        'auth', 'cache', 'channel', 'config', 'db', 'env', 'event', 'install',
        'key', 'koma', 'lang', 'livewire', 'make', 'migrate', 'model',
        'notifications', 'optimize', 'package', 'permission', 'pest', 'queue',
        'route', 'sail', 'schedule', 'schema', 'session', 'storage', 'stub',
        'vendor', 'view',
    ];

    /** The schedules a plugin may choose, as Laravel's frequency methods. */
    public const FREQUENCIES = [
        'everyMinute', 'everyFiveMinutes', 'everyTenMinutes', 'everyFifteenMinutes',
        'everyThirtyMinutes', 'hourly', 'daily', 'weekly',
    ];

    /** How long, in minutes, a task that never finished blocks its next run. */
    public const OVERLAP_EXPIRY_MINUTES = 60;

    /** @var array<string, array<string, class-string<Command>>> slug => command name => class */
    private array $commands = [];

    /** @var array<string, array<string, string>> slug => command name => frequency */
    private array $schedules = [];

    public function __construct(private readonly PluginManager $plugins) {}

    /** @param  list<class-string<Command>>  $classes */
    public function addCommands(string $slug, array $classes): void
    {
        if (in_array($slug, self::RESERVED_NAMESPACES, true)) {
            throw new InvalidArgumentException("[{$slug}] is a core command namespace, so this plugin cannot add commands.");
        }

        foreach ($classes as $class) {
            $name = $this->commandName($class);

            if (! str_starts_with($name, $slug.':') || preg_match('/^[a-z0-9]+(?:[-:][a-z0-9]+)*$/', substr($name, strlen($slug) + 1)) !== 1) {
                throw new InvalidArgumentException("Plugin commands must be named [{$slug}:<name>] in lowercase words: [{$name}].");
            }

            if (isset($this->commands[$slug][$name])) {
                throw new InvalidArgumentException("Plugin command [{$name}] is declared twice.");
            }

            $this->commands[$slug][$name] = $class;
        }
    }

    public function addSchedule(string $slug, string $command, string $frequency): void
    {
        $name = str_starts_with($command, $slug.':') ? $command : $slug.':'.$command;

        if (! isset($this->commands[$slug][$name])) {
            throw new InvalidArgumentException("A plugin can schedule only its own commands; declare [{$name}] with commands() first.");
        }

        if (! in_array($frequency, self::FREQUENCIES, true)) {
            throw new InvalidArgumentException("Unknown schedule [{$frequency}]; use one of: ".implode(', ', self::FREQUENCIES).'.');
        }

        $this->schedules[$slug][$name] = $frequency;
    }

    /**
     * Called when Artisan starts. A command that cannot be built is reported
     * and shown on the Plugins screen, and every other command still works.
     */
    public function registerCommands(Artisan $artisan): void
    {
        foreach ($this->commands as $slug => $commands) {
            if (! $this->plugins->isEnabled($slug)) {
                continue;
            }

            foreach ($commands as $name => $class) {
                try {
                    $command = app($class);

                    if ($command->getName() !== $name || $command->getAliases() !== []) {
                        throw new RuntimeException("Plugin command [{$class}] must keep the name [{$name}] and have no aliases.");
                    }

                    $artisan->addCommand($command);
                } catch (Throwable $e) {
                    report($e);
                    $this->plugins->recordRuntimeFailure($slug, 'commands', $e->getMessage());
                }
            }
        }
    }

    /** Called when the scheduler builds its list of tasks. */
    public function registerSchedule(Schedule $schedule): void
    {
        foreach ($this->schedules as $slug => $tasks) {
            if (! $this->plugins->isEnabled($slug)) {
                continue;
            }

            foreach ($tasks as $name => $frequency) {
                $schedule->command($name)
                    ->{$frequency}()
                    ->withoutOverlapping(self::OVERLAP_EXPIRY_MINUTES)
                    ->runInBackground();
            }
        }
    }

    /**
     * A command's name as Laravel reads it, without building the command:
     * its `#[AsCommand]` attribute, else its `$signature`, else its `$name`.
     */
    private function commandName(mixed $class): string
    {
        if (! is_string($class) || ! is_subclass_of($class, Command::class)) {
            $label = is_string($class) ? $class : get_debug_type($class);

            throw new InvalidArgumentException("Plugin commands must be classes that extend Illuminate\\Console\\Command: [{$label}].");
        }

        $reflection = new ReflectionClass($class);
        $defaults = $reflection->getDefaultProperties();

        if (! empty($defaults['aliases'])) {
            throw new InvalidArgumentException("Plugin command [{$class}] cannot have aliases.");
        }

        $attribute = $reflection->getAttributes(AsCommand::class)[0] ?? null;

        // Symfony marks a hidden command with a leading "|" and joins aliases
        // with "|"; an alias is then refused as an unprefixed name.
        return match (true) {
            $attribute !== null => ltrim($attribute->newInstance()->name, '|'),
            is_string($defaults['signature'] ?? null) => Parser::parse($defaults['signature'])[0],
            is_string($defaults['name'] ?? null) => $defaults['name'],
            default => throw new InvalidArgumentException("Plugin command [{$class}] has no name."),
        };
    }
}
