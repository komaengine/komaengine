<?php

/*
 * Plugin steps for tests/Release/extension-directory-smoke.sh that have no
 * command (enabling is an administrator's click):
 *
 *   enable <slug>   Enable the plugin, as Plugins → Enable does.
 *   booted <slug>   This process booted the enabled plugin: its class is
 *                   loaded. Run it in the worker's container to show the
 *                   worker boots it.
 */

use App\Engine\Plugins\PluginManager;
use Illuminate\Contracts\Console\Kernel;

$root = getenv('KOMA_APP_ROOT') ?: getcwd();
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

function fail(string $message): never
{
    fwrite(STDERR, "extension-directory smoke: {$message}\n");
    exit(1);
}

set_exception_handler(fn (Throwable $exception) => fail($exception::class.': '.$exception->getMessage()));

$plugins = app(PluginManager::class);
$slug = (string) ($argv[2] ?? '');
$manifest = $plugins->discover()[$slug] ?? null;

if ($manifest === null) {
    fail("no plugin {$slug} is found.");
}

switch ($argv[1] ?? '') {
    case 'enable':
        $plugins->enable($slug) || fail("{$slug} could not be enabled.");
        printf("extension-directory: enabled %s %s\n", $slug, $manifest['version']);
        break;

    case 'booted':
        if (! $plugins->isEnabled($slug) || ! class_exists((string) $manifest['class'], false)) {
            fail("{$slug} is not booted here.");
        }

        printf("extension-directory: %s %s is enabled and booted (%s is loaded)\n", $slug, $manifest['version'], $manifest['class']);
        break;

    default:
        fail('usage: enable <slug> | booted <slug>');
}
