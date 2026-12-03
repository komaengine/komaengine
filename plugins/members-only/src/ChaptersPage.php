<?php

namespace Koma\Plugins\MembersOnly;

use App\Engine\Plugins\PluginSettings;
use App\Models\Chapter;
use App\Models\Series;
use App\Support\Koma;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Series & Chapters → Members-only: mark each chapter of a series as open
 * to everyone or to signed-in members only, and edit the locked page's
 * message. The route already requires the capability; each action checks
 * it again.
 */
#[Layout('components.layouts.admin')]
class ChaptersPage extends Component
{
    public const CAPABILITY = 'members-only.manage';

    #[Url(as: 'series')]
    public ?int $seriesId = null;

    public string $message = '';

    public function mount(): void
    {
        $this->seriesId ??= Series::query()->orderBy('title')->value('id');
        $this->message = (string) $this->settings()->get('message', MembersOnlyPlugin::DEFAULT_MESSAGE);
    }

    public function toggle(int $chapterId, MembersOnlyChapters $chapters): void
    {
        Gate::authorize(self::CAPABILITY);

        $chapter = Chapter::query()->where('series_id', $this->seriesId)->findOrFail($chapterId);
        $membersOnly = ! $chapters->isMembersOnly($chapter);
        $chapters->set($chapter, $membersOnly);

        session()->flash('status', 'Chapter '.$chapter->displayNumber().($membersOnly ? ' is now members-only.' : ' is open to everyone again.'));
    }

    public function saveMessage(): void
    {
        Gate::authorize(self::CAPABILITY);

        $this->validate(['message' => ['required', 'string', 'max:300']]);
        $this->settings()->set('message', trim($this->message));

        session()->flash('status', 'Locked page message saved.');
    }

    public function render(MembersOnlyChapters $chapters): View
    {
        $list = $this->seriesId === null
            ? collect()
            : Chapter::query()->where('series_id', $this->seriesId)->orderBy('number')->get();

        return view('members-only::chapters-page', [
            'series' => Series::query()->orderBy('title')->get(['id', 'title']),
            'chapters' => $list,
            'membersOnly' => $chapters->membersOnlyIds($list),
            'count' => $chapters->count(),
        ]);
    }

    private function settings(): PluginSettings
    {
        return Koma::plugins()->context(MembersOnlyPlugin::SLUG)->settings();
    }
}
