<?php

namespace App\Livewire\Admin\Series;

use App\Archives\KomaArchiveV2;
use App\Engine\Settings\Settings;
use App\Media\ImageProcessingException;
use App\Media\ImageProcessor;
use App\Media\Migration\MediaWritesFrozen;
use App\Media\PreparedCover;
use App\Media\SeriesCoverService;
use App\Models\Chapter;
use App\Models\Genre;
use App\Models\Series as SeriesModel;
use App\Models\Tag;
use App\Publishing\ChapterBulkPublishing;
use App\Publishing\ChapterDeletionService;
use App\Publishing\ChapterReview;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Livewire\WithFileUploads;
use Throwable;

#[Layout('components.layouts.admin')]
class Edit extends Component
{
    use WithFileUploads;

    public ?SeriesModel $series = null;

    public bool $creating = true;

    public string $title = '';

    public ?string $author = null;

    public ?string $artist = null;

    public ?int $year = null;

    public ?string $publication_date = null;

    public ?string $work_format = null;

    /** @var list<array{language:string,title:string,type:string}> */
    public array $alternateTitles = [];

    /** @var list<array{name:string,role:string,type:string}> */
    public array $credits = [];

    public string $franchisesText = '';

    public string $charactersText = '';

    /** @var list<array{provider:string,external_id:string,url:?string}> */
    public array $sourceReferences = [];

    public string $status = 'ongoing';

    public string $reading_direction = 'rtl';

    public ?string $default_reader_mode = null;

    public string $content_rating = 'safe';

    public bool $is_public = false;

    public ?string $synopsis = null;

    /** @var array<int, int> selected genre ids */
    public array $selectedGenres = [];

    /** @var array<int, int> selected tag ids */
    public array $selectedTags = [];

    /** @var array<int, string> chapter id => app-local datetime input */
    public array $scheduleTimes = [];

    /** @var list<int|string> chapter ids ticked for a bulk action */
    public array $selectedChapters = [];

    /** @var array<int, string> chapter id => where it stood when its row was drawn */
    #[Locked]
    public array $shown = [];

    /**
     * The result of the last chapter action, shown above the chapter list.
     * A session flash would only appear on the next full page load.
     */
    public ?string $chapterNotice = null;

    public bool $chapterNoticeIsError = false;

    /** The chapter whose history is open; one at a time. */
    public ?int $historyFor = null;

    /** @var array<int, string|null> chapter id => BCP 47 language code */
    public array $chapterLanguages = [];

    public $cover;

    public float $coverCropX = 0.5;

    public float $coverCropY = 0.5;

    public float $coverCropZoom = 1.0;

    public function mount(?SeriesModel $series = null): void
    {
        if ($series && $series->exists) {
            $this->series = $series;
            $this->creating = false;
            $this->title = $series->title;
            $this->author = $series->author;
            $this->artist = $series->artist;
            $this->year = $series->year;
            $this->publication_date = $series->publication_date?->format('Y-m-d');
            $this->work_format = $series->work_format;
            $this->alternateTitles = array_values($series->alternate_titles ?? []);
            $this->credits = array_values($series->credits ?? []);
            $this->franchisesText = implode("\n", $series->franchises ?? []);
            $this->charactersText = implode("\n", $series->characters ?? []);
            $this->sourceReferences = array_values($series->source_references ?? []);
            $this->status = $series->status;
            $this->reading_direction = $series->reading_direction;
            $this->default_reader_mode = $series->default_reader_mode;
            $this->content_rating = $series->content_rating;
            $this->is_public = $series->is_public;
            $this->synopsis = $series->synopsis;
            $this->selectedGenres = $series->genres->pluck('id')->all();
            $this->selectedTags = $series->tags->pluck('id')->all();
            $this->scheduleTimes = $series->chapters()
                ->scheduled()
                ->get()
                ->mapWithKeys(fn (Chapter $chapter) => [
                    $chapter->id => $chapter->published_at
                        ->timezone(config('app.timezone'))
                        ->format('Y-m-d\TH:i'),
                ])
                ->all();
            $this->chapterLanguages = $series->chapters()
                ->pluck('language', 'id')
                ->all();
        } else {
            $settings = app(Settings::class);

            $direction = $settings->get('default_reading_direction', 'rtl');
            $this->reading_direction = in_array($direction, SeriesModel::DIRECTIONS, true)
                ? $direction
                : 'rtl';

            $this->is_public = $settings->get('default_series_visibility', 'private') === 'public';

            $rating = $settings->get('default_content_rating', 'safe');
            $this->content_rating = in_array($rating, SeriesModel::RATINGS, true)
                ? $rating
                : 'safe';
        }
    }

