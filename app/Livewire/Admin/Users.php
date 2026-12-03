<?php

namespace App\Livewire\Admin;

use App\Engine\Plugins\PluginCapabilities;
use App\Engine\Plugins\PluginManager;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Livewire\Attributes\Layout;
use Livewire\Component;
use Spatie\Permission\Models\Role;

#[Layout('components.layouts.admin')]
class Users extends Component
{
    public array $roleNames = ['Administrator', 'Editor', 'Uploader', 'Moderator', 'Member'];

    public function updateRole(int $userId, string $role): void
    {
        if (! in_array($role, $this->roleNames, true)) {
            return;
        }

        // Don't let an admin lock themselves out by self-demoting.
        if ($userId === auth()->id() && $role !== 'Administrator') {
            session()->flash('status', 'You cannot change your own administrator role.');

            return;
        }

        User::find($userId)?->syncRoles([$role]);
        session()->flash('status', 'Role updated.');
    }

    public function render()
    {
        return view('livewire.admin.users', [
            'users' => User::with('roles')->orderBy('name')->get(),
            'capabilities' => $this->capabilityMatrix(),
        ]);
    }

    /** Labels for core's capabilities, listed in the role seeder's order. */
    protected const LABELS = [
        'upload_chapters' => 'Upload chapters',
        'edit_series' => 'Edit any series',
        'manage_taxonomy' => 'Manage genres & tags',
        'moderate_comments' => 'Moderate comments',
        'view_analytics' => 'View analytics',
        'manage_users' => 'Manage users',
        'configure_monetization' => 'Configure monetization',
        'manage_settings' => 'Manage settings',
        'manage_themes' => 'Manage themes',
        'manage_plugins' => 'Manage plugins',
        'comment' => 'Comment & follow',
    ];

    /**
     * Every core capability, then each enabled plugin's, with the roles that
     * hold it now.
     *
     * @return list<array{label: string, source: string|null, roles: array<string, bool>}>
     */
    protected function capabilityMatrix(): array
    {
        $roles = Role::with('permissions')->get()->keyBy('name');
        $plugins = app(PluginManager::class)->discover();
        $rows = [];

        $capabilities = collect(array_keys(RolePermissionSeeder::MATRIX))
            ->map(fn (string $name) => ['name' => $name, 'label' => self::LABELS[$name] ?? $name, 'source' => null])
            ->concat(collect(app(PluginCapabilities::class)->all())->map(fn (array $declared) => [
                'name' => $declared['capability'],
                'label' => $declared['label'],
                'source' => $plugins[$declared['slug']]['name'] ?? $declared['slug'],
            ]));

        foreach ($capabilities as $capability) {
            $rows[] = [
                'label' => $capability['label'],
                'source' => $capability['source'],
                'roles' => collect($this->roleNames)
                    ->mapWithKeys(fn (string $role) => [$role => (bool) $roles[$role]?->permissions->contains('name', $capability['name'])])
                    ->all(),
            ];
        }

        return $rows;
    }
}
