<?php

namespace Koma\Plugins\MembersOnly;

use App\Engine\Plugins\Contracts\Plugin;
use App\Models\Chapter;
use App\Models\User;
use App\Publishing\ChapterAccessDecision;
use App\Support\Facades\Hook;
use App\Support\Koma;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;

// Koma loads only this file, so it loads the plugin's other classes.
require_once __DIR__.'/src/MembersOnlyChapters.php';
require_once __DIR__.'/src/ChaptersPage.php';

/**
 * Members-only chapters: staff mark chapters on an admin page, and only
 * signed-in readers can open them. Built only on Koma's public plugin seams,
 * as the walkthrough in docs/plugin-development.md explains.
 */
class MembersOnlyPlugin implements Plugin
{
    public const SLUG = 'members-only';

    public const DEFAULT_MESSAGE = 'This chapter is for members. Sign in to read it.';

    public function register(): void
    {
        $context = Koma::plugins()->context(self::SLUG);

        // One lookup per request, shared by every hook below.
        app()->scoped(MembersOnlyChapters::class);

        $manage = $context->capability('manage', 'Manage members-only chapters', ['Administrator', 'Editor']);
        $page = $context->adminPage('chapters', 'chapters', ChaptersPage::class, $manage, 'Members-only chapters');

        Hook::addFilter('admin.menu', function (array $menu) use ($page, $manage): array {
            foreach ($menu['primary'] as &$item) {
                if ($item['route'] === 'admin.series.index') {
                    $item['children'][] = ['route' => $page, 'label' => 'Members-only', 'can' => $manage];
                }
            }
            unset($item);

            return $menu;
        });

        $settings = $context->settings();

        // Signed-out readers cannot open a members-only chapter, load its
        // pages, or reach its comments. Everyone signed in can. The locked
        // page shows the staff's message.
        Hook::addFilter('chapter.access', function (
            ChapterAccessDecision $decision,
            Chapter $chapter,
            ?User $viewer,
            string $context,
        ) use ($settings): ChapterAccessDecision {
            if ($viewer === null && app(MembersOnlyChapters::class)->isMembersOnly($chapter)) {
                return $decision->deny(
                    ChapterAccessDecision::SIGN_IN_REQUIRED,
                    (string) $settings->get('message', self::DEFAULT_MESSAGE),
                );
            }

            return $decision;
        });

        // Readers without an account are offered one, while the site lets
        // readers register.
        Hook::addFilter('reader.locked_panel', function (Htmlable $content, ChapterAccessDecision $decision): Htmlable {
            if ($decision->deniedBy() !== self::SLUG || ! Koma::setting('allow_registration', true)) {
                return $content;
            }

            return new HtmlString(view('members-only::locked-panel', ['registerUrl' => route('register')])->render());
        });

        Hook::addFilter('chapter.badges', function (array $badges, Collection $chapters): array {
            foreach (app(MembersOnlyChapters::class)->membersOnlyIds($chapters) as $id) {
                $badges[$id][] = 'Members';
            }

            return $badges;
        });
    }

    public function boot(): void
    {
        //
    }
}
