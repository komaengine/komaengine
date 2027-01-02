<?php

use App\Archives\ArchiveImportPolicy;
use App\Archives\SeriesArchiveExporter;
use App\Archives\SeriesArchiveImporter;
use App\Engine\Settings\Settings;
use App\Livewire\Admin\MyUploads;
use App\Livewire\Admin\Series\Edit;
use App\Livewire\Admin\Settings as SettingsComponent;
use App\Livewire\Admin\Uploader;
use App\Models\ApiToken;
use App\Models\Chapter;
use App\Models\ChapterHistoryEntry;
use App\Models\Page;
use App\Models\Series;
use App\Models\User;
use App\Publishing\BulkChapterUploadService;
use App\Publishing\ChapterReview;
use App\Publishing\ChapterUploadService;
use App\Support\Facades\Hook;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    // In the past: Livewire deletes temporary uploads older than a day.
    $this->travelTo(CarbonImmutable::parse('2026-07-20 12:00:00 UTC'));
    Storage::fake('media');
    $this->series = Series::create(['title' => 'Harbor Lights', 'status' => 'ongoing', 'is_public' => true])->fresh();
    $this->review = app(ChapterReview::class);

    $this->staff = function (string $role, string $name): User {
        $user = User::factory()->create(['name' => $name]);
        $user->assignRole($role);

        return $user;
    };
    $this->uploader = ($this->staff)('Uploader', 'Uma Uploader');
    $this->editor = ($this->staff)('Editor', 'Edie Editor');

    $this->reviewing = fn (bool $on = true) => app(Settings::class)->set(ChapterReview::SETTING, $on);
    $this->image = fn () => UploadedFile::fake()->image('001.jpg', 80, 120);

    $this->uploaded = function (?User $by = null, int $number = 1): Chapter {
        $chapter = $this->series->chapters()->make(['number' => $number, 'status' => 'draft']);
        $chapter->forceFill(['uploaded_by' => ($by ?? $this->uploader)->id])->save();

        return $chapter;
    };
    $this->submitted = fn (?CarbonImmutable $wants = null, int $number = 1): Chapter => $this->review
        ->submit(($this->uploaded)(null, $number), $this->uploader, $wants);

    // What a chapter is now: its review state if it has one, else its status.
    $this->state = fn (Chapter $chapter): string => $chapter->refresh()->review_state ?? $chapter->status;
    $this->history = fn (Chapter $chapter): array => $chapter->history()->get()->reverse()
        ->map(fn (ChapterHistoryEntry $entry) => [$entry->action, $entry->user_name])->values()->all();

    $this->hooks = [];
    foreach (['chapter.published', 'chapter.scheduled', 'chapter.submitted'] as $hook) {
        Hook::addAction($hook, function (Chapter $chapter) use ($hook) {
            $this->hooks[] = $hook;
        });
    }
    Hook::addAction('chapter.reviewed', function (Chapter $chapter, string $decision, User $editor) {
        $this->hooks[] = "chapter.reviewed {$decision} by {$editor->name}";
    });
});

/*
|--------------------------------------------------------------------------
| Every way a chapter is published
|--------------------------------------------------------------------------
*/

dataset('upload paths', [
    // path => [what someone who may publish gets, what an uploader gets under review]
    'page: Publish' => ['page', 'publish', 'published', 'submitted'],
    'page: Schedule' => ['page', 'schedule', 'scheduled', 'submitted'],
    'page: Save as draft' => ['page', 'saveDraft', 'draft', 'draft'],
    'API: publish' => ['api', ['publish' => '1'], 'published', 'submitted'],
    'API: publish for one chapter' => ['api', ['chapter' => ['publish' => '1']], 'published', 'submitted'],
    'API: publish_at' => ['api', ['publish_at' => '2026-07-21T12:00:00Z'], 'scheduled', 'submitted'],
    'API: the site publishes uploads by default' => ['api', ['default' => 'published'], 'published', 'submitted'],
    'API: draft' => ['api', ['publish' => '0'], 'draft', 'draft'],
]);

