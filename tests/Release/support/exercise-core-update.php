<?php

/*
 * Checks a flat-file install through a one-click core update for
 * tests/Release/self-update-smoke.sh.
 *
 *   request                 Record this process's PHP as the website's facts
 *                           (the smoke has no web server process to report
 *                           them), click Check now, and request the update.
 *   fingerprint <file>      Write every table's row count and checksum.
 *   same-data <file>        The database matches that fingerprint.
 *   done <version>          The update finished: phase done, maintenance off,
 *                           the site runs <version>, the previous tree kept.
 *   rolled-back <version> [guard]
 *                           The update rolled back and was reported: phase
 *                           rolled_back, maintenance off, the site runs
 *                           <version>, the failed tree kept. With `guard`,
 *                           artisan's boot guard did the rollback.
 *   failed <version> <text> The update did not go ahead: phase failed with
 *                           <text> in its error, maintenance off, the site
 *                           still runs <version>.
 *   refused <serial> <text> Check now refuses the manifest with <text> in
 *                           its error, and the highest manifest serial
 *                           accepted stays <serial>.
 */

use App\Engine\Trust\SignedDocument;
use App\Engine\Updates\CoreUpdateEligibility;
use App\Engine\Updates\CoreUpdateFeed;
use App\Engine\Updates\CoreUpdater;
use App\Engine\Updates\PdoLogicalDumper;
use App\Engine\Updates\TableChecksum;
use App\Engine\Updates\UpdateState;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Foundation\MaintenanceMode;
use Illuminate\Support\Facades\DB;

$root = getenv('KOMA_APP_ROOT') ?: getcwd();
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function fail(string $message): never
{
    fwrite(STDERR, "core-update smoke: {$message}\n");
    exit(1);
}

set_exception_handler(function (Throwable $exception): never {
    fail($exception::class.': '.$exception->getMessage());
});

function tables(): array
{
    $connection = DB::connection();

    if ($connection->getDriverName() === 'sqlite') {
        return TableChecksum::sqlite($connection->getPdo());
    }

    $pdo = $connection->getPdo();
    PdoLogicalDumper::prepareSession($pdo);

    try {
        return PdoLogicalDumper::inSnapshot($pdo, fn () => TableChecksum::mysql($pdo));
    } finally {
        DB::purge();
    }
}

$state = app(UpdateState::class)->read();
$updater = app(CoreUpdater::class);

switch ($argv[1] ?? '') {
    case 'request':
        $eligibility = app(CoreUpdateEligibility::class);
        $eligibility->recordWebFacts();
        $feed = app(CoreUpdateFeed::class)->refresh();

        if ($feed['error'] !== null || $feed['manifest'] === null) {
            fail('Check now did not verify a newer release: '.($feed['error'] ?? 'no newer manifest'));
        }

        $failing = collect($eligibility->evaluate($eligibility->storedWebFacts())['checks'])->where('ok', false)->pluck('message')->all();

        if ($failing !== []) {
            fail('the site is not eligible: '.implode(' ', $failing));
        }

        $requested = $updater->request('the release smoke');
        printf("core-update: requested %s → %s\n", $requested['from'], $requested['to']);
        break;

    case 'fingerprint':
        file_put_contents($argv[2], json_encode(tables()));
        break;

    case 'same-data':
        $before = json_decode((string) file_get_contents($argv[2]), true);
        $after = tables();

        if ($before !== $after) {
            $changed = array_keys(array_filter($after, fn ($sum, $table) => ($before[$table] ?? null) !== $sum, ARRAY_FILTER_USE_BOTH));
            fail('the database differs from before: '.implode(', ', $changed ?: array_keys(array_diff_key($before, $after))));
        }

        printf("core-update: the database is identical to before (%d tables, %s rows)\n", count($after), number_format(array_sum(array_column($after, 'rows'))));
        break;

    case 'done':
        $version = $argv[2];

        if (($state['phase'] ?? null) !== 'done' || app(MaintenanceMode::class)->active()
            || trim((string) file_get_contents($root.'/VERSION')) !== $version
            || ! is_dir($updater->previousTree((string) $state['from']))) {
            fail('the update did not finish: '.json_encode(array_intersect_key($state ?? [], array_flip(['phase', 'error']))));
        }

        printf("core-update: updated %s → %s; journal: %s\n", $state['from'], $state['to'], implode(', ', array_slice(array_column($state['journal'], 'step'), 9)));
        break;

    case 'rolled-back':
        $version = $argv[2];

        $byGuard = in_array('rolled_back_by_guard', array_column($state['journal'] ?? [], 'step'), true);

        if (($state['phase'] ?? null) !== 'rolled_back' || ($state['reported'] ?? false) !== true
            || app(MaintenanceMode::class)->active() || trim((string) file_get_contents($root.'/VERSION')) !== $version
            || ! is_dir((string) ($state['failed'] ?? '')) || $byGuard !== (($argv[3] ?? '') === 'guard')) {
            fail('the update did not roll back: '.json_encode(array_intersect_key($state ?? [], array_flip(['phase', 'error', 'reported']))));
        }

        printf("core-update: the update to %s rolled back to %s: %s\n", $state['to'], $version, $state['error']);
        printf("core-update: journal: %s\n", implode(', ', array_slice(array_column($state['journal'], 'step'), 9)));
        break;

    case 'failed':
        [$version, $text] = [$argv[2], $argv[3]];

        if (($state['phase'] ?? null) !== 'failed' || ! str_contains((string) ($state['error'] ?? ''), $text)
            || app(MaintenanceMode::class)->active() || trim((string) file_get_contents($root.'/VERSION')) !== $version) {
            fail('the update did not stop as expected: '.json_encode(array_intersect_key($state ?? [], array_flip(['phase', 'error']))));
        }

        printf("core-update: the update to %s did not go ahead: %s\n", $state['to'], $state['error']);
        printf("core-update: journal: %s\n", implode(', ', array_column($state['journal'], 'step')));
        break;

    case 'refused':
        [$serial, $text] = [(int) $argv[2], $argv[3]];
        app(CoreUpdateEligibility::class)->recordWebFacts();
        $feed = app(CoreUpdateFeed::class)->refresh();
        $accepted = app(SignedDocument::class)->highestSerial('koma-update-v1');

        if ($feed['error'] === null || ! str_contains($feed['error'], $text) || $accepted !== $serial) {
            fail('Check now did not refuse the manifest: '.json_encode(['error' => $feed['error'], 'serial' => $accepted]));
        }

        printf("core-update: Check now refused the manifest (the highest accepted serial stays %d): %s\n", $accepted, $feed['error']);
        break;

    default:
        fail('usage: request | fingerprint <file> | same-data <file> | done <version> | rolled-back <version> [guard] | failed <version> <text> | refused <version> <text>');
}