    protected function rules(): array
    {
        return [
            'title' => ['required', 'string', 'max:255'],
            'author' => ['nullable', 'string', 'max:255'],
            'artist' => ['nullable', 'string', 'max:255'],
            'year' => ['nullable', 'integer', 'min:1900', 'max:2100'],
            'publication_date' => ['nullable', 'date_format:Y-m-d'],
            'work_format' => ['nullable', 'string', 'max:100', 'regex:/\A[a-z0-9]+(?:[_-][a-z0-9]+)*\z/'],
            'alternateTitles' => ['array', 'max:100'],
            'alternateTitles.*.language' => ['required', 'string', 'max:35', 'regex:/\A[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/'],
            'alternateTitles.*.title' => ['required', 'string', 'max:255'],
            'alternateTitles.*.type' => ['required', 'in:'.implode(',', SeriesModel::TITLE_TYPES)],
            'credits' => ['array', 'max:100'],
            'credits.*.name' => ['required', 'string', 'max:255'],
            'credits.*.role' => ['required', 'string', 'max:50', 'regex:/\A[a-z0-9]+(?:_[a-z0-9]+)*\z/'],
            'credits.*.type' => ['required', 'in:'.implode(',', SeriesModel::CREDIT_TYPES)],
            'franchisesText' => ['nullable', 'string', 'max:10000'],
            'charactersText' => ['nullable', 'string', 'max:50000'],
            'sourceReferences' => ['array', 'max:50'],
            'sourceReferences.*.provider' => ['required', 'string', 'max:100', 'regex:/\A[a-z0-9]+(?:[._-][a-z0-9]+)*\z/'],
            'sourceReferences.*.external_id' => ['required', 'string', 'max:255'],
            'sourceReferences.*.url' => ['nullable', 'string', 'max:2048', 'regex:/\Ahttps?:\/\/[^\s]+\z/u'],
            'status' => ['required', 'in:'.implode(',', SeriesModel::STATUSES)],
            'reading_direction' => ['required', 'in:'.implode(',', SeriesModel::DIRECTIONS)],
            'default_reader_mode' => ['nullable', 'in:'.implode(',', SeriesModel::READER_MODES)],
            'content_rating' => ['required', 'in:'.implode(',', SeriesModel::RATINGS)],
            'is_public' => ['required', 'boolean'],
            'synopsis' => ['nullable', 'string', 'max:5000'],
            'selectedGenres' => ['array'],
            'selectedGenres.*' => ['integer', 'exists:genres,id'],
            'selectedTags' => ['array'],
            'selectedTags.*' => ['integer', 'exists:tags,id'],
            'chapterLanguages' => ['array'],
            'chapterLanguages.*' => ['nullable', 'string', 'max:35', 'regex:/\A[a-z]{2,3}(?:-[A-Za-z0-9]{2,8})*\z/'],
            'cover' => [
                'nullable',
                'image',
                'mimes:jpg,jpeg,png,webp',
                'max:8192',
                'dimensions:min_width=1,min_height=1,max_width=20000,max_height=20000',
            ],
            'coverCropX' => ['required', 'numeric', 'between:0,1'],
            'coverCropY' => ['required', 'numeric', 'between:0,1'],
            'coverCropZoom' => ['required', 'numeric', 'between:1,3'],
        ];
    }

    /** Says at once that a file cannot be a cover, and lets go of it. */
    public function updatedCover(): void
    {
        try {
            $this->validateOnly('cover');
        } catch (ValidationException $e) {
            $this->cover = null;

            throw $e;
        }
    }

    public function toggleGenre(int $id): void
    {
        if (in_array($id, $this->selectedGenres, true)) {
            $this->selectedGenres = array_values(array_diff($this->selectedGenres, [$id]));
        } else {
            $this->selectedGenres[] = $id;
        }
    }

    public function toggleTag(int $id): void
    {
        if (in_array($id, $this->selectedTags, true)) {
            $this->selectedTags = array_values(array_diff($this->selectedTags, [$id]));
        } else {
            $this->selectedTags[] = $id;
        }
    }

    public function addAlternateTitle(): void
    {
        $this->alternateTitles[] = ['language' => '', 'title' => '', 'type' => 'alternate'];
    }

