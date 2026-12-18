<?php

use App\Archives\SeriesArchiveExporter;
use App\Archives\SeriesArchiveImporter;
use App\Branding\SiteBranding;
use App\Engine\Settings\Settings;
use App\Livewire\Admin\Chapters\Pages as ChapterPages;
use App\Livewire\Admin\Series\Edit as SeriesEdit;
use App\Livewire\Admin\Settings as SettingsComponent;
use App\Livewire\Admin\Uploader;
use App\Models\ApiToken;
use App\Models\Chapter;
use App\Models\Series;
use App\Models\User;
use App\Publishing\ChapterDeletionService;
use App\Publishing\SeriesDeletionService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\Buckets;

uses(RefreshDatabase::class);

// The media flows on disks with no local path: a local-backed disk whose
// path() throws, and a bucket on the S3 test server (group s3). Each test
// swaps the media disk for its own run; nothing here changes the config.

describe('on a disk without local paths', function () {
    pathFreeMediaFlows(fn () => Buckets::pathless());
});

describe('on the S3 test server', function () {
    pathFreeMediaFlows(fn () => Buckets::disk());
})->group('s3');

function pathFreeMediaFlows(Closure $makeDisk): void
{
    beforeEach(function () use ($makeDisk) {
        Storage::set('media', $makeDisk());
        Storage::fake('local');
        Cache::flush();
        $this->seed(RolePermissionSeeder::class);
        app(Settings::class)->set('installed_at', now()->toIso8601String());

        $this->admin = User::factory()->create();
        $this->admin->assignRole('Administrator');
        $this->series = Series::create([
            'title' => 'Portable Media',
            'slug' => 'portable-media',
            'status' => 'ongoing',
            'reading_direction' => 'rtl',
            'content_rating' => 'safe',
            'is_public' => true,
        ]);
    });

    test('the uploader stores each page under its chapter', function () {
        $chapter = pathFreeUpload($this->admin, $this->series, '1', 2);

        pathFreeExpectPages($chapter, 2);

        foreach ($chapter->pages()->get() as $index => $page) {
            expect($page->image_path)->toMatch(
                "#\\Apages/{$this->series->id}/{$chapter->id}/00".($index + 1).'\.(webp|jpg)\z#',
            );
        }
    });

    test('the bulk API stores each page under its chapter', function () {
        $token = ApiToken::issue($this->admin, 'Path-free media')['plain_text_token'];

        $this->withToken($token)
            ->post(route('api.v1.series.chapters.bulk', $this->series), ['chapters' => [[
                'number' => '4',
                'title' => 'Chapter 4',
                'pages' => [
                    UploadedFile::fake()->image('one.jpg', 800, 1200),
                    UploadedFile::fake()->image('two.png', 800, 1200),
                ],
            ]]], ['Accept' => 'application/json'])
            ->assertSuccessful();

        pathFreeExpectPages(Chapter::query()->where('series_id', $this->series->id)->sole(), 2);
    });

    test('a page is replaced and another deleted', function () {
        $chapter = pathFreeUpload($this->admin, $this->series, '1', 3);
        [$replaced, $deleted] = $chapter->pages()->get();

        Livewire::actingAs($this->admin)
            ->test(ChapterPages::class, ['series' => $this->series, 'chapter' => $chapter])
            ->set("replacementFiles.{$replaced->id}", UploadedFile::fake()->image('replacement.jpg', 700, 1100))
            ->call('replacePage', $replaced->id)
            ->assertHasNoErrors()
            ->call('deletePage', $deleted->id)
            ->assertHasNoErrors();

        $disk = Storage::disk('media');

        expect($replaced->fresh()->image_path)->not->toBe($replaced->image_path)
            ->and($disk->exists($replaced->image_path))->toBeFalse()
            ->and($disk->exists($deleted->image_path))->toBeFalse();
        pathFreeExpectPages($chapter, 2);
    });

    test('a cover is uploaded and then replaced', function () {
        pathFreeCover($this->admin, $this->series, 'first.jpg');
        $first = $this->series->fresh();
        pathFreeCover($this->admin, $this->series, 'second.jpg');
        $second = $this->series->fresh();
        $disk = Storage::disk('media');

        expect($second->cover_path)->not->toBe($first->cover_path)
            ->and($second->cover_path)->toMatch('#\Acovers/[0-9a-f-]{36}/cover\.(webp|jpg)\z#')
            ->and($disk->size($second->cover_path))->toBe($second->cover_file_size)
            ->and($disk->size($second->cover_thumbnail_path))->toBe($second->cover_thumbnail_file_size)
            ->and($disk->exists($first->cover_path))->toBeFalse()
            ->and($disk->exists($first->cover_thumbnail_path))->toBeFalse();
    });

    test('the logo and icon are stored, replaced, and removed', function () {
        $settings = Livewire::actingAs($this->admin)
            ->test(SettingsComponent::class, ['tab' => 'branding'])
            ->set('logoUpload', UploadedFile::fake()->image('first.png', 400, 100))
            ->set('iconUpload', UploadedFile::fake()->image('icon.png', 256, 256))
            ->assertHasNoErrors();
        $firstLogo = app(SiteBranding::class)->logo()['path'];
        $icon = app(SiteBranding::class)->icon()['path'];

        $settings->set('logoUpload', UploadedFile::fake()->image('second.png', 300, 150))->assertHasNoErrors();
        $secondLogo = app(SiteBranding::class)->logo()['path'];
        $disk = Storage::disk('media');

        expect($firstLogo)->toStartWith('branding/logo-')
            ->and($icon)->toStartWith('branding/icon-')
            ->and($secondLogo)->not->toBe($firstLogo)
            ->and($disk->exists($firstLogo))->toBeFalse()
            ->and($disk->exists($secondLogo))->toBeTrue()
            ->and($disk->exists($icon))->toBeTrue();

        $settings->call('removeLogo')->call('removeIcon');

        expect($disk->exists($secondLogo))->toBeFalse()
            ->and($disk->exists($icon))->toBeFalse()
            ->and(app(SiteBranding::class)->logo())->toBeNull()
            ->and(app(SiteBranding::class)->icon())->toBeNull();
    });

    test('a series is exported, deleted, and imported again', function () {
        $chapter = pathFreeUpload($this->admin, $this->series, '1', 2);
        pathFreeCover($this->admin, $this->series, 'cover.jpg');
        $disk = Storage::disk('media');
        $pageBytes = $chapter->pages()->get()->map(fn ($page) => $disk->get($page->image_path))->all();
        $coverBytes = $disk->get($this->series->fresh()->cover_path);
        $directory = storage_path('framework/testing/path-free-'.Str::uuid());
        $archive = $directory.'/portable-media.koma.zip';
        File::ensureDirectoryExists($directory);

        try {
            app(SeriesArchiveExporter::class)->export($this->series->fresh(), $archive);
            expect(app(SeriesDeletionService::class)->delete($this->series->fresh()))->toBeTrue()
                ->and($disk->allFiles())->toBe([]);

            $imported = app(SeriesArchiveImporter::class)->import($archive)->series;
        } finally {
            File::deleteDirectory($directory);
        }

        $importedChapter = $imported->chapters()->sole();

        expect($importedChapter->pages()->get()->map(fn ($page) => $disk->get($page->image_path))->all())->toBe($pageBytes)
            ->and($disk->get($imported->cover_path))->toBe($coverBytes);
        // An import keeps its media under its own imports/{uuid}/ folder.
        pathFreeExpectPages($importedChapter, 2, 'imports/');
    });

    test('deleting a chapter and then its series removes their media', function () {
        $first = pathFreeUpload($this->admin, $this->series, '1', 2);
        $second = pathFreeUpload($this->admin, $this->series, '2', 1);
        pathFreeCover($this->admin, $this->series, 'cover.jpg');
        $firstPaths = $first->pages()->pluck('image_path')->all();
        $disk = Storage::disk('media');

        expect(app(ChapterDeletionService::class)->delete($first))->toBeTrue();

        foreach ($firstPaths as $path) {
            expect($disk->exists($path))->toBeFalse();
        }

        pathFreeExpectPages($second, 1);

        expect(app(SeriesDeletionService::class)->delete($this->series->fresh()))->toBeTrue()
            ->and($disk->allFiles())->toBe([]);
    });

    test('the reader marks a page missing from the disk as unavailable', function () {
        $chapter = pathFreeUpload($this->admin, $this->series, '1', 3);
        $chapter->update(['status' => Chapter::STATUS_PUBLISHED, 'published_at' => now()->subMinute()]);
        $pages = $chapter->pages()->get();
        Storage::disk('media')->delete($pages[1]->image_path);

        $this->get(route('reader', [$this->series, $chapter->displayNumber()]))
            ->assertOk()
            ->assertSeeInOrder([$pages[0]->url(), 'Page 2 is unavailable.', $pages[2]->url()], false)
            ->assertDontSee('Page 1 is unavailable.')
            ->assertDontSee('Page 3 is unavailable.');
    });
}

