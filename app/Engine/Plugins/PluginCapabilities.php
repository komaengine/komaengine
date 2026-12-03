<?php

namespace App\Engine\Plugins;

use App\Engine\Settings\Settings;
use Illuminate\Database\QueryException;
use InvalidArgumentException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Capabilities that enabled plugins declare, named `<slug>.<name>`.
 *
 * Core's role seeder runs only at install, so a plugin's capability is
 * created when the plugin first boots with it declared: after it is enabled,
 * after an upgrade that adds one, or after a restore that lacks it. The
 * declared default roles are granted once, and the setting
 * `plugin_capability_grants` records that they were. After that core never
 * grants or revokes again, so a grant an operator removes stays removed.
 * Administrators pass every check regardless.
 */
final class PluginCapabilities
{
    public const GRANTS_SETTING = 'plugin_capability_grants';

    /** @var array<string, array{capability: string, slug: string, name: string, label: string, roles: list<string>}> */
    private array $declared = [];

    public function __construct(
        private readonly Settings $settings,
        private readonly PermissionRegistrar $registrar,
    ) {}

    /** @param  list<string>  $roles */
    public function declare(string $slug, string $name, string $label, array $roles): string
    {
        if (preg_match('/^[a-z][a-z0-9_]*$/', $name) !== 1) {
            throw new InvalidArgumentException("Capability names must be lowercase letters, digits, and underscores: [{$name}].");
        }

        if (trim($label) === '') {
            throw new InvalidArgumentException("Capability [{$slug}.{$name}] needs a label.");
        }

        $capability = $slug.'.'.$name;
        if (isset($this->declared[$capability])) {
            throw new InvalidArgumentException("Capability [{$capability}] is already declared.");
        }

        $roles = array_values(array_filter($roles, fn (mixed $role): bool => is_string($role) && $role !== ''));
        $this->declared[$capability] = [
            'capability' => $capability,
            'slug' => $slug,
            'name' => $name,
            'label' => trim($label),
            'roles' => $roles,
        ];

        $this->ensure($capability, $roles);

        return $capability;
    }

    /** @return list<array{capability: string, slug: string, name: string, label: string, roles: list<string>}> */
    public function all(): array
    {
        return array_values($this->declared);
    }

    /**
     * Create the permission if it is missing, and grant the default roles if
     * they never were. Usually a cache read and nothing else.
     *
     * @param  list<string>  $roles
     */
    private function ensure(string $capability, array $roles): void
    {
        try {
            $granted = (array) $this->settings->get(self::GRANTS_SETTING, []);
            $exists = $this->registrar
                ->getPermissions(['name' => $capability, 'guard_name' => 'web'], true)
                ->isNotEmpty();

            if ($exists && isset($granted[$capability])) {
                return;
            }

            Permission::findOrCreate($capability, 'web');

            if (! isset($granted[$capability])) {
                foreach (Role::query()->where('guard_name', 'web')->whereIn('name', $roles)->get() as $role) {
                    $role->givePermissionTo($capability);
                }

                $granted[$capability] = now()->toIso8601String();
                $this->settings->set(self::GRANTS_SETTING, $granted);
            }

            $this->registrar->forgetCachedPermissions();
        } catch (QueryException) {
            // Before the database is migrated (a fresh install, the Docker
            // migrate step) there is nothing to grant yet; the next boot will.
        }
    }
}