    public function removeAlternateTitle(int $index): void
    {
        unset($this->alternateTitles[$index]);
        $this->alternateTitles = array_values($this->alternateTitles);
    }

    public function addCredit(): void
    {
        $this->credits[] = ['name' => '', 'role' => 'artist', 'type' => 'person'];
    }

    public function removeCredit(int $index): void
    {
        unset($this->credits[$index]);
        $this->credits = array_values($this->credits);
    }

    public function addSourceReference(): void
    {
        $this->sourceReferences[] = ['provider' => '', 'external_id' => '', 'url' => null];
    }

    public function removeSourceReference(int $index): void
    {
        unset($this->sourceReferences[$index]);
        $this->sourceReferences = array_values($this->sourceReferences);
    }

    public function save()
    {
        $data = $this->validate();
        $franchises = $this->names('franchisesText', $data['franchisesText'], KomaArchiveV2::MAX_FRANCHISES);
        $characters = $this->names('charactersText', $data['charactersText'], KomaArchiveV2::MAX_CHARACTERS);

        $series = $this->series ?? new SeriesModel;
        $oldCoverPath = $series->cover_path;
        $oldThumbnailPath = $series->cover_thumbnail_path;
        $covers = app(SeriesCoverService::class);
        $prepared = null;

        if ($this->cover) {
            try {
                $prepared = $covers->prepare(
                    $this->cover,
                    (float) $data['coverCropX'],
                    (float) $data['coverCropY'],
                    (float) $data['coverCropZoom'],
                );
            } catch (ImageProcessingException|MediaWritesFrozen $e) {
                $this->addError('cover', $e->getMessage());

                return;
            } catch (Throwable $e) {
                report($e);
                $this->addError('cover', 'The cover and thumbnail could not be stored. The existing cover is unchanged.');

                return;
            }
        }

        try {
            DB::transaction(function () use ($series, $data, $franchises, $characters, $prepared) {
                $series->fill([
                    'title' => $data['title'],
                    'author' => $data['author'],
                    'artist' => $data['artist'],
                    'alternate_titles' => $this->distinct($data['alternateTitles'], ['language', 'type', 'title']),
                    'credits' => array_values($data['credits']),
                    'franchises' => $franchises,
                    'characters' => $characters,
                    'source_references' => $this->distinct($data['sourceReferences'], ['provider', 'external_id']),
                    'year' => $data['year'],
                    'publication_date' => filled($data['publication_date']) ? $data['publication_date'] : null,
                    'work_format' => filled($data['work_format']) ? $data['work_format'] : null,
                    'status' => $data['status'],
                    'reading_direction' => $data['reading_direction'],
                    'default_reader_mode' => filled($data['default_reader_mode']) ? $data['default_reader_mode'] : null,
                    'content_rating' => $data['content_rating'],
                    'is_public' => $data['is_public'],
                    'synopsis' => $data['synopsis'],
                ]);

                if ($prepared instanceof PreparedCover) {
                    $series->fill($prepared->attributes());
                }

                $series->save();
                $series->genres()->sync($this->selectedGenres);
                $series->tags()->sync($this->selectedTags);

                foreach ($data['chapterLanguages'] as $chapterId => $language) {
                    $series->chapters()
                        ->whereKey((int) $chapterId)
                        ->update(['language' => filled($language) ? $language : null]);
                }
            });
        } catch (Throwable $e) {
            if ($prepared instanceof PreparedCover) {
                $covers->discard($prepared);
            }

            report($e);
            $this->addError(
                $prepared ? 'cover' : 'title',
                'The series could not be saved. No media changes were kept.',
            );

            return;
        }

        if ($prepared instanceof PreparedCover) {
            $covers->deletePrevious($oldCoverPath, $oldThumbnailPath);
        }

        session()->flash('status', $this->creating ? 'Series created.' : 'Series saved.');

        return redirect()->route('admin.series.edit', $series);
    }

    public function togglePublish(int $chapterId, ChapterReview $review): void
    {
        Gate::authorize('edit_series');
        $chapter = $this->series?->chapters()->find($chapterId);

        if (! $chapter || $this->changedSinceShown($chapter)) {
            return;
        }

        if ($chapter->isPublished()) {
            $chapter->unpublish();
        } elseif (! $this->publishAsEditor($review, $chapter)) {
            return;
        }

        unset($this->scheduleTimes[$chapterId]);
        $this->countWaiting();
    }

