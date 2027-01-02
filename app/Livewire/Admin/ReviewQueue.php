<?php

namespace App\Livewire\Admin;

use App\Models\Chapter;
use App\Models\ChapterHistoryEntry;
use App\Publishing\ChapterReview;
use App\Support\Koma;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;
use Throwable;

/** Where an editor sees the chapters that wait, and approves or returns them. */
#[Layout('components.layouts.admin')]
class ReviewQueue extends Component
{
    use WithPagination;

    protected const PER_PAGE = 25;

    #[Url]
    public string $tab = 'waiting';

    /** The chapter whose Approve or Return form is open, and which of the two. */
    #[Locked]
    public ?int $deciding = null;

    #[Locked]
    public string $decision = '';

    /** When to publish it: `now`, `requested`, or `other` with $publishAt. */
    public string $when = 'now';

    public string $publishAt = '';

    public string $note = '';

    /** @var array<int, int|string> */
    public array $selected = [];

    /** For the selected chapters: `requested` or `now`. */
    public string $selectedWhen = 'requested';

    /**
     * When each chapter was submitted, as of when it was first listed here. Its
     * uploader can withdraw it, change its pages, and submit it again while this
     * screen is open, and an editor must not approve pages they have not seen.
     * So an entry changes only once the editor was told, or opens a new page.
     *
     * @var array<int, int>
     */
    #[Locked]
    public array $listed = [];

    public string $notice = '';

    /** @var list<string> */
    public array $problems = [];

    /** On every request, since route middleware only guards the first one. */
    public function boot(): void
    {
        Gate::authorize('edit_series');
    }

    public function mount(): void
    {
        $this->knownTab();
    }

    public function updatedTab(): void
    {
        $this->knownTab();
        $this->resetPage();
        $this->reset('selected', 'notice', 'problems', 'listed');
        $this->cancel();
    }

    public function updatedPaginators(): void
    {
        $this->reset('selected', 'notice', 'problems', 'listed');
        $this->cancel();
    }

    /** Open the form for one chapter, or close it when it is open already. */
    public function decide(int $chapterId, string $decision): void
    {
        abort_unless(in_array($decision, ['approve', 'return'], true), 422);
        $close = $this->deciding === $chapterId && $this->decision === $decision;
        $this->cancel();
        $this->reset('notice', 'problems');

        if ($close || ! $chapter = $this->listedChapter($chapterId)) {
            return;
        }

        $this->deciding = $chapterId;
        $this->decision = $decision;
        $this->when = $chapter->review_publish_at?->isFuture() ? 'requested' : 'now';
    }

    public function cancel(): void
    {
        $this->reset('deciding', 'decision', 'when', 'publishAt', 'note');
        $this->resetValidation();
    }

    public function approve(ChapterReview $review): void
    {
        $this->validate([
            'when' => ['required', Rule::in(['now', 'requested', 'other'])],
            'publishAt' => ['exclude_unless:when,other', 'required', 'date_format:Y-m-d\TH:i', 'after:now'],
        ], [
            'publishAt.required' => 'Choose when to publish it.',
            'publishAt.after' => 'Choose a time that has not passed.',
        ]);

        if (! $chapter = $this->listedChapter($this->deciding)) {
            return;
        }

        $asked = $this->when === 'requested' ? $chapter->review_publish_at : null;
        $publishAt = $this->when === 'other'
            ? CarbonImmutable::createFromFormat('Y-m-d\TH:i', $this->publishAt, config('app.timezone'))
            : $asked;

        try {
            $chapter = $review->approve($chapter, Auth::user(), $publishAt);
        } catch (ValidationException $e) {
            $this->finish('', [$this->problem($chapter, $e)]);

            return;
        }

        $this->finish($chapter->fullName().' '.$this->outcome($chapter, $asked));
    }

    public function returnToUploader(ChapterReview $review): void
    {
        $this->note = trim($this->note);
        $this->validate(
            ['note' => ['required', 'string', 'max:'.ChapterReview::MAX_NOTE]],
            [
                'note.required' => 'Say what needs fixing, so its uploader knows what to do.',
                'note.max' => 'Keep the note under '.ChapterReview::MAX_NOTE.' characters.',
            ],
        );

        if (! $chapter = $this->listedChapter($this->deciding)) {
            return;
        }

        try {
            $review->returnWithNote($chapter, Auth::user(), $this->note);
        } catch (ValidationException $e) {
            $this->finish('', [$this->problem($chapter, $e)]);

            return;
        }

        $this->finish($chapter->fullName().' was returned with your note.');
    }

