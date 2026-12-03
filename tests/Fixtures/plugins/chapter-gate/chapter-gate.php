<?php

namespace Tests\Fixtures\Plugins;

use App\Engine\Plugins\Contracts\Plugin;
use App\Models\Chapter;
use App\Models\User;
use App\Publishing\ChapterAccessDecision;
use App\Support\Facades\Hook;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Illuminate\Support\HtmlString;
use RuntimeException;

/**
 * Answers `chapter.access` the way the `testing.chapter_gate` config asks
 * and records every call it receives. Its denials carry
 * `testing.chapter_gate_message` when set. `testing.chapter_gate_panel` and
 * `testing.chapter_gate_badge` drive its locked panel and list badges.
 */
class ChapterGatePlugin implements Plugin
{
    /** @var array<int, array{chapter: int, viewer: int|null, context: string}> */
    public static array $calls = [];

    public function register(): void
    {
        Hook::addFilter('chapter.access', function (ChapterAccessDecision $decision, Chapter $chapter, ?User $viewer, string $context): mixed {
            self::$calls[] = ['chapter' => $chapter->id, 'viewer' => $viewer?->id, 'context' => $context];

            $message = config('testing.chapter_gate_message');

            return match (config('testing.chapter_gate')) {
                'guests' => $viewer === null ? $decision->deny('sign_in_required', $message) : $decision,
                'everyone' => $decision->deny('members_only', $message),
                'plugin_error' => $decision->deny('plugin_error', $message),
                'allow' => ChapterAccessDecision::allow(),
                'throw' => throw new RuntimeException('Intentional chapter access failure.'),
                'garbage' => true,
                default => $decision,
            };
        });

        Hook::addFilter('reader.locked_panel', function (Htmlable $content, ChapterAccessDecision $decision): mixed {
            return match (config('testing.chapter_gate_panel')) {
                'html' => new HtmlString('<p class="qa-panel">Members read <strong>free</strong> ('.$decision->reason().').</p>'),
                'text' => '<b>Join</b> today',
                'throw' => throw new RuntimeException('Intentional locked panel failure.'),
                default => $content,
            };
        });

        Hook::addFilter('chapter.badges', function (array $badges, Collection $chapters): mixed {
            $label = config('testing.chapter_gate_badge');

            if (! is_string($label)) {
                return $badges;
            }

            foreach ($chapters as $chapter) {
                $badges[$chapter->id] = [$label, '', 42, $label];
            }

            // Ignored: a chapter outside the list.
            $badges[999999] = ['Ghost'];

            return $badges;
        });
    }

    public function boot(): void
    {
        //
    }
}