    public function scheduleChapter(int $chapterId, ChapterReview $review): void
    {
        Gate::authorize('edit_series');
        $validated = $this->validate([
            "scheduleTimes.{$chapterId}" => ['required', 'date_format:Y-m-d\TH:i', 'after:now'],
        ], [], ["scheduleTimes.{$chapterId}" => 'publication time']);

        $chapter = $this->series?->chapters()->find($chapterId);

        if (! $chapter || $this->changedSinceShown($chapter)) {
            return;
        }

        $publishAt = CarbonImmutable::createFromFormat(
            'Y-m-d\TH:i',
            data_get($validated, "scheduleTimes.{$chapterId}"),
            config('app.timezone'),
        );

        if (! $chapter = $this->publishAsEditor($review, $chapter, $publishAt)) {
            return;
        }

        $this->scheduleTimes[$chapterId] = $chapter->published_at
            ->timezone(config('app.timezone'))
            ->format('Y-m-d\TH:i');

        $this->notifyChapters("Chapter {$chapter->displayNumber()} scheduled.");
        $this->countWaiting();
    }

    /** What a chapter's row says about where it stands. */
    private function standing(Chapter $chapter): string
    {
        return implode(' ', [$chapter->status, $chapter->review_state, $chapter->review_submitted_at?->getTimestamp()]);
    }

    /**
     * Whether someone moved the chapter on since its row was drawn. "Publish"
     * must not unpublish what another editor has just approved, or publish what
     * its uploader took back to fix.
     */
    private function changedSinceShown(Chapter ...$chapters): bool
    {
        $changed = array_filter($chapters, fn (Chapter $chapter) => $this->standing($chapter) !== ($this->shown[$chapter->id] ?? null));

        if ($changed === []) {
            return false;
        }

        $numbers = implode(', ', array_map(fn (Chapter $chapter) => $chapter->displayNumber(), $changed));
        $this->notifyChapters((count($changed) === 1 ? "Chapter {$numbers} has" : "Chapters {$numbers} have")
            .' changed since this page was loaded, so nothing was done. The list below is up to date now. Check it and try again.', true);

        return true;
    }

    /** The toolbar's review count is outside this component. */
    private function countWaiting(): void
    {
        $this->dispatch('review-waiting', count: app(ChapterReview::class)->waitingCount());
    }

    protected function publishAsEditor(ChapterReview $review, Chapter $chapter, ?CarbonImmutable $publishAt = null): ?Chapter
    {
        try {
            return $review->publishOrApprove($chapter, Auth::user(), $publishAt);
        } catch (ValidationException $e) {
            $this->notifyChapters("Chapter {$chapter->displayNumber()}: ".$e->validator->errors()->first(), true);

            return null;
        }
    }

    public function cancelSchedule(int $chapterId): void
    {
        Gate::authorize('edit_series');
        $chapter = $this->series?->chapters()->find($chapterId);

        if (! $chapter?->isScheduled()) {
            return;
        }

        $chapter->unpublish();
        unset($this->scheduleTimes[$chapterId]);

        $this->notifyChapters("Chapter {$chapter->displayNumber()} returned to draft.");
    }

    public function deleteChapter(int $chapterId, ChapterDeletionService $deletion): void
    {
        Gate::authorize('edit_series');
        $chapter = $this->series?->chapters()->find($chapterId);

        if (! $chapter) {
            return;
        }

        try {
            $cleanedUp = $deletion->delete($chapter);
        } catch (MediaWritesFrozen $e) {
            $this->notifyChapters($e->getMessage(), true);

            return;
        }
        unset($this->scheduleTimes[$chapterId], $this->chapterLanguages[$chapterId]);
        $this->selectedChapters = array_values(array_diff($this->selectedChapters, [$chapterId, (string) $chapterId]));

        $this->notifyChapters($cleanedUp
            ? 'Chapter deleted.'
            : 'Chapter deleted, but some page files could not be removed. Check the application log.', ! $cleanedUp);
        $this->countWaiting();
    }