/** Uploads a chapter of $count pages through the admin uploader. */
function pathFreeUpload(User $admin, Series $series, string $number, int $count): Chapter
{
    Livewire::actingAs($admin)
        ->test(Uploader::class)
        ->set('seriesId', $series->id)
        ->set('number', $number)
        ->set('incoming', array_map(
            fn (int $index) => UploadedFile::fake()->image("page-{$index}.jpg", 800 + $index, 1200),
            range(1, $count),
        ))
        ->call('saveDraft')
        ->assertHasNoErrors();

    return Chapter::query()->where('series_id', $series->id)->where('number', $number)->sole();
}

function pathFreeCover(User $admin, Series $series, string $name): void
{
    Livewire::actingAs($admin)
        ->test(SeriesEdit::class, ['series' => $series->fresh()])
        ->set('cover', UploadedFile::fake()->image($name, 1400, 2000))
        ->call('save')
        ->assertHasNoErrors();
}

/** Every page row has its image on the media disk, under its chapter's folder, at its recorded size. */
function pathFreeExpectPages(Chapter $chapter, int $count, ?string $folder = null): void
{
    $disk = Storage::disk('media');
    $pages = $chapter->pages()->get();

    expect($pages)->toHaveCount($count);

    foreach ($pages as $page) {
        expect($page->image_path)->toStartWith($folder ?? "pages/{$chapter->series_id}/{$chapter->id}/")
            ->and($disk->size($page->image_path))->toBe($page->file_size);
    }
}
