<?php

use App\Archives\KomaArchiveV1;
use App\Livewire\Admin\Chapters\Pages;
use App\Livewire\Admin\Series\Edit;
use App\Livewire\Admin\Uploader;
use App\Models\ApiToken;
use App\Models\Chapter;
use App\Models\ChapterHistoryEntry;
use App\Models\Series;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    Storage::fake('media');
    $this->series = Series::create(['title' => 'Harbor Lights', 'status' => 'ongoing', 'is_public' => true])->fresh();
    $this->editor = User::factory()->create(['name' => 'Edie Editor']);
    $this->editor->assignRole('Editor');
    $this->uploader = User::factory()->create(['name' => 'Uma Uploader']);
    $this->uploader->assignRole('Uploader');

    $this->image = fn () => UploadedFile::fake()->image('001.jpg', 800, 1200);

    // Oldest first, as [action, name].
    $this->history = fn (Chapter $chapter): array => $chapter->history()->get()->reverse()
        ->map(fn (ChapterHistoryEntry $entry) => [$entry->action, $entry->user_name])->values()->all();
});

test('an upload records who sent it and what they did with it', function (string $action, array $expected) {
    Livewire::actingAs($this->uploader)
        ->test(Uploader::class)
        ->set('seriesId', $this->series->id)
        ->set('number', '1')
        ->set('publishAt', now()->addDay()->format('Y-m-d\TH:i'))
        ->set('incoming', [($this->image)()])
        ->call($action)
        ->assertHasNoErrors();

    $chapter = Chapter::sole();
    expect($chapter->uploader->is($this->uploader))->toBeTrue()
        ->and(($this->history)($chapter))->toBe(array_map(fn ($entry) => [$entry, 'Uma Uploader'], $expected));
})->with([
    ['saveDraft', ['uploaded']],
    ['publish', ['uploaded', 'published']],
    ['schedule', ['uploaded', 'scheduled']],
]);

test('an API upload is recorded as the token owner\'s', function () {
    $token = ApiToken::issue($this->uploader, 'CI')['plain_text_token'];

    $this->withToken($token)->post(route('api.v1.series.chapters.bulk', $this->series), [
        'chapters' => [
            ['number' => '1', 'publish' => '1', 'pages' => [($this->image)()]],
            ['number' => '2', 'pages' => [($this->image)()]],
        ],
    ], ['Accept' => 'application/json'])->assertCreated();

    [$first, $second] = Chapter::orderBy('number')->get()->all();
    expect($first->uploaded_by)->toBe($this->uploader->id)
        ->and(($this->history)($first))->toBe([['uploaded', 'Uma Uploader'], ['published', 'Uma Uploader']])
        ->and(($this->history)($second))->toBe([['uploaded', 'Uma Uploader']]);
});

test('the series editor records each change once and by whom', function () {
    $chapter = $this->series->chapters()->create(['number' => 1, 'status' => 'draft']);

    Livewire::actingAs($this->editor)->test(Edit::class, ['series' => $this->series])
        ->set("scheduleTimes.{$chapter->id}", now()->addDay()->format('Y-m-d\TH:i'))
        ->call('scheduleChapter', $chapter->id)
        ->call('cancelSchedule', $chapter->id)
        ->call('togglePublish', $chapter->id)
        ->call('togglePublish', $chapter->id)
        ->set('selectedChapters', [$chapter->id])
        ->call('applyChapterBulk', 'publish')
        ->set('selectedChapters', [$chapter->id])
        ->call('applyChapterBulk', 'publish')
        ->set('selectedChapters', [$chapter->id])
        ->call('applyChapterBulk', 'unpublish');

    expect(($this->history)($chapter))->toBe(array_map(fn ($action) => [$action, 'Edie Editor'], [
        'scheduled', 'unpublished', 'published', 'unpublished', 'published', 'unpublished',
    ]));

    // Neither changes anything, so neither is history.
    $chapter->refresh()->unpublish();
    $chapter->publish();
    $chapter->publish();
    expect($chapter->history()->count())->toBe(7);
});

test('the scheduler is not mistaken for a person', function () {
    $chapter = $this->series->chapters()->create(['number' => 1, 'status' => 'draft']);
    $this->actingAs($this->editor);
    $chapter->scheduleFor(now()->addHour());
    auth()->logout();

    $this->travel(2)->hours();
    Artisan::call('koma:publish-scheduled');
    Artisan::call('koma:publish-scheduled');

    expect(($this->history)($chapter))->toBe([['scheduled', 'Edie Editor'], ['published_on_schedule', null]]);
});

