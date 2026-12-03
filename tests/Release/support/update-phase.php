<?php

/*
 * Prints the one-click update's phase from its state file for
 * tests/Release/self-update-smoke.sh, without the framework, which a new
 * version that cannot start cannot boot. Usage: update-phase.php <app root>
 */

$updates = rtrim($argv[1] ?? getcwd(), '/').'/storage/app/updates';

foreach (['state.json', 'last.json'] as $file) {
    if (is_file("{$updates}/{$file}")) {
        $state = json_decode((string) file_get_contents("{$updates}/{$file}"), true);
        $phase = is_array($state) ? (string) ($state['phase'] ?? 'unknown') : 'unreadable';

        if ($phase === 'rolled_back') {
            $phase .= ($state['reported'] ?? true) === false ? ' (not reported yet)' : ' (reported)';
        }

        echo $phase;

        exit(0);
    }
}

echo 'none';