test('uploads obey the review setting for each role', function (
    string $way, string|array $request, string $asked, string $reviewed, string $role, bool $on,
) {
    ($this->reviewing)($on);
    $user = $role === 'Uploader' ? $this->uploader : ($this->staff)($role, 'Someone Else');

    if ($way === 'page') {
        Livewire::actingAs($user)->test(Uploader::class)
            ->set('seriesId', $this->series->id)
            ->set('number', '1')
            ->set('publishAt', $request === 'schedule' ? '2026-07-21T12:00' : null)
            ->set('incoming', [($this->image)()])
            ->call($request)
            ->assertHasNoErrors();
    } else {
        if (isset($request['default'])) {
            app(Settings::class)->set('default_chapter_status', $request['default']);
        }
        $response = $this->withToken(ApiToken::issue($user, 'CI')['plain_text_token'])
            ->post(route('api.v1.series.chapters.bulk', $this->series), [
                ...array_diff_key($request, ['chapter' => 1, 'default' => 1]),
                'chapters' => [['number' => '1', 'pages' => [($this->image)()], ...($request['chapter'] ?? [])]],
            ], ['Accept' => 'application/json'])
            ->assertCreated();
    }

    $expected = $on && $role === 'Uploader' ? $reviewed : $asked;
    $chapter = Chapter::sole();
    $submitted = $expected === 'submitted';
    expect(($this->state)($chapter))->toBe($expected);

    if ($submitted) {
        $wantsTime = $request === 'schedule' || isset($request['publish_at']);
        expect($chapter->status)->toBe(Chapter::STATUS_DRAFT)
            ->and($chapter->published_at)->toBeNull()
            ->and($chapter->review_submitted_at->equalTo(now()))->toBeTrue()
            ->and($chapter->review_publish_at?->toAtomString())->toBe($wantsTime ? '2026-07-21T12:00:00+00:00' : null)
            ->and($this->hooks)->toBe(['chapter.submitted'])
            ->and(($this->history)($chapter))->toBe([['uploaded', 'Uma Uploader'], ['submitted', 'Uma Uploader']]);
        auth()->logout();
        $this->get(route('reader', [$this->series, '1']))->assertNotFound();
        $this->get(route('home'))->assertOk()->assertDontSee('Harbor Lights');
    } else {
        expect($chapter->only(array_keys(Chapter::NOT_IN_REVIEW)))->toBe(Chapter::NOT_IN_REVIEW)
            ->and($this->hooks)->not->toContain('chapter.submitted');
    }

    if ($way === 'api') {
        $response->assertJsonPath('data.chapters.0.status', $submitted ? 'draft' : $expected)
            ->assertJsonPath('data.chapters.0.review', $submitted ? 'submitted' : null)
            ->assertJsonPath('data.chapters.0.scheduled', $expected === 'scheduled');
        expect($response->json('data.chapters.0'))->toHaveKey('review');
    }
})->with('upload paths')->with(['Uploader', 'Editor', 'Administrator'])->with(['review on' => true, 'review off' => false]);

test('an uploader cannot call the series editor\'s actions', function (string $method, array $arguments, bool $on) {
    ($this->reviewing)($on);
    $chapter = ($this->uploaded)();
    $component = Livewire::actingAs($this->editor)->test(Edit::class, ['series' => $this->series])
        ->set('selectedChapters', [$chapter->id])
        ->set("scheduleTimes.{$chapter->id}", '2026-07-21T12:00');

    $this->actingAs($this->uploader);
    $component->call($method, ...array_map(fn ($argument) => $argument === 'id' ? $chapter->id : $argument, $arguments))
        ->assertForbidden();

    expect(($this->state)($chapter))->toBe('draft');
})->with([
    'Publish' => ['togglePublish', ['id']],
    'Schedule' => ['scheduleChapter', ['id']],
    'Publish selected' => ['applyChapterBulk', ['publish']],
])->with(['review on' => true, 'review off' => false]);

