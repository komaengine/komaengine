<?php

use App\Engine\Plugins\PluginConsole;
use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Console\Migrations\FreshCommand;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule as ScheduleFacade;
use Symfony\Component\Console\Exception\CommandNotFoundException;
use Tests\Fixtures\Plugins\NightShift\AliasedCommand;
use Tests\Fixtures\Plugins\NightShift\AttributeAliasCommand;
use Tests\Fixtures\Plugins\NightShift\AttributedCommand;
use Tests\Fixtures\Plugins\NightShift\HiddenCommand;
use Tests\Fixtures\Plugins\NightShift\RenamingCommand;
use Tests\Fixtures\Plugins\NightShift\TidyCommand;
use Tests\Fixtures\Plugins\NightShift\UppercaseCommand;

uses(RefreshDatabase::class);

require_once __DIR__.'/../Fixtures/plugins/night-shift/night-shift.php';

/**
 * Boots plugins as a new process would: Artisan starts again on the next
 * command and the scheduler builds a new task list. The test application
 * started Artisan and the scheduler before any plugin was enabled.
 */
function restartPluginConsole(): void
{
    app()->forgetInstance(PluginManager::class);
    app()->forgetInstance(PluginConsole::class);
    app(PluginManager::class)->boot();
    app(Kernel::class)->setArtisan(null);
    app()->forgetInstance(Schedule::class);
    ScheduleFacade::clearResolvedInstance();
}

function bootNightShift(?string $mode = null, bool $enabled = true): void
{
    config()->set('koma.paths.plugins', base_path('tests/Fixtures/plugins'));
    app(Settings::class)->set('enabled_plugins', $enabled ? ['night-shift'] : []);
    app(Settings::class)->set('plugin.night-shift.mode', $mode);
    restartPluginConsole();
}

/** @return Collection<int, Event> */
function pluginEvents(string $command): Collection
{
    return collect(app(Schedule::class)->events())
        ->filter(fn (Event $event): bool => str_ends_with((string) $event->command, ' '.$command))
        ->values();
}

/**
 * Core's scheduled tasks, as `routes/console.php` declares them on a fresh
 * scheduler, without any plugin's.
 *
 * @return list<array{string, string, bool, bool, int}>
 */
function coreSchedule(): array
{
    app()->forgetInstance(Schedule::class);
    ScheduleFacade::clearResolvedInstance();
    require base_path('routes/console.php');

    return collect(app(Schedule::class)->events())
        ->reject(fn (Event $event): bool => str_contains((string) $event->command, 'night-shift:'))
        ->map(fn (Event $event): array => [
            $event->getSummaryForDisplay(),
            $event->expression,
            $event->runInBackground,
            $event->withoutOverlapping,
            $event->expiresAt,
        ])
        ->values()
        ->all();
}

test('a plugin command runs while the plugin is enabled and is gone once it is disabled', function () {
    bootNightShift();

    $this->artisan('night-shift:tidy')->expectsOutput('The night shift tidied up.')->assertExitCode(0);
    $this->artisan('night-shift:tidy', ['--quiet-run' => true])->doesntExpectOutput('The night shift tidied up.')->assertExitCode(0);
    expect(Artisan::all())->toHaveKey('night-shift:tidy');

    bootNightShift(enabled: false);

    expect(Artisan::all())->not->toHaveKey('night-shift:tidy')
        ->and(fn () => Artisan::call('night-shift:tidy'))->toThrow(CommandNotFoundException::class);
});

test('a plugin schedules its own command in the background, never overlapping itself', function () {
    bootNightShift();
    $events = pluginEvents('night-shift:tidy');

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('0 * * * *')
        ->and($events[0]->runInBackground)->toBeTrue()
        ->and($events[0]->withoutOverlapping)->toBeTrue()
        ->and($events[0]->expiresAt)->toBe(PluginConsole::OVERLAP_EXPIRY_MINUTES);

    bootNightShift(enabled: false);

    expect(pluginEvents('night-shift:tidy'))->toBeEmpty();
});

test('core scheduled tasks are the same with a plugin task added', function () {
    bootNightShift(enabled: false);
    $without = coreSchedule();

    bootNightShift();
    $with = coreSchedule();

    expect($with)->toBe($without)
        ->and(implode("\n", array_column($without, 0)))->toContain('koma:publish-scheduled', 'koma:update-check', 'koma:scheduler-heartbeat')
        ->and(pluginEvents('night-shift:tidy'))->toHaveCount(1);
});

test('a command that cannot be built is reported and shown, and every other command still works', function () {
    bootNightShift('flaky');

    $this->artisan('night-shift:tidy')->assertExitCode(0);
    $this->artisan('koma:publish-scheduled')->assertExitCode(0);

    $plugins = app(PluginManager::class);
    expect(Artisan::all())->not->toHaveKey('night-shift:flaky')
        ->and($plugins->isEnabled('night-shift'))->toBeTrue()
        ->and($plugins->failures()['night-shift']['stage'])->toBe('commands')
        ->and($plugins->failures()['night-shift']['message'])->toBe('The night-shift fixture command failed on purpose.');
});

