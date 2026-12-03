<?php

/*
 * Drives the core updater's staging phase in a flat-file install for
 * tests/Release/core-update-stage-smoke.sh.
 *
 *   request         Records this process's PHP as the website's facts (the
 *                   smoke has no web server process to report them), clicks
 *                   Check now, prints the checklist, and requests the update.
 *   check-staged    The update is staged: the sibling tree verifies against
 *                   its KOMA-FILES.sha256 and is the successor, and the
 *                   carry-over plan names the files the smoke added.
 *   check-cancelled The update is cancelled and nothing it staged is left.
 */

use App\Engine\Updates\CoreUpdateEligibility;
use App\Engine\Updates\CoreUpdateFeed;
use App\Engine\Updates\CoreUpdater;
use App\Engine\Updates\UpdateState;
use Illuminate\Contracts\Console\Kernel;

$root = getenv('KOMA_APP_ROOT') ?: getcwd();
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function fail(string $message): never
{
    fwrite(STDERR, "core-update-stage smoke: {$message}\n");
    exit(1);
}

set_exception_handler(function (Throwable $exception): never {
    fail($exception::class.': '.$exception->getMessage());
});

$state = app(UpdateState::class);
$updater = app(CoreUpdater::class);

switch ($argv[1] ?? '') {
    case 'request':
        $eligibility = app(CoreUpdateEligibility::class);
        $eligibility->recordWebFacts();
        $feed = app(CoreUpdateFeed::class)->refresh();

        if ($feed['error'] !== null || $feed['manifest'] === null) {
            fail('Check now did not verify a newer release: '.($feed['error'] ?? 'no newer manifest'));
        }

        $evaluation = $eligibility->evaluate($eligibility->storedWebFacts());

        foreach ($evaluation['checks'] as $check) {
            printf("core-update-stage: check %-15s %-4s %s\n", $check['key'], $check['ok'] ? 'ok' : 'fail', $check['message']);
        }

        $requested = $updater->request('the release smoke');
        printf("core-update-stage: requested %s → %s as %s\n", $requested['from'], $requested['to'], $requested['id']);
        break;

    case 'check-staged':
        $current = $state->read();

        if (($current['phase'] ?? null) !== 'staged') {
            fail('the update is '.($current['phase'] ?? 'missing').($current['error'] ? ": {$current['error']}" : '').'.');
        }

        $next = $updater->nextTree($current['to']);

        if (($current['next'] ?? null) !== $next || ! is_dir($next)) {
            fail("the staged tree {$next} is missing.");
        }

        $files = CoreUpdater::verifyTree($next, $current['to']);
        $planned = array_column($current['plan']['files'], 'path');

        foreach (['.env', '.user.ini', 'public/robots.txt', 'plugins/smoke-extra/notes.txt'] as $expected) {
            if (! in_array($expected, $planned, true)) {
                fail("the carry-over plan does not list {$expected}: ".implode(', ', $planned));
            }
        }

        if (($current['plan']['sqlite'] ?? null) !== 'database/database.sqlite') {
            fail('the plan does not move the in-tree SQLite database database/database.sqlite.');
        }

        foreach ($planned as $path) {
            if (preg_match('#\A(storage|vendor|node_modules)/|\Abootstrap/cache/[^/]+\.php\z|\Apublic/storage\z|\AKOMA-FILES\.sha256\z#', $path) === 1) {
                fail("the carry-over plan lists {$path}, which it must not.");
            }
        }

        printf("core-update-stage: staged %s in %s; %s files verify against its KOMA-FILES.sha256; journal: %s\n",
            $current['to'], $next, number_format($files), implode(', ', array_column($current['journal'], 'step')));
        printf("core-update-stage: carry-over plan: %s; in-tree SQLite moved: %s\n",
            implode(', ', $planned), $current['plan']['sqlite'] ?? 'none');
        break;

    case 'check-cancelled':
        $current = $state->read();
        $next = $updater->nextTree((string) ($current['to'] ?? ''));

        if (($current['phase'] ?? null) !== 'cancelled' || file_exists($next)
            || file_exists($state->directory($current['id']).'/'.CoreUpdater::PACKAGE_FILE)) {
            fail('cancel left the update '.($current['phase'] ?? 'missing').' or its files in place.');
        }

        printf("core-update-stage: cancelled; %s and the download are gone.\n", $next);
        break;

    default:
        fail('usage: request | check-staged | check-cancelled');
}