test('every place that publishes a chapter is one this file covers', function () {
    $found = [];
    foreach (['app', 'extensions/plugins', 'plugins', 'routes'] as $root) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(base_path($root), FilesystemIterator::SKIP_DOTS)) as $file) {
            if ($file->getExtension() !== 'php' || str_contains($file->getPathname(), '/tests/')) {
                continue;
            }
            preg_match_all(
                "/->(?:publish|scheduleFor|publishDue)\(|'status' => (?:\w+::STATUS_(?:PUBLISHED|SCHEDULED)|'(?:published|scheduled)'|\\\$manifest\['status'\])/",
                (string) file_get_contents($file->getPathname()),
                $matches,
            );
            if ($matches[0] !== []) {
                $found[str_replace(base_path().'/', '', $file->getPathname())] = $matches[0];
            }
        }
    }
    ksort($found);

    // Adding a path? Decide what review means for it, then add it here.
    expect($found)->toBe([
        // Archives: people who can edit series only (SeriesArchiveImportTest).
        'app/Archives/SeriesArchiveImporter.php' => ["'status' => \$manifest['status']", "'status' => \$manifest['status']"],
        // The scheduler: only chapters already scheduled.
        'app/Console/Commands/PublishScheduledChapters.php' => ['->publishDue('],
        // The series editor's bulk action checks edit_series.
        'app/Livewire/Admin/Series/Edit.php' => ['->publish('],
        // The code those callers reach. All of it clears the review columns.
        'app/Models/Chapter.php' => ["'status' => self::STATUS_PUBLISHED", "'status' => self::STATUS_SCHEDULED", "'status' => self::STATUS_PUBLISHED"],
        'app/Publishing/ChapterBulkPublishing.php' => ["'status' => Chapter::STATUS_PUBLISHED"],
        // An editor's approval, and an editor's own publishing in the series editor.
        'app/Publishing/ChapterReview.php' => ['->publish(', '->scheduleFor('],
        // The upload page and the API: asks ChapterReview first.
        'app/Publishing/ChapterUploadService.php' => ['->scheduleFor(', '->publish('],
    ]);
});

test('code that names no uploader is held to the signed-in person\'s rule', function () {
    ($this->reviewing)();
    $store = fn (int $number) => app(ChapterUploadService::class)
        ->store($this->series, ['number' => $number], [($this->image)()], true);

    $this->actingAs($this->uploader);
    expect(($this->state)($store(1)))->toBe('submitted');

    // A command or a queued job has nobody signed in, and is the site's own code.
    auth()->logout();
    expect(($this->state)($store(2)))->toBe('published');
});

/*
|--------------------------------------------------------------------------
| Deciding
|--------------------------------------------------------------------------
*/

test('approving publishes, schedules, or keeps a draft', function (?string $at, string $expected, array $entries, array $hooks) {
    $chapter = ($this->submitted)(CarbonImmutable::parse('2026-07-21 12:00:00 UTC'));
    $this->hooks = [];
    $this->actingAs($this->editor);

    $approved = $at === 'draft'
        ? $this->review->approveAsDraft($chapter, $this->editor)
        : $this->review->approve($chapter, $this->editor, $at ? CarbonImmutable::parse($at) : null);

    expect(($this->state)($approved))->toBe($expected)
        ->and($approved->only(array_keys(Chapter::NOT_IN_REVIEW)))->toBe(Chapter::NOT_IN_REVIEW)
        ->and($approved->published_at?->toAtomString())->toBe(match ($expected) {
            'published' => '2026-07-20T12:00:00+00:00',
            'scheduled' => '2026-07-21T12:00:00+00:00',
            default => null,
        })
        ->and(array_slice(($this->history)($approved), 1))->toBe(array_map(fn ($entry) => [$entry, 'Edie Editor'], $entries))
        ->and($this->hooks)->toBe([...$hooks, 'chapter.reviewed approved by Edie Editor']);
})->with([
    'now' => [null, 'published', ['approved', 'published'], ['chapter.published']],
    'at a time' => ['2026-07-21 12:00:00 UTC', 'scheduled', ['approved', 'scheduled'], ['chapter.scheduled']],
    'at a time that has passed' => ['2026-07-20 11:59:00 UTC', 'published', ['approved', 'published'], ['chapter.published']],
    'as a draft' => ['draft', 'draft', ['approved'], []],
]);

test('returning needs a note, and the uploader can send the chapter again', function () {
    $chapter = ($this->submitted)();

    foreach (['', "  \n ", str_repeat('x', ChapterReview::MAX_NOTE + 1)] as $note) {
        expect(fn () => $this->review->returnWithNote($chapter, $this->editor, $note))->toThrow(ValidationException::class);
    }
    expect(($this->state)($chapter))->toBe('submitted');

    $this->review->returnWithNote($chapter, $this->editor, ' Page 3 is <b>upside down</b>. ');
    expect(($this->state)($chapter))->toBe('returned')
        ->and($chapter->history()->first()->note)->toBe('Page 3 is <b>upside down</b>.')
        ->and($chapter->isPublished())->toBeFalse()
        ->and(fn () => $this->review->approve($chapter, $this->editor, null))->toThrow(ValidationException::class);

    Livewire::actingAs($this->editor)->test(Edit::class, ['series' => $this->series])
        ->assertSee('Changes requested')
        ->call('toggleHistory', $chapter->id)
        ->assertSeeHtml('Page 3 is &lt;b&gt;upside down&lt;/b&gt;.');

    $this->review->submit($chapter, $this->uploader);
    expect(($this->state)($chapter))->toBe('submitted')
        ->and(($this->history)($chapter))->toBe([
            ['submitted', 'Uma Uploader'], ['returned', 'Edie Editor'], ['submitted', 'Uma Uploader'],
        ])
        ->and($this->hooks)->toBe(['chapter.submitted', 'chapter.reviewed returned by Edie Editor', 'chapter.submitted']);
});