test('page edits by one person in one sitting are one entry', function () {
    $chapter = $this->series->chapters()->create(['number' => 1, 'status' => 'draft']);
    foreach ([1, 2, 3] as $order) {
        Storage::disk('media')->put("pages/{$order}.jpg", 'page');
        $chapter->pages()->create(['sort_order' => $order, 'image_path' => "pages/{$order}.jpg"]);
    }
    $first = $chapter->pages()->first();
    $pages = fn (User $user) => Livewire::actingAs($user)
        ->test(Pages::class, ['series' => $this->series, 'chapter' => $chapter]);

    $pages($this->editor)
        ->call('movePage', $first->id, 'later')
        ->set("replacementFiles.{$first->id}", ($this->image)())
        ->call('replacePage', $first->id)
        ->assertHasNoErrors()
        ->call('deletePage', $first->id);
    expect(($this->history)($chapter))->toBe([['pages_changed', 'Edie Editor']]);

    $second = $chapter->pages()->first();
    $admin = User::factory()->create(['name' => 'Ada Admin']);
    $admin->assignRole('Administrator');
    $pages($admin)->call('movePage', $second->id, 'later');
    $this->travel(2)->hours();
    $pages($admin)->call('movePage', $second->id, 'earlier');

    expect(($this->history)($chapter))->toBe([
        ['pages_changed', 'Edie Editor'], ['pages_changed', 'Ada Admin'], ['pages_changed', 'Ada Admin'],
    ]);
});

test('editors see the uploader and the history, one chapter at a time', function () {
    $chapter = $this->series->chapters()->make(['number' => 1, 'status' => 'draft']);
    $chapter->forceFill(['uploaded_by' => $this->uploader->id])->save();
    $this->actingAs($this->editor);
    $chapter->publish();
    $old = $this->series->chapters()->create(['number' => 2, 'status' => 'draft']);
    $elsewhere = Series::create(['title' => 'Other', 'status' => 'ongoing'])
        ->chapters()->create(['number' => 1, 'status' => 'draft']);
    $elsewhere->publish();

    $editor = Livewire::actingAs($this->editor)->test(Edit::class, ['series' => $this->series])
        ->assertSee('Uploaded by Uma Uploader')
        ->assertDontSeeHtml('data-testid="chapter-history"')
        ->call('toggleHistory', $chapter->id)
        ->assertSeeInOrder(['Published', 'by Edie Editor'])
        ->call('toggleHistory', $old->id)
        ->assertSee('Nothing recorded yet.')
        ->call('toggleHistory', $old->id)
        ->assertDontSeeHtml('data-testid="chapter-history"')
        ->call('toggleHistory', $elsewhere->id)
        ->assertDontSeeHtml('data-testid="chapter-history"');

    expect($editor->viewData('history'))->toBeEmpty();
});

test('a deleted person leaves their name in the history and nothing else', function () {
    $chapter = $this->series->chapters()->make(['number' => 1, 'status' => 'draft']);
    $chapter->forceFill(['uploaded_by' => $this->uploader->id])->save();
    $this->actingAs($this->uploader);
    $chapter->publish();
    auth()->logout();

    $this->uploader->delete();

    expect($chapter->fresh()->uploaded_by)->toBeNull()
        ->and($chapter->history()->sole()->user_id)->toBeNull()
        ->and($chapter->history()->sole()->user_name)->toBe('Uma Uploader');
});

test('history goes with its chapter and never into an export', function () {
    $chapter = $this->series->chapters()->make(['number' => 1, 'status' => 'draft']);
    $chapter->forceFill(['uploaded_by' => $this->uploader->id])->save();
    Storage::disk('media')->put('pages/one.png', UploadedFile::fake()->image('one.png', 20, 30)->getContent());
    $chapter->pages()->create(['sort_order' => 1, 'image_path' => 'pages/one.png', 'width' => 20, 'height' => 30]);
    $chapter->publish();

    $response = $this->actingAs($this->editor)->get(route('admin.series.export', $this->series))->assertOk();
    $zip = new ZipArchive;
    $zip->open($response->baseResponse->getFile()->getPathname());
    $manifest = $zip->getFromName(KomaArchiveV1::MANIFEST_PATH);
    $zip->close();

    expect($manifest)->toContain('Harbor Lights')
        ->not->toContain('uploaded_by')
        ->not->toContain('Uma Uploader')
        ->not->toContain('history');

    $chapter->delete();
    expect(ChapterHistoryEntry::count())->toBe(0);
});

test('the migrations keep every chapter and page, both ways', function () {
    $chapter = $this->series->chapters()->create(['number' => 1, 'status' => 'published']);
    $chapter->pages()->create(['sort_order' => 1, 'image_path' => 'pages/one.png']);
    $migrations = array_map(
        fn (string $name) => require database_path("migrations/{$name}.php"),
        ['2026_12_28_000100_add_uploaded_by_to_chapters_table', '2026_12_28_000200_create_chapter_history_table'],
    );
    $kept = fn () => [DB::table('chapters')->count(), DB::table('pages')->count()];

    foreach (array_reverse($migrations) as $migration) {
        $migration->down();
    }
    expect(Schema::hasColumn('chapters', 'uploaded_by'))->toBeFalse()
        ->and(Schema::hasTable('chapter_history'))->toBeFalse()
        ->and($kept())->toBe([1, 1]);

    foreach ($migrations as $migration) {
        $migration->up();
    }
    expect($chapter->fresh()->uploaded_by)->toBeNull()
        ->and($kept())->toBe([1, 1]);
});
