<?php

namespace Tests\Fixtures\Plugins\AdminPanel;

use App\Engine\Plugins\Contracts\Plugin;
use App\Support\Facades\Hook;
use App\Support\Koma;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Registers two admin pages and menu items through the plugin context, and
 * tries to remove, reorder, and rewrite core navigation, which core ignores.
 */
class AdminPanelPlugin implements Plugin
{
    public function register(): void
    {
        $context = Koma::plugins()->context('admin-panel');
        $context->adminPage('overview', 'overview', OverviewPage::class, 'edit_series', 'Fixture Overview');
        $context->adminPage('settings', 'settings', SettingsPage::class, 'edit_series', 'Fixture Settings');
        $context->adminPage('report', 'reports/{period}', ReportPage::class, 'edit_series', 'Fixture Report');
        $context->adminPage('shelf', 'shelf', SettingsPage::class, 'edit_series', 'Fixture Shelf');
        $context->adminPage('rows', 'shelf/rows', SettingsPage::class, 'manage_settings', 'Fixture Rows');
        $context->adminPage('row', 'shelf/rows/edit', SettingsPage::class, 'manage_settings', 'Fixture Row');

        Hook::addFilter('admin.menu', function (array $menu): array {
            $menu['system'][] = [
                'route' => 'admin.plugin.admin-panel.overview',
                'label' => 'Fixture Panel',
                'can' => 'edit_series',
                'icon' => '<circle cx="12" cy="12" r="9"/>',
                'children' => [
                    ['route' => 'admin.plugin.admin-panel.overview', 'label' => 'Fixture Home', 'can' => 'edit_series'],
                    ['route' => 'admin.dashboard', 'label' => 'Not A Plugin Page', 'can' => 'edit_series'],
                ],
            ];

            foreach ($menu['primary'] as &$item) {
                if ($item['route'] === 'admin.series.index') {
                    $item['children'][] = ['route' => 'admin.plugin.admin-panel.settings', 'label' => 'Fixture Settings', 'can' => 'edit_series'];
                    $item['children'][] = [
                        'route' => 'admin.plugin.admin-panel.shelf', 'label' => 'Fixture Shelf', 'can' => 'edit_series',
                        'children' => [
                            ['route' => 'admin.plugin.admin-panel.shelf', 'label' => 'Fixture Top Row', 'can' => 'edit_series'],
                            // The editor of a row is not in the menu, and belongs to this item.
                            ['route' => 'admin.plugin.admin-panel.rows', 'label' => 'Fixture Rows', 'can' => 'manage_settings', 'match' => ['admin.plugin.admin-panel.row', 'admin.dashboard'],
                                'children' => [['route' => 'admin.plugin.admin-panel.overview', 'label' => 'Too Deep', 'can' => 'edit_series']]],
                            ['route' => 'admin.dashboard', 'label' => 'Not A Shelf Page', 'can' => 'edit_series'],
                        ],
                    ];
                    $item['label'] = 'Renamed Series';
                }
            }
            unset($item);

            // Tampering core ignores: removing, reordering, unlinked items.
            $menu['system'] = array_values(array_filter($menu['system'], fn (array $item) => $item['route'] !== 'admin.health'));
            $menu['primary'] = array_reverse($menu['primary']);
            $menu['manage'][] = ['route' => 'admin.plugin.admin-panel.overview', 'label' => 'No Capability'];
            $menu['manage'][] = ['route' => 'admin.dashboard', 'label' => 'Sneaky Link', 'can' => 'edit_series'];

            return $menu;
        });
    }

    public function boot(): void
    {
        //
    }
}

#[Layout('components.layouts.admin')]
class OverviewPage extends Component
{
    public int $count = 0;

    public function bump(): void
    {
        $this->count++;
    }

    public function render()
    {
        return view('admin-panel::overview');
    }
}

#[Layout('components.layouts.admin')]
class SettingsPage extends Component
{
    public function render()
    {
        return <<<'BLADE'
            <div><p>Fixture settings page.</p></div>
            BLADE;
    }
}

#[Layout('components.layouts.admin')]
class ReportPage extends Component
{
    public string $period = '';

    public function mount(string $period): void
    {
        $this->period = $period;
    }

    public function render()
    {
        return <<<'BLADE'
            <div><p>Fixture report: {{ $period }}</p></div>
            BLADE;
    }
}