test('withdrawing gives back a plain draft that keeps the time asked for', function () {
    $chapter = $this->review->withdraw(($this->submitted)(CarbonImmutable::parse('2026-07-21 12:00:00 UTC')), $this->uploader);

    expect(($this->state)($chapter))->toBe('draft')
        ->and($chapter->only('review_state', 'review_submitted_at'))->toBe(['review_state' => null, 'review_submitted_at' => null])
        ->and($chapter->review_publish_at->toAtomString())->toBe('2026-07-21T12:00:00+00:00')
        ->and(($this->history)($chapter))->toBe([['submitted', 'Uma Uploader'], ['withdrawn', 'Uma Uploader']])
        ->and(fn () => $this->review->withdraw($chapter, $this->uploader))->toThrow(ValidationException::class);
});

test('only the uploader or an editor submits and withdraws, and only an editor decides', function () {
    $other = ($this->staff)('Uploader', 'Otto Other');
    $member = ($this->staff)('Member', 'Mia Member');
    $draft = ($this->uploaded)(null, 2);
    $chapter = ($this->submitted)();

    foreach ([$other, $member] as $user) {
        expect(fn () => $this->review->submit($draft, $user))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->review->withdraw($chapter, $user))->toThrow(AuthorizationException::class);
    }
    foreach ([$this->uploader, $other, $member] as $user) {
        expect(fn () => $this->review->approve($chapter, $user, null))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->review->approveAsDraft($chapter, $user))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->review->returnWithNote($chapter, $user, 'No'))->toThrow(AuthorizationException::class);
    }

    // Being the uploader is not enough once the role is gone.
    $this->uploader->removeRole('Uploader');
    expect(fn () => $this->review->withdraw($chapter, $this->uploader->fresh()))->toThrow(AuthorizationException::class)
        ->and(($this->state)($chapter))->toBe('submitted')
        ->and(($this->state)($draft))->toBe('draft');

    $this->review->withdraw($chapter, $this->editor);
    expect(($this->state)($chapter))->toBe('draft');
});

test('only a draft can be submitted, once', function () {
    $chapter = ($this->submitted)();
    $published = ($this->uploaded)(null, 2);
    $published->publish();
    $scheduled = ($this->uploaded)(null, 3);
    $scheduled->scheduleFor(now()->addDay());

    foreach ([$chapter, $published, $scheduled] as $refused) {
        expect(fn () => $this->review->submit($refused, $this->uploader))->toThrow(ValidationException::class);
    }
    expect(($this->state)($published))->toBe('published')->and(($this->state)($scheduled))->toBe('scheduled');

    $chapter->delete();
    expect(fn () => $this->review->withdraw($chapter, $this->uploader))->toThrow(ValidationException::class, 'no longer exists');
});