    /** Approve every selected chapter that can be, and name the ones that cannot. */
    public function approveSelected(ChapterReview $review): void
    {
        $this->cancel();
        $this->reset('notice', 'problems');
        $this->validate([
            'selected' => ['required', 'array', 'max:'.self::PER_PAGE],
            'selected.*' => ['integer', 'distinct'],
            'selectedWhen' => ['required', Rule::in(['requested', 'now'])],
        ], ['selected.required' => 'Select at least one chapter.']);

        $approved = 0;
        $scheduled = 0;
        $problems = [];
        $ids = array_map(intval(...), $this->selected);
        $chapters = Chapter::query()->with('series')->findMany($ids)
            ->sortBy([['review_submitted_at', 'asc'], ['id', 'asc']]);

        if ($gone = count($ids) - $chapters->count()) {
            $problems[] = $gone === 1 ? 'One chapter no longer exists.' : "{$gone} chapters no longer exist.";
        }

        foreach ($chapters as $chapter) {
            try {
                $this->requireAsListed($chapter);
                $chapter = $review->approve(
                    $chapter,
                    Auth::user(),
                    $this->selectedWhen === 'requested' ? $chapter->review_publish_at : null,
                );
                $approved++;
                $scheduled += $chapter->isScheduled() ? 1 : 0;
            } catch (ValidationException $e) {
                $problems[] = $this->problem($chapter, $e);
            } catch (Throwable $e) {
                report($e);
                $problems[] = $chapter->fullName().': Something went wrong. The application log has the details.';
            }
        }

        $count = fn (int $chapters): string => $chapters === 1 ? '1 chapter' : "{$chapters} chapters";
        $published = $approved - $scheduled;
        $this->selected = [];
        $this->finish(match (true) {
            $approved === 0 => '',
            $scheduled === 0 => "{$count($approved)} approved and published.",
            $published === 0 => "{$count($approved)} approved and scheduled.",
            default => "{$count($approved)} approved: {$published} published now, {$scheduled} scheduled.",
        }, $problems);
    }

    public function render(ChapterReview $review)
    {
        $chapters = $this->chapters();

        // The last chapter on the last page was just decided. setPage() would
        // count as the editor turning the page, and clear the message.
        if ($chapters->isEmpty() && $chapters->currentPage() > 1) {
            $this->paginators['page'] = $chapters->lastPage();
            $chapters = $this->chapters();
        }

        if ($this->tab === 'waiting') {
            $this->listed += $chapters->getCollection()
                ->mapWithKeys(fn (Chapter $chapter) => [$chapter->id => $chapter->review_submitted_at->getTimestamp()])->all();
        }

        // Ticks stay while one chapter is decided, but not for rows that are gone.
        $onPage = $chapters->getCollection()->modelKeys();
        $this->selected = array_values(array_filter($this->selected, fn (mixed $id): bool => in_array((int) $id, $onPage, true)));

        return view('livewire.admin.review-queue', [
            'chapters' => $chapters,
            'counts' => [
                'waiting' => $review->waitingCount(),
                'returned' => Chapter::query()->where('review_state', Chapter::REVIEW_RETURNED)->count(),
            ],
            'reviewIsOn' => $review->enabled(),
        ]);
    }

    protected function knownTab(): void
    {
        if (! in_array($this->tab, ['waiting', 'returned'], true)) {
            $this->tab = 'waiting';
        }
    }

    /** Oldest first: whoever has waited longest is on top. */
    protected function chapters(): LengthAwarePaginator
    {
        $chapters = Chapter::query()->with('series', 'uploader')->withCount('pages');

        if ($this->tab === 'returned') {
            $chapters->where('review_state', Chapter::REVIEW_RETURNED)
                ->with('lastReturn')
                ->orderBy(ChapterHistoryEntry::query()->selectRaw('max(id)')
                    ->whereColumn('chapter_id', 'chapters.id')
                    ->where('action', ChapterHistoryEntry::RETURNED));
        } else {
            $chapters->where('review_state', Chapter::REVIEW_SUBMITTED)->orderBy('review_submitted_at');
        }

        return $chapters->orderBy('id')->paginate(self::PER_PAGE);
    }

    /** The chapter if it still is what this screen shows; else says why not. */
    protected function listedChapter(?int $chapterId): ?Chapter
    {
        $chapter = Chapter::query()->with('series')->find($chapterId);

        if (! $chapter) {
            $this->finish('', ['That chapter no longer exists.']);

            return null;
        }

        try {
            $this->requireAsListed($chapter);
        } catch (ValidationException $e) {
            $this->finish('', [$this->problem($chapter, $e)]);

            return null;
        }

        return $chapter;
    }

    /** @throws ValidationException */
    protected function requireAsListed(Chapter $chapter): void
    {
        if ($chapter->review_state !== Chapter::REVIEW_SUBMITTED) {
            throw ValidationException::withMessages(['review' => 'It is no longer waiting for review. Someone may have just handled it.']);
        }

        $submitted = $chapter->review_submitted_at->getTimestamp();

        if ($submitted !== ($this->listed[$chapter->id] ?? null)) {
            $this->listed[$chapter->id] = $submitted;

            throw ValidationException::withMessages(['review' => 'It was sent again after you opened this page, so its pages may have changed. Look at it before you decide.']);
        }
    }

    protected function problem(Chapter $chapter, ValidationException $e): string
    {
        return $chapter->fullName().': '.$e->validator->errors()->first();
    }

    protected function outcome(Chapter $chapter, ?CarbonInterface $asked): string
    {
        return match (true) {
            $chapter->isScheduled() => 'was approved. It will be published on '.Koma::formatDateTime($chapter->published_at).'.',
            $asked !== null => 'was approved and published now, because the time its uploader asked for has passed.',
            default => 'was approved and published.',
        };
    }

    /** @param  list<string>  $problems */
    protected function finish(string $notice, array $problems = []): void
    {
        $this->cancel();
        $this->notice = $notice;
        $this->problems = $problems;
        // The toolbar is outside this component, so it is told the new count.
        $this->dispatch('review-waiting', count: app(ChapterReview::class)->waitingCount());
    }
}
