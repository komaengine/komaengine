<?php

/*
 * Checks `koma:update:status --json` from a fresh flat-file install after one
 * schedule:run: the package is official and unchanged, cron and the
 * scheduler have reported, and no import is waiting. Prints the checklist.
 * The website has not reported in this smoke, so its checks are not asserted.
 */

$path = $argv[1] ?? '';
$status = json_decode((string) @file_get_contents($path), true);

if (! is_array($status) || ! is_array($status['checks'] ?? null)) {
    fwrite(STDERR, "koma:update:status did not print a checklist.\n");
    exit(1);
}

$checks = [];

foreach ($status['checks'] as $check) {
    $checks[$check['key']] = $check;
    printf("update-status %-15s %-4s %s\n", $check['key'], $check['ok'] ? 'ok' : 'fail', $check['message']);
}

$failed = [];

foreach (['self_update', 'runtime', 'official', 'cron', 'scheduler', 'same_filesystem', 'package_files', 'database', 'imports'] as $key) {
    if (($checks[$key]['ok'] ?? false) !== true) {
        $failed[] = $key;
    }
}

if (($status['cli']['package_files']['checked'] ?? 0) < 1000) {
    $failed[] = 'package_files.checked';
}

if (($checks['same_user']['message'] ?? '') !== 'Not known yet: the website has not reported.') {
    $failed[] = 'same_user (expected to wait for the website)';
}

if ($failed !== []) {
    fwrite(STDERR, 'Update status checks failed: '.implode(', ', $failed)."\n");
    exit(1);
}

printf("update-status: mode %s; %d package files unchanged.\n", $status['mode'], $status['cli']['package_files']['checked']);