test('two editors deciding on the same chapter: the first one counts', function () {
    $chapter = ($this->submitted)();
    // Both screens loaded the chapter while it was waiting.
    [$first, $second] = [Chapter::find($chapter->id), Chapter::find($chapter->id)];
    $admin = ($this->staff)('Administrator', 'Ada Admin');

    $this->review->approve($first, $this->editor, null);

    expect(fn () => $this->review->approve($second, $admin, null))->toThrow(ValidationException::class)
        ->and(fn () => $this->review->returnWithNote($second, $admin, 'Too late'))->toThrow(ValidationException::class)
        ->and(($this->state)($chapter))->toBe('published')
        ->and(array_count_values($this->hooks)['chapter.published'])->toBe(1)
        ->and($chapter->history()->where('action', 'approved')->count())->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Everything else that touches a submitted chapter
|--------------------------------------------------------------------------
*/

test('any other way of publishing it ends the review', function (string $method, array $arguments, string $expected) {
    $chapter = ($this->submitted)(CarbonImmutable::parse('2026-07-22 12:00:00 UTC'));

    Livewire::actingAs($this->editor)->test(Edit::class, ['series' => $this->series])
        ->assertSee('Waiting for review · asked for Jul 22, 12:00 PM')
        ->set('selectedChapters', [$chapter->id])
        ->set("scheduleTimes.{$chapter->id}", '2026-07-21T12:00')
        ->call($method, ...array_map(fn ($argument) => $argument === 'id' ? $chapter->id : $argument, $arguments))
        ->assertHasNoErrors();

    expect(($this->state)($chapter))->toBe($expected)
        ->and($chapter->only(array_keys(Chapter::NOT_IN_REVIEW)))->toBe(Chapter::NOT_IN_REVIEW);
})->with([
    'Publish' => ['togglePublish', ['id'], 'published'],
    'Schedule' => ['scheduleChapter', ['id'], 'scheduled'],
    'Publish selected' => ['applyChapterBulk', ['publish'], 'published'],
]);

test('unpublishing a chapter that is only a draft leaves it in review', function () {
    $chapter = ($this->submitted)();

    Livewire::actingAs($this->editor)->test(Edit::class, ['series' => $this->series])
        ->set('selectedChapters', [$chapter->id])
        ->call('applyChapterBulk', 'unpublish');
    $chapter->refresh()->unpublish();

    expect(($this->state)($chapter))->toBe('submitted');
});

test('the scheduler never publishes a submitted chapter', function () {
    $chapter = ($this->submitted)(CarbonImmutable::parse('2026-07-20 12:05:00 UTC'));

    $this->travel(2)->hours();
    $this->artisan('koma:publish-scheduled')->expectsOutput('Published 0 scheduled chapters.')->assertSuccessful();
    expect(($this->state)($chapter))->toBe('submitted');

    // Nor does it leave review columns on a chapter it does publish.
    $chapter->forceFill(['status' => 'scheduled', 'published_at' => now()->subMinute()])->saveQuietly();
    expect($chapter->publishDue())->toBeTrue()
        ->and(($this->state)($chapter))->toBe('published');
});

test('a submitted chapter is a plain draft in an export', function () {
    $chapter = ($this->submitted)();
    Storage::disk('media')->put('pages/one.png', UploadedFile::fake()->image('one.png', 20, 30)->getContent());
    $chapter->pages()->create(['sort_order' => 1, 'image_path' => 'pages/one.png', 'width' => 20, 'height' => 30]);
    $archive = tempnam(sys_get_temp_dir(), 'koma-review-').'.zip';

    try {
        app(SeriesArchiveExporter::class)->export($this->series, $archive);
        app(SeriesArchiveImporter::class)->import($archive, ArchiveImportPolicy::CREATE_UNIQUE);
        $zip = new ZipArchive;
        $zip->open($archive);
        $contents = '';
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            $contents .= str_ends_with($name, '.json') ? $zip->getFromIndex($i) : '';
        }
        $zip->close();
    } finally {
        @unlink($archive);
    }

    $imported = Chapter::query()->where('series_id', '!=', $this->series->id)->sole();
    expect($contents)->toContain('Harbor Lights')->not->toContain('review')
        ->and($imported->status)->toBe('draft')
        ->and($imported->only(array_keys(Chapter::NOT_IN_REVIEW)))->toBe(Chapter::NOT_IN_REVIEW);
});

test('a failing plugin cannot break an upload that was submitted', function () {
    ($this->reviewing)();
    Hook::addAction('chapter.submitted', fn () => throw new RuntimeException('The announcer is down'));

    $chapter = app(ChapterUploadService::class)
        ->store($this->series, ['number' => 1], [($this->image)()], true, null, $this->uploader);

    expect(($this->state)($chapter))->toBe('submitted');
    Storage::disk('media')->assertExists($chapter->pages->sole()->image_path);
});

test('a batch that fails submits nothing and tells nobody', function () {
    ($this->reviewing)();
    $pages = 0;
    Page::creating(function () use (&$pages) {
        throw_if(++$pages > 1, new RuntimeException('Disk full'));
    });

    expect(fn () => app(BulkChapterUploadService::class)->store($this->series, [
        ['number' => 1, 'pages' => [($this->image)()], 'publish' => true],
        ['number' => 2, 'pages' => [($this->image)()], 'publish' => true],
    ], $this->uploader))->toThrow(RuntimeException::class);

    expect(Chapter::count())->toBe(0)
        ->and($this->hooks)->toBe([])
        ->and(Storage::disk('media')->allFiles())->toBe([]);
});

/*
|--------------------------------------------------------------------------
| Screens
|--------------------------------------------------------------------------
*/

test('the upload page offers review only to people whose work is reviewed', function () {
    $page = fn (User $user) => Livewire::actingAs($user)->test(Uploader::class);

    $page($this->uploader)->assertSee('Publish chapter')->assertSee('Schedule chapter')->assertDontSee('Submit for review');

    ($this->reviewing)();
    $page($this->uploader)->assertSee('Submit for review')->assertSee('Save as draft')
        ->assertDontSee('Publish chapter')->assertDontSee('Schedule chapter');
    $page($this->editor)->assertSee('Publish chapter')->assertDontSee('Submit for review');
});

test('Submit for review sends the chapter, with or without a time', function (?string $at) {
    ($this->reviewing)();
    $upload = Livewire::actingAs($this->uploader)->test(Uploader::class)
        ->set('seriesId', $this->series->id)
        ->set('number', '1')
        ->set('incoming', [($this->image)()])
        ->set('publishAt', '2026-07-20T11:00')
        ->call('submitForReview')
        ->assertHasErrors('publishAt')
        ->set('publishAt', $at)
        ->call('submitForReview')
        ->assertHasNoErrors()
        ->assertRedirect(route('admin.uploads'));

    expect(($this->state)(Chapter::sole()))->toBe('submitted')
        ->and(Chapter::sole()->review_publish_at?->format('Y-m-d\TH:i'))->toBe($at)
        ->and(session('status'))->toBe('Chapter 1 sent for review. Readers see it once an editor approves it.');

    Livewire::actingAs($this->uploader)->test(MyUploads::class)->assertSee('Waiting for review');
})->with(['no time' => [null], 'a time' => ['2026-07-21T18:30']]);

test('a page opened before review was turned off publishes nothing by surprise', function () {
    Livewire::actingAs($this->uploader)->test(Uploader::class)
        ->set('seriesId', $this->series->id)
        ->set('number', '1')
        ->set('incoming', [($this->image)()])
        ->call('submitForReview')
        ->assertHasErrors('pages')
        ->assertCount('pages', 1);

    expect(Chapter::count())->toBe(0);
});

test('turning review off leaves waiting chapters waiting and says so', function () {
    $admin = ($this->staff)('Administrator', 'Ada Admin');
    $settings = fn () => Livewire::actingAs($admin)->test(SettingsComponent::class, ['tab' => 'publishing']);

    $settings()->assertSee('Review before publish')->assertSet('values.review_before_publish', false)
        ->assertDontSee('waiting for review now')
        ->set('values.review_before_publish', true)->call('save')->assertHasNoErrors();
    expect($this->review->enabled())->toBeTrue();

    $chapter = ($this->submitted)();
    $settings()->assertSee('1 chapter is waiting for review now.');
    ($this->submitted)(null, 2);
    $settings()->assertSee('2 chapters are waiting for review now.')
        ->set('values.review_before_publish', false)->call('save')->assertHasNoErrors();

    expect($this->review->enabled())->toBeFalse()
        ->and(($this->state)($chapter))->toBe('submitted')
        ->and($this->review->waitingCount())->toBe(2);
});

test('review columns cannot be set by mass assignment', function () {
    $chapter = $this->series->chapters()->create([
        'number' => 1, 'status' => 'draft', 'review_state' => 'submitted', 'review_publish_at' => now(),
    ]);

    expect($chapter->fresh()->only(array_keys(Chapter::NOT_IN_REVIEW)))->toBe(Chapter::NOT_IN_REVIEW);
});

test('the review migration keeps chapters and pages both ways', function () {
    $chapter = ($this->uploaded)();
    $chapter->pages()->create(['sort_order' => 1, 'image_path' => 'pages/one.png']);
    $migration = require database_path('migrations/2026_12_29_000100_add_review_columns_to_chapters_table.php');

    $migration->down();
    expect(Schema::hasColumn('chapters', 'review_state'))->toBeFalse()
        ->and(Chapter::count())->toBe(1)->and(Page::count())->toBe(1);

    $migration->up();
    expect(Schema::hasColumns('chapters', array_keys(Chapter::NOT_IN_REVIEW)))->toBeTrue()
        ->and(Chapter::sole()->uploaded_by)->toBe($this->uploader->id)->and(Page::count())->toBe(1);
});
