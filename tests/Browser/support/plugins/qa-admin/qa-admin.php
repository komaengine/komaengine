<?php

namespace KomaQa\AdminPage;

use App\Engine\Plugins\Contracts\Plugin;
use App\Support\Facades\Hook;
use App\Support\Koma;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Browser QA fixture, layered onto a throwaway image only: one admin page,
 * linked as a top-level System item and as a child of Series & Chapters.
 */
class QaAdminPlugin implements Plugin
{
    public function register(): void
    {
        Koma::plugins()->context('qa-admin')
            ->adminPage('overview', 'overview', QaAdminPage::class, 'edit_series', 'QA Plugin Page');

        Hook::addFilter('admin.menu', function (array $menu): array {
            $menu['system'][] = ['route' => 'admin.plugin.qa-admin.overview', 'label' => 'QA Plugin', 'can' => 'edit_series'];

            foreach ($menu['primary'] as &$item) {
                if ($item['route'] === 'admin.series.index') {
                    $item['children'][] = ['route' => 'admin.plugin.qa-admin.overview', 'label' => 'QA Plugin Page', 'can' => 'edit_series'];
                }
            }

            return $menu;
        });
    }

    public function boot(): void
    {
        //
    }
}

#[Layout('components.layouts.admin')]
class QaAdminPage extends Component
{
    public int $count = 0;

    public function bump(): void
    {
        $this->count++;
    }

    public function render()
    {
        return <<<'BLADE'
            <section class="rounded-2xl border border-line bg-white p-5">
                <p class="text-[14px]">QA plugin page counter: <span data-testid="qa-admin-count">{{ $count }}</span></p>
                <button type="button" wire:click="bump" class="mt-3 rounded-lg bg-koma px-3 py-2 text-[13px] font-bold text-white">Count once</button>
            </section>
            BLADE;
    }
}
