<?php

// The keepsake fixture plugin in a disposable recovery source and target:
// enable it, give it rows, report what a restore must bring back, and (on
// MariaDB) add and remove a table the backup preflight must refuse.

use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$root = getenv('KOMA_APP_ROOT') ?: dirname(__DIR__, 3);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$action = $argv[1] ?? '';
$plugins = app(PluginManager::class);

switch ($action) {
    case 'enable':
        // As the Plugins screen does: runs the plugin's migration first.
        if (! $plugins->enable('keepsake') || ! Schema::hasTable('plugin_keepsake_notes')) {
            throw new RuntimeException('The keepsake plugin could not be enabled: '.json_encode($plugins->failures()));
        }
        break;

    case 'mark-enabled':
        // As a hand-edited list or a copied-in plugin would: nothing runs yet.
        app(Settings::class)->set('enabled_plugins', array_values(array_unique([...$plugins->enabledSlugs(), 'keepsake'])));
        if (Schema::hasTable('plugin_keepsake_notes')) {
            throw new RuntimeException('The keepsake table exists before its migration ran.');
        }
        break;

    case 'seed':
        foreach (['first keepsake', 'second keepsake', 'third keepsake'] as $body) {
            DB::table('plugin_keepsake_notes')->insert(['body' => $body, 'created_at' => now(), 'updated_at' => now()]);
        }
        $plugins->context('keepsake')->settings()->set('colour', 'teal');
        break;

    case 'legacy-table':
        DB::statement('create table plugin_keepsake_legacy (id int primary key) engine=MyISAM');
        break;

    case 'drop-legacy-table':
        Schema::drop('plugin_keepsake_legacy');
        break;

    case 'verify':
        $rows = DB::table('plugin_keepsake_notes')->orderBy('id')->get(['id', 'body'])
            ->map(fn (object $row) => ['id' => (int) $row->id, 'body' => $row->body])
            ->all();
        $checks = [
            'plugin enabled' => $plugins->isEnabled('keepsake'),
            'no plugin failure' => ! isset($plugins->failures()['keepsake']),
            'no pending plugin migration' => $plugins->pendingMigrations('keepsake') === [],
            'three rows' => count($rows) === 3,
        ];
        $missing = array_keys(array_filter($checks, static fn (bool $passed): bool => ! $passed));
        if ($missing !== []) {
            throw new RuntimeException('The keepsake plugin state is incomplete: '.implode(', ', $missing).'.');
        }

        echo json_encode([
            'enabled' => true,
            'migrations' => DB::table('migrations')->where('migration', 'like', '%_plugin_keepsake_%')->pluck('migration')->all(),
            'rows' => $rows,
            'setting' => app(Settings::class)->get('plugin.keepsake.colour'),
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES).PHP_EOL;
        break;

    default:
        throw new InvalidArgumentException('Usage: plugin-recovery-fixture.php enable|mark-enabled|seed|legacy-table|drop-legacy-table|verify');
}