    public function applyChapterBulk(string $action, ChapterBulkPublishing $publishing, ChapterDeletionService $deletion): void
    {
        Gate::authorize('edit_series');

        if (! $this->series) {
            return;
        }

        $this->validate([
            'selectedChapters' => ['required', 'array', 'min:1'],
            'selectedChapters.*' => ['integer', 'distinct'],
        ], [
            'selectedChapters.required' => 'Select at least one chapter.',
            'selectedChapters.min' => 'Select at least one chapter.',
        ]);

        abort_unless(in_array($action, ['publish', 'unpublish', 'delete'], true), 422);

        $ids = array_map('intval', $this->selectedChapters);
        $selected = count($ids);
        $label = fn (int $count): string => $count === 1 ? '1 chapter' : "{$count} chapters";

        if ($action === 'delete') {
            try {
                $deleted = $deletion->deleteMany($this->series, $ids);
            } catch (MediaWritesFrozen $e) {
                $this->notifyChapters($e->getMessage(), true);

                return;
            }
            $message = $deleted === false
                ? "Deleted {$label($selected)}, but some page files could not be removed. Check the application log."
                : "Deleted {$label($deleted)}.";
            $this->notifyChapters($message, $deleted === false);
        } else {
            // One that is out already is only skipped, so it does not matter here.
            if ($action === 'publish' && $this->changedSinceShown(
                ...$this->series->chapters()->findMany($ids)->reject(fn (Chapter $chapter) => $chapter->isPublished())->all(),
            )) {
                return;
            }

            $changed = $action === 'publish'
                ? $publishing->publish($this->series, $ids)
                : $publishing->unpublish($this->series, $ids);
            $unchanged = $selected - $changed;
            $state = $action === 'publish' ? 'published' : 'in draft';
            $done = $action === 'publish'
                ? "Published {$label($changed)}."
                : "Returned {$label($changed)} to draft.";
            $this->notifyChapters(match (true) {
                $changed === 0 => ($selected === 1 ? 'The selected chapter was' : 'The selected chapters were')." already {$state}.",
                $unchanged === 0 => $done,
                default => "{$done} {$unchanged} ".($unchanged === 1 ? 'was' : 'were')." already {$state}.",
            });
        }

        foreach ($ids as $id) {
            unset($this->scheduleTimes[$id]);
            if ($action === 'delete') {
                unset($this->chapterLanguages[$id]);
            }
        }

        $this->selectedChapters = [];
        $this->countWaiting();
    }

    public function toggleHistory(int $chapterId): void
    {
        Gate::authorize('edit_series');

        $this->historyFor = $this->historyFor === $chapterId ? null : $chapterId;
    }

    protected function notifyChapters(string $message, bool $error = false): void
    {
        $this->chapterNotice = $message;
        $this->chapterNoticeIsError = $error;
    }

    public function render()
    {
        $genres = Genre::orderBy('name')->get();
        $tags = Tag::orderBy('name')->get();

        $chapters = $this->series
            ? $this->series->chapters()->with('uploader:id,name')->withCount('pages')->orderByDesc('number')->get()
            : collect();
        $this->shown = $chapters->mapWithKeys(fn (Chapter $chapter) => [$chapter->id => $this->standing($chapter)])->all();

        return view('livewire.admin.series.edit', [
            'genres' => $genres,
            'tags' => $tags,
            'chapters' => $chapters,
            'history' => $chapters->firstWhere('id', $this->historyFor)?->history()->limit(50)->get() ?? collect(),
            'imageCapabilities' => app(ImageProcessor::class)->capabilities(),
        ]);
    }

    /**
     * One name per line, within what a series archive can carry.
     *
     * @return list<string>
     */
    private function names(string $field, ?string $value, int $max): array
    {
        $names = $this->lines($value);

        foreach ($names as $name) {
            if (mb_strlen($name) > 255) {
                throw ValidationException::withMessages([
                    $field => 'A line holds one name of up to 255 characters. Put each name on its own line.',
                ]);
            }
        }

        if (count($names) > $max) {
            throw ValidationException::withMessages([$field => "List {$max} names at most."]);
        }

        return $names;
    }

    /**
     * The rows without repeats of the same values, which an archive refuses.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @param  list<string>  $keys
     * @return list<array<string, mixed>>
     */
    private function distinct(array $rows, array $keys): array
    {
        return collect($rows)
            ->unique(fn (array $row): string => implode("\0", array_map(fn (string $key): string => (string) ($row[$key] ?? ''), $keys)))
            ->values()
            ->all();
    }

    /** @return list<string> */
    private function lines(?string $value): array
    {
        $lines = preg_split('/\R/u', (string) $value) ?: [];
        $lines = array_map('trim', $lines);

        return array_values(array_unique(array_filter($lines), SORT_STRING));
    }
}