test('a command named outside the plugin prefix disables the plugin, as a failing register does', function () {
    bootNightShift('misnamed');

    $plugins = app(PluginManager::class);
    expect($plugins->isEnabled('night-shift'))->toBeFalse()
        ->and($plugins->failures()['night-shift']['stage'])->toBe('register')
        ->and($plugins->failures()['night-shift']['message'])->toBe('Plugin commands must be named [night-shift:<name>] in lowercase words: [tidy].');

    restartPluginConsole();

    expect(Artisan::all())->not->toHaveKey('night-shift:tidy')
        ->and(pluginEvents('night-shift:tidy'))->toBeEmpty();
});

test('a command that renames itself when built is refused and core keeps its own', function () {
    bootNightShift();
    app(PluginConsole::class)->addCommands('night-shift', [RenamingCommand::class]);
    app(Kernel::class)->setArtisan(null);

    expect(Artisan::all()['migrate:fresh'])->toBeInstanceOf(FreshCommand::class)
        ->and(Artisan::all())->not->toHaveKey('night-shift:renaming')
        ->and(app(PluginManager::class)->failures()['night-shift']['message'])
        ->toBe('Plugin command ['.RenamingCommand::class.'] must keep the name [night-shift:renaming] and have no aliases.');
});

test('command and schedule declarations are checked', function (Closure $declare, string $message) {
    bootNightShift();

    expect(fn () => $declare(app(PluginConsole::class)))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'not a command' => [fn (PluginConsole $console) => $console->addCommands('night-shift', [stdClass::class]), 'must be classes that extend Illuminate\Console\Command: [stdClass]'],
    'uppercase name' => [fn (PluginConsole $console) => $console->addCommands('night-shift', [UppercaseCommand::class]), 'in lowercase words: [night-shift:Tidy]'],
    'alias property' => [fn (PluginConsole $console) => $console->addCommands('night-shift', [AliasedCommand::class]), 'cannot have aliases'],
    'alias attribute' => [fn (PluginConsole $console) => $console->addCommands('night-shift', [AttributeAliasCommand::class]), 'in lowercase words: [night-shift:aliased-too|tidy]'],
    'core namespace slug' => [fn (PluginConsole $console) => $console->addCommands('migrate', [TidyCommand::class]), '[migrate] is a core command namespace'],
    'declared twice' => [fn (PluginConsole $console) => $console->addCommands('night-shift', [TidyCommand::class]), 'Plugin command [night-shift:tidy] is declared twice.'],
    'schedule an undeclared command' => [fn (PluginConsole $console) => $console->addSchedule('night-shift', 'sweep', 'daily'), 'declare [night-shift:sweep] with commands() first'],
    'unknown frequency' => [fn (PluginConsole $console) => $console->addSchedule('night-shift', 'tidy', 'everySecond'), 'Unknown schedule [everySecond]'],
]);

test('commands named by attribute, hidden ones included, are accepted', function () {
    bootNightShift();
    app(PluginConsole::class)->addCommands('night-shift', [AttributedCommand::class, HiddenCommand::class]);
    app(PluginConsole::class)->addSchedule('night-shift', 'night-shift:attributed', 'weekly');
    app(Kernel::class)->setArtisan(null);
    app()->forgetInstance(Schedule::class);

    expect(Artisan::all())->toHaveKeys(['night-shift:attributed', 'night-shift:hidden'])
        ->and(Artisan::all()['night-shift:hidden']->isHidden())->toBeTrue()
        ->and(pluginEvents('night-shift:attributed')[0]->expression)->toBe('0 0 * * 0');
});

test('every command namespace core uses is reserved from plugin slugs', function () {
    restartPluginConsole();

    $namespaces = collect(array_keys(Artisan::all()))
        ->filter(fn (string $name): bool => str_contains($name, ':'))
        ->map(fn (string $name): string => strstr($name, ':', true))
        ->unique()
        ->values();

    expect($namespaces->diff(PluginConsole::RESERVED_NAMESPACES)->values()->all())->toBe([]);
});

test('Hello Koma says hello from the command line and once a day from the scheduler', function () {
    Log::spy();
    app(Settings::class)->set('enabled_plugins', ['hello-koma']);
    restartPluginConsole();

    $this->artisan('hello-koma:greet')
        ->expectsOutput('Hello from Koma! This site has 0 published series.')
        ->assertExitCode(0);
    Log::shouldHaveReceived('info')->once()->with('Hello Koma: Hello from Koma! This site has 0 published series.');

    $events = pluginEvents('hello-koma:greet');
    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('0 0 * * *')
        ->and($events[0]->runInBackground)->toBeTrue();

    app(Settings::class)->set('enabled_plugins', []);
    restartPluginConsole();

    expect(Artisan::all())->not->toHaveKey('hello-koma:greet')
        ->and(pluginEvents('hello-koma:greet'))->toBeEmpty();
});
