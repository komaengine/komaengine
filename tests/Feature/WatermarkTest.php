<?php

use App\Archives\ArchiveException;
use App\Archives\ArchiveImportPolicy;
use App\Archives\SeriesArchiveExporter;
use App\Archives\SeriesArchiveImporter;
use App\Engine\Settings\Settings;
use App\Livewire\Admin\Chapters\Pages as ChapterPages;
use App\Livewire\Admin\Uploader;
use App\Media\ImageProcessingException;
use App\Media\MediaUrls;
use App\Media\Migration\MediaMigrationState;
use App\Media\Migration\MediaWritesFrozen;
use App\Media\ReferencedMedia;
use App\Media\Watermark\Mark;
use App\Media\Watermark\MarkingTime;
use App\Media\Watermark\MarkOutcome;
use App\Media\Watermark\PageMarker;
use App\Media\Watermark\PageStamper;
use App\Media\Watermark\Watermark;
use App\Models\ApiToken;
use App\Models\Chapter;
use App\Models\Page;
use App\Models\Series;
use App\Models\User;
use App\Publishing\ChapterDeletionService;
use App\Publishing\ChapterPageService;
use App\Publishing\SeriesDeletionService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\AnimatedPng;
use Tests\Support\Buckets;
use Tests\Support\FailingWritesDisk;
use Tests\Support\StampThen;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('media');
    Storage::fake('local');
    Cache::flush();
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->set('installed_at', now()->toIso8601String());

    $this->admin = User::factory()->create();
    $this->admin->assignRole('Administrator');
    $this->series = Series::create([
        'title' => 'Marked Series', 'slug' => 'marked-series', 'status' => 'ongoing',
        'reading_direction' => 'rtl', 'content_rating' => 'safe', 'is_public' => true,
    ]);
    $this->work = storage_path('framework/testing/watermark-'.Str::uuid());
    File::ensureDirectoryExists($this->work);
});

afterEach(fn () => File::deleteDirectory($this->work));

/** An import that stops adding marks after one second. */
class HurriedImporter extends SeriesArchiveImporter
{
    protected int $watermarkSeconds = 1;
}

/** Turns the watermark on, with a logo of its own colour, and returns the mark. */
function markPages(string $color = '#d02020', array $settings = []): Mark
{
    $logo = wmImage(120, 40, $color);
    $path = Watermark::DIRECTORY.'/mark-'.md5($logo).'.png';
    Storage::disk('media')->put($path, $logo);
    app(Settings::class)->setMany([Watermark::KIND => Mark::LOGO, Watermark::LOGO => ['path' => $path], ...$settings]);

    return app(Watermark::class)->mark();
}

/** @param  int  $alpha  0 is solid, 127 is nothing */
function wmImage(int $width, int $height, string $color, string $format = 'png', int $alpha = 0): string
{
    $image = imagecreatetruecolor($width, $height);
    imagealphablending($image, false);
    imagesavealpha($image, true);
    [$red, $green, $blue] = sscanf($color, '#%02x%02x%02x');
    imagefill($image, 0, 0, imagecolorallocatealpha($image, $red, $green, $blue, $alpha));
    ob_start();
    $format === 'png' ? imagepng($image) : imagejpeg($image, null, 95);

    return ob_get_clean();
}

/** @return array{int, int, int, int} red, green, blue, and GD's alpha */
function wmPixel(string $bytes, int $x, int $y): array
{
    $color = imagecolorat(imagecreatefromstring($bytes), $x, $y);

    return [$color >> 16 & 0xFF, $color >> 8 & 0xFF, $color & 0xFF, $color >> 24 & 0x7F];
}

function wmPage(string $name = 'page.jpg'): UploadedFile
{
    return UploadedFile::fake()->createWithContent($name, wmImage(400, 600, '#f0f0f0', str_ends_with($name, '.png') ? 'png' : 'jpeg'));
}

function wmUpload(User $admin, Series $series, string $number, int $count): Chapter
{
    Livewire::actingAs($admin)
        ->test(Uploader::class)
        ->set('seriesId', $series->id)
        ->set('number', $number)
        ->set('incoming', array_map(fn (int $index) => wmPage("page-{$index}.jpg"), range(1, $count)))
        ->call('saveDraft')
        ->assertHasNoErrors();

    return Chapter::query()->where('series_id', $series->id)->where('number', $number)->sole();
}

/** @return list<string> every media file but the watermark's own logo and the covers */
function wmFiles(): array
{
    return collect(Storage::disk('media')->allFiles())
        ->reject(fn (string $path) => Str::startsWith($path, [Watermark::DIRECTORY.'/', 'covers/']) || str_contains($path, '/covers/'))
        ->sort()->values()->all();
}

/**
 * The page files on the disk are exactly the ones the rows name, at their
 * recorded sizes, and every page carries this mark (or none carries any).
 */
function wmExpectFiles(int $pages, ?Mark $mark): void
{
    $disk = Storage::disk('media');
    $rows = Page::query()->get();

    expect($rows)->toHaveCount($pages)
        ->and(wmFiles())->toBe($rows->flatMap->files()->sort()->values()->all())
        ->and(count(wmFiles()))->toBe($mark === null ? $pages : 2 * $pages);

    foreach ($rows as $page) {
        expect($disk->size($page->image_path))->toBe($page->file_size)
            ->and($page->mark)->toBe($mark?->fingerprint());

        if ($mark === null) {
            expect([$page->clean_path, $page->clean_size])->toBe([null, null]);

            continue;
        }

        $original = $disk->get($page->clean_path);
        $marked = $disk->get($page->image_path);

        expect(strlen($original))->toBe($page->clean_size)
            ->and($page->image_path)->toStartWith(dirname($page->clean_path).'/marked/'.pathinfo($page->clean_path, PATHINFO_FILENAME).'-')
            ->and($marked)->not->toBe($original)
            ->and(array_slice(getimagesizefromstring($marked), 0, 2))->toBe(array_slice(getimagesizefromstring($original), 0, 2));
    }
}

/** @return array<string, string> original's path => SHA-256 */
function wmOriginals(): array
{
    return Page::query()->orderBy('id')->get()
        ->mapWithKeys(fn (Page $page) => [$page->originalPath() => hash('sha256', Storage::disk('media')->get($page->originalPath()))])
        ->all();
}

describe('on a local disk', fn () => wmFlows(fn () => Storage::fake('media')));

describe('on a disk without local paths', fn () => wmFlows(fn () => Buckets::pathless()));

describe('on the S3 test server', fn () => wmFlows(fn () => Buckets::disk()))->group('s3');

/** What a site does with its pages, with the watermark on. */
function wmFlows(Closure $makeDisk): void
{
    beforeEach(function () use ($makeDisk) {
        Storage::set('media', $makeDisk());
        $this->mark = markPages();
    });

    test('uploads, replacements, reordering, and deletions keep both files of each page', function () {
        $chapter = wmUpload($this->admin, $this->series, '1', 4);
        wmExpectFiles(4, $this->mark);
        [$first, $second] = $chapter->pages()->get();
        $before = wmOriginals();

        app(ChapterPageService::class)->reorder($chapter, $chapter->pages()->pluck('id')->reverse()->values()->all(), $this->admin);
        wmExpectFiles(4, $this->mark);
        expect(wmOriginals())->toBe($before);

        Livewire::actingAs($this->admin)
            ->test(ChapterPages::class, ['series' => $this->series, 'chapter' => $chapter])
            ->set("replacementFiles.{$first->id}", wmPage('replacement.jpg'))
            ->call('replacePage', $first->id)
            ->assertHasNoErrors();
        wmExpectFiles(4, $this->mark);
        expect($first->fresh()->clean_path)->not->toBe($first->clean_path)
            ->and(Storage::disk('media')->exists($first->clean_path))->toBeFalse();

        app(ChapterPageService::class)->delete($chapter, $second, $this->admin);
        wmExpectFiles(3, $this->mark);

        $other = wmUpload($this->admin, $this->series, '2', 2);
        wmExpectFiles(5, $this->mark);
        expect(app(ChapterDeletionService::class)->delete($other))->toBeTrue();
        wmExpectFiles(3, $this->mark);
        expect(app(SeriesDeletionService::class)->delete($this->series->fresh()))->toBeTrue();
        wmExpectFiles(0, $this->mark);
    });

    test('the bulk API marks its pages, and one it refuses leaves nothing', function () {
        $token = ApiToken::issue($this->admin, 'Watermark')['plain_text_token'];
        $send = fn (array $chapters) => $this->withToken($token)
            ->post(route('api.v1.series.chapters.bulk', $this->series), ['chapters' => $chapters], ['Accept' => 'application/json']);

        $send([['number' => '1', 'pages' => [wmPage(), wmPage('two.png')]]])->assertSuccessful()
            ->assertJsonMissing(['clean_path'])->assertDontSee('marked/');
        wmExpectFiles(2, $this->mark);

        $broken = UploadedFile::fake()->createWithContent('animated.png', AnimatedPng::bytes());
        $send([
            ['number' => '2', 'pages' => [wmPage()]],
            ['number' => '3', 'pages' => [wmPage(), $broken]],
        ])->assertUnprocessable();
        wmExpectFiles(2, $this->mark);
    });

    test('a mark is applied, changed, and removed without touching an original', function () {
        app(Settings::class)->set(Watermark::KIND, 'off');
        $chapter = wmUpload($this->admin, $this->series, '1', 2);
        wmExpectFiles(2, null);
        $originals = wmOriginals();
        $columns = ['id', 'sort_order', 'image_path', 'width', 'height', 'file_size', 'clean_path', 'clean_size', 'mark', 'created_at'];
        $untouched = $chapter->pages()->toBase()->get($columns);
        $marker = app(PageMarker::class);
        $all = fn (Closure $do) => $chapter->pages()->get()->map(fn (Page $page) => $do($page)->outcome)->unique()->sole();

        expect($all(fn (Page $page) => $marker->apply($page, $this->mark)))->toBe(MarkOutcome::Marked);
        wmExpectFiles(2, $this->mark);
        expect(wmOriginals())->toBe($originals);
        $files = wmFiles();

        expect($all(fn (Page $page) => $marker->apply($page, $this->mark)))->toBe(MarkOutcome::Unchanged)
            ->and(wmFiles())->toBe($files);

        $green = markPages('#20a020');
        expect($all(fn (Page $page) => $marker->apply($page, $green)))->toBe(MarkOutcome::Marked)
            ->and(array_intersect($files, wmFiles()))->toHaveCount(2);
        wmExpectFiles(2, $green);
        expect(wmOriginals())->toBe($originals);

        expect($all(fn (Page $page) => $marker->remove($page)))->toBe(MarkOutcome::Removed);
        wmExpectFiles(2, null);
        expect(wmOriginals())->toBe($originals)
            ->and($chapter->pages()->toBase()->get($columns))->toEqual($untouched)
            ->and($all(fn (Page $page) => $marker->remove($page)))->toBe(MarkOutcome::Unchanged);
    });

    test('an export carries no mark, and an import gets the mark of the site it is on', function () {
        $chapter = wmUpload($this->admin, $this->series, '1', 2);
        $archive = $this->work.'/marked.koma.zip';
        $originals = array_values(wmOriginals());
        $sizes = $chapter->pages()->pluck('clean_size')->all();
        app(SeriesArchiveExporter::class)->export($this->series->fresh(), $archive);
        expect(app(SeriesDeletionService::class)->delete($this->series->fresh()))->toBeTrue();

        app(Settings::class)->set(Watermark::KIND, 'off');
        $plain = app(SeriesArchiveImporter::class)->import($archive)->series;
        wmExpectFiles(2, null);
        expect(array_values(wmOriginals()))->toBe($originals)
            ->and(Page::query()->orderBy('id')->pluck('file_size')->all())->toBe($sizes);

        // The same series again, in place of the first, now with another mark.
        $green = markPages('#20a020');
        app(SeriesArchiveImporter::class)->import($archive, ArchiveImportPolicy::REPLACE, $plain->id, true);
        wmExpectFiles(2, $green);
        expect(array_values(wmOriginals()))->toBe($originals)
            ->and(Series::query()->count())->toBe(1);

        app(SeriesArchiveImporter::class)->import($archive, ArchiveImportPolicy::REPLACE, $plain->id, true);
        wmExpectFiles(2, $green);
    });

    test('a gallery is imported with its own bytes as the originals', function () {
        $gallery = $this->work.'/gallery.zip';
        $pages = [wmImage(90, 130, '#ffffff'), wmImage(100, 140, '#ffffff', 'jpeg')];
        $zip = new ZipArchive;
        $zip->open($gallery, ZipArchive::CREATE);
        $zip->addFromString('manifest.json', json_encode([
            'version' => 1, 'source' => 'example-scanner', 'source_id' => 7, 'url' => 'https://gallery.example/g/7',
            'title' => 'Gallery', 'title_original' => 'Gallery', 'title_original_language' => 'ja',
            'language' => 'english', 'published_on' => '2025-04-04', 'work_format' => 'doujinshi',
            'artists' => [], 'groups' => [], 'franchises' => [], 'characters' => [], 'tags' => [],
            'pages' => ['page-0001.png', 'page-0002.jpg'],
        ]));
        $zip->addFromString('pages/page-0001.png', $pages[0]);
        $zip->addFromString('pages/page-0002.jpg', $pages[1]);
        $zip->close();

        $series = app(SeriesArchiveImporter::class)->import($gallery)->series;

        wmExpectFiles(2, $this->mark);
        expect(array_values(wmOriginals()))->toBe(array_map(fn (string $bytes) => hash('sha256', $bytes), $pages))
            // The cover it takes from the first page stays unmarked.
            ->and(wmPixel(Storage::disk('media')->get($series->cover_path), 85, 125)[1])->toBeGreaterThan(240);
    });

    test('an import that fails leaves no file, marked or not', function () {
        wmUpload($this->admin, $this->series, '1', 2);
        $archive = $this->work.'/marked.koma.zip';
        app(SeriesArchiveExporter::class)->export($this->series->fresh(), $archive);
        $before = wmFiles();
        $during = [];

        expect(function () use ($archive, &$during) {
            app(SeriesArchiveImporter::class)->import(
                $archive, ArchiveImportPolicy::REPLACE, $this->series->id, true,
                committing: function () use (&$during): void {
                    $during = wmFiles();

                    throw new RuntimeException('The database went away.');
                },
            );
        })->toThrow(ArchiveException::class);

        expect($during)->toHaveCount(8)
            ->and(wmFiles())->toBe($before);
        wmExpectFiles(2, $this->mark);
    });
}

describe('with no watermark set', function () {
    test('every page is stored as before', function () {
        $chapter = wmUpload($this->admin, $this->series, '1', 2);
        wmExpectFiles(2, null);

        expect(wmFiles())->toBe(["pages/{$this->series->id}/{$chapter->id}/001.webp", "pages/{$this->series->id}/{$chapter->id}/002.webp"]);
    });

    test('settings that cannot be drawn count as none', function (array $settings) {
        app(Settings::class)->setMany($settings);

        expect(app(Watermark::class)->mark())->toBeNull();
        wmUpload($this->admin, $this->series, '1', 1);
        wmExpectFiles(1, null);
    })->with([
        'off with a text' => [[Watermark::KIND => 'off', Watermark::TEXT => 'My Site']],
        'an unknown kind' => [[Watermark::KIND => 'video']],
        'an empty text' => [[Watermark::KIND => Mark::TEXT, Watermark::TEXT => '  ']],
        'a text that is too long' => [[Watermark::KIND => Mark::TEXT, Watermark::TEXT => str_repeat('a', Mark::MAX_TEXT + 1)]],
        'a logo with no file' => [[Watermark::KIND => Mark::LOGO]],
        'a logo elsewhere on the disk' => [[Watermark::KIND => Mark::LOGO, Watermark::LOGO => ['path' => 'pages/1/1/001.webp']]],
        'a logo outside its folder' => [[Watermark::KIND => Mark::LOGO, Watermark::LOGO => ['path' => 'watermark/../branding/mark-'.str_repeat('a', 32).'.png']]],
    ]);
});

test('a mark keeps its settings in range, and its fingerprint changes with each of them', function () {
    $mark = Mark::logo('watermark/a.png');
    $others = [
        Mark::logo('watermark/b.png'), Mark::text('watermark/a.png'), Mark::logo('watermark/a.png', 'center'),
        Mark::logo('watermark/a.png', size: 21), Mark::logo('watermark/a.png', opacity: 61),
    ];
    $prints = array_map(fn (Mark $mark) => $mark->fingerprint(), [$mark, ...$others]);

    expect([$mark->position, $mark->size, $mark->opacity])->toBe(['bottom-right', 20, 60])
        ->and(array_unique($prints))->toHaveCount(6)
        ->and($mark->fingerprint())->toMatch('/\A[0-9a-f]{16}\z/')->toBe(Mark::logo('watermark/a.png')->fingerprint());

    $odd = Mark::logo('watermark/a.png', 'sideways', 900, 0);
    expect([$odd->position, $odd->size, $odd->opacity])->toBe(['bottom-right', Mark::MAX_SIZE, Mark::MIN_OPACITY]);
});

describe('a page that cannot be marked', function () {
    test('is uploaded without one, and the log says why', function (Closure $break, string $reason) {
        $mark = markPages();
        $break();
        Log::spy();

        wmUpload($this->admin, $this->series, '1', 1);

        wmExpectFiles(1, null);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => str_contains($context['reason'], $reason));

        // An existing page says so too, and stays as it is.
        $result = app(PageMarker::class)->apply(Page::query()->sole(), $mark);
        expect($result->outcome)->toBe(MarkOutcome::Skipped)
            ->and($result->reason)->toContain($reason);
        wmExpectFiles(1, null);
    })->with([
        'no WebP support' => [fn () => app()->instance(PageStamper::class, new PageStamper(false)), 'cannot write WebP'],
        'too little memory' => [fn () => app()->instance(PageStamper::class, new class extends PageStamper
        {
            protected function memoryLimit(): int
            {
                // Two copies of a 400 by 600 page do not fit.
                return memory_get_usage() + 17 * 1024 * 1024;
            }
        }), 'memory limit is too low'],
        'the logo is gone' => [fn () => Storage::disk('media')->deleteDirectory('watermark'), 'logo is missing'],
        'the logo is no image' => [fn () => Storage::disk('media')->put(app(Watermark::class)->mark()->content, 'text'), 'JPEG, PNG, and WebP'],
        'text without FreeType' => [function () {
            app(Settings::class)->setMany([Watermark::KIND => Mark::TEXT, Watermark::TEXT => 'My Site']);
            app()->instance(PageStamper::class, new class extends PageStamper
            {
                public function drawsText(): bool
                {
                    return false;
                }

                public function stamp(string $original, Mark $mark): App\Media\ProcessedImage
                {
                    return parent::stamp($original, Mark::text('My Site'));
                }
            });
        }, 'cannot draw text'],
    ]);

    test('is stored without one when the marked copy cannot be', function () {
        $chapter = wmUpload($this->admin, $this->series, '1', 1);
        $page = $chapter->pages()->sole();
        $mark = markPages();
        Storage::set('media', FailingWritesDisk::wrap(Storage::disk('media'), dirname($page->image_path).'/marked/'));
        $this->mock(ExceptionHandler::class)->shouldReceive('report')->once()->with(Mockery::type(RuntimeException::class));

        app(ChapterPageService::class)->replace($chapter, $page, wmPage('replacement.jpg'), $this->admin);

        expect($page->fresh()->image_path)->not->toBe($page->image_path);
        wmExpectFiles(1, null);

        // An existing page stays as it is, and whoever asked is told.
        expect(fn () => app(PageMarker::class)->apply($page, $mark))->toThrow(RuntimeException::class, 'could not be stored');
        wmExpectFiles(1, null);
    });

    test('is refused for what the original is', function (Closure $original, string $reason) {
        expect(fn () => app(PageStamper::class)->stamp($original(), markPages()))->toThrow(ImageProcessingException::class, $reason);
    })->with([
        'animated' => [fn () => AnimatedPng::bytes(), 'Animated'],
        'over the decode limit' => [function () {
            config(['koma.images.decode_max_pixels' => 100 * 100]);

            return wmImage(101, 100, '#ffffff');
        }, 'too large'],
        'longer than WebP allows' => [fn () => wmImage(2, 16384, '#ffffff'), '16,383'],
        'not an image' => [fn () => 'text', 'Only decoded'],
        'empty' => [fn () => '', 'could not be read'],
    ]);

    test('is refused when its rotation cannot be read', function () {
        $rotated = imageTestJpegWithOrientation(wmImage(40, 60, '#ffffff', 'jpeg'), 6);

        expect(fn () => (new PageStamper(null, false))->stamp($rotated, markPages()))->toThrow(ImageProcessingException::class, 'sideways')
            ->and((new PageStamper(null, false))->stamp(wmImage(40, 60, '#ffffff', 'jpeg'), markPages())->width)->toBe(40);
    });
});

test('a log that cannot be written costs no upload either', function () {
    $mark = markPages();
    $this->mock(ExceptionHandler::class)->shouldReceive('report')->andThrow(new RuntimeException('The disk is full.'));
    Log::shouldReceive('warning')->andThrow(new RuntimeException('The disk is full.'));
    $new = fn () => app(PageMarker::class)->newPages([['pages/1/1/001.webp', 5, fn () => wmImage(9, 9, '#ffffff')]], $mark);
    $unmarked = [['image_path' => 'pages/1/1/001.webp', 'file_size' => 5]];

    app()->instance(PageStamper::class, new PageStamper(false));
    expect($new())->toBe($unmarked);

    app()->forgetInstance(PageStamper::class);
    Storage::set('media', FailingWritesDisk::wrap(Storage::disk('media'), 'pages/'));
    expect($new())->toBe($unmarked);
});

test('a marked page that is replaced after the watermark was turned off keeps nothing of it', function () {
    markPages();
    $chapter = wmUpload($this->admin, $this->series, '1', 2);
    app(Settings::class)->set(Watermark::KIND, 'off');

    foreach ($chapter->pages()->get() as $page) {
        app(ChapterPageService::class)->replace($chapter, $page, wmPage('replacement.jpg'), $this->admin);
    }

    wmExpectFiles(2, null);
});

test('settings that cannot be read stop a replacement before it stores anything', function () {
    $chapter = wmUpload($this->admin, $this->series, '1', 1);
    $before = wmFiles();
    app()->instance(Settings::class, new class extends Settings
    {
        public function all(): array
        {
            throw new RuntimeException('The cache went away.');
        }
    });

    expect(fn () => app(ChapterPageService::class)->replace($chapter, $chapter->pages()->sole(), wmPage('replacement.jpg'), $this->admin))
        ->toThrow(RuntimeException::class, 'The cache went away.')
        ->and(wmFiles())->toBe($before);
});

test('chapters are locked before their pages, as an edit locks them', function (Closure $do) {
    wmUpload($this->admin, $this->series, '1', 1);
    $archive = $this->work.'/locks.koma.zip';
    app(SeriesArchiveExporter::class)->export($this->series->fresh(), $archive);
    $locks = [];
    DB::listen(function ($query) use (&$locks): void {
        if (preg_match('/ from `(chapters|pages)` .* for update/', $query->sql, $match) === 1) {
            $locks[] = $match[1];
        }
    });

    $do->call($this, $archive);

    expect($locks)->toBe(['chapters', 'pages']);
})->with([
    'deleting a series' => [fn (string $archive) => app(SeriesDeletionService::class)->delete($this->series)],
    'an import that replaces one' => [fn (string $archive) => app(SeriesArchiveImporter::class)
        ->import($archive, ArchiveImportPolicy::REPLACE, $this->series->id, true)],
])->skip(fn () => DB::getDriverName() === 'sqlite', 'SQLite locks no rows; runs on MariaDB');

describe('when there is no time left', function () {
    beforeEach(function () {
        markPages();
        $this->time = new class extends MarkingTime
        {
            public float $seconds = -1;

            public function deadline(): float
            {
                return microtime(true) + $this->seconds;
            }
        };
        app()->instance(MarkingTime::class, $this->time);
        Log::spy();
    });

    test('an upload and a replacement are kept without a mark', function () {
        $chapter = wmUpload($this->admin, $this->series, '1', 3);
        wmExpectFiles(3, null);
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $context === ['pages' => 3]);

        app(ChapterPageService::class)->replace($chapter, $chapter->pages()->first(), wmPage('replacement.jpg'), $this->admin);
        wmExpectFiles(3, null);
    });

    test('the pages marked until then keep their mark', function () {
        $this->time->seconds = 0.4;
        app()->instance(PageStamper::class, new StampThen(fn () => usleep(500000)));

        wmUpload($this->admin, $this->series, '1', 3);

        expect(Page::query()->orderBy('sort_order')->get()->map(fn (Page $page) => $page->mark !== null)->all())->toBe([true, false, false])
            ->and(wmFiles())->toBe(Page::query()->get()->flatMap->files()->sort()->values()->all());
        Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $context === ['pages' => 2]);
    });

    test('a batch has stored every original before it adds a mark', function () {
        $this->time->seconds = 60;
        $stored = null;
        app()->instance(PageStamper::class, new StampThen(function () use (&$stored) {
            $stored = count(wmFiles());
        }));
        $token = ApiToken::issue($this->admin, 'Watermark')['plain_text_token'];

        $this->withToken($token)->post(route('api.v1.series.chapters.bulk', $this->series), ['chapters' => [
            ['number' => '1', 'pages' => [wmPage(), wmPage('two.jpg')]],
            ['number' => '2', 'pages' => [wmPage()]],
        ]], ['Accept' => 'application/json'])->assertSuccessful();

        expect($stored)->toBe(3);
        wmExpectFiles(3, app(Watermark::class)->mark());
    });
});

test('a web request stops well before PHP or a proxy would end it, and a worker does not', function () {
    // As public/index.php sets it, for a request that began a while ago.
    defined('LARAVEL_START') || define('LARAVEL_START', microtime(true) - 10);
    $limit = ini_get('max_execution_time');
    $after = function (string $seconds): float {
        ini_set('max_execution_time', $seconds);

        return round(app(MarkingTime::class)->deadline() - LARAVEL_START, 1);
    };

    try {
        expect($after('300'))->toBe(INF);
        (fn () => $this->isRunningInConsole = false)->call(app());
        expect($after('30'))->toBe(22.5)
            ->and($after('600'))->toBe(45.0)
            ->and($after('0'))->toBe(45.0);
    } finally {
        ini_set('max_execution_time', $limit);
    }
});

test('an import that runs long keeps its last pages without a mark', function () {
    wmUpload($this->admin, $this->series, '1', 3);
    $archive = $this->work.'/long.koma.zip';
    app(SeriesArchiveExporter::class)->export($this->series->fresh(), $archive);
    app(SeriesDeletionService::class)->delete($this->series->fresh());
    markPages();
    Log::spy();

    // The time goes to checking the archive, before the first mark.
    app(HurriedImporter::class)->import($archive, progress: fn (int $percent) => $percent === 5 ? usleep(1_100_000) : null);

    wmExpectFiles(3, null);
    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context) => $context === ['pages' => 3]);
});

describe('the drawing', function () {
    test('puts the mark where it is asked, at its size and opacity', function (string $position, int $x, int $y) {
        $page = wmImage(1000, 1500, '#ffffff');
        $mark = markPages('#000000', [Watermark::POSITION => $position, Watermark::SIZE => 20, Watermark::OPACITY => 60]);

        $stamped = app(PageStamper::class)->stamp($page, $mark);
        $image = imagecreatefromstring($stamped->bytes);
        $dark = [];
        for ($row = 0; $row < 1500; $row += 1) {
            for ($column = 0; $column < 1000; $column += 1) {
                if ((imagecolorat($image, $column, $row) & 0xFF) < 180) {
                    $dark[0] = min($dark[0] ?? $column, $column);
                    $dark[1] = min($dark[1] ?? $row, $row);
                    $dark[2] = max($dark[2] ?? $column, $column);
                    $dark[3] = max($dark[3] ?? $row, $row);
                }
            }
        }

        expect([$stamped->width, $stamped->height, $stamped->extension, $stamped->mimeType])->toBe([1000, 1500, 'webp', 'image/webp'])
            // The logo is 3:1, so 200 by 67.
            ->and(abs($dark[0] - $x))->toBeLessThanOrEqual(1)
            ->and(abs($dark[1] - $y))->toBeLessThanOrEqual(1)
            ->and(abs($dark[2] - $x - 199))->toBeLessThanOrEqual(1)
            ->and(abs($dark[3] - $y - 66))->toBeLessThanOrEqual(1)
            // Black at 60% on white is 40% of white.
            ->and(abs(wmPixel($stamped->bytes, $x + 100, $y + 33)[0] - 102))->toBeLessThanOrEqual(3);
    })->with([
        ['top-left', 20, 20], ['top-right', 780, 20], ['bottom-left', 20, 1413], ['bottom-right', 780, 1413],
        ['bottom-center', 400, 1413], ['center', 400, 716],
    ]);

    test('keeps a transparent page and a soft logo as they are', function () {
        $page = wmImage(400, 400, '#ffffff', alpha: 127);
        $logo = wmImage(100, 100, '#ff0000', alpha: 64);
        $path = 'watermark/mark-'.md5($logo).'.png';
        Storage::disk('media')->put($path, $logo);

        $stamped = app(PageStamper::class)->stamp($page, Mark::logo($path, 'center', 50, 50));

        expect(wmPixel($stamped->bytes, 5, 5)[3])->toBe(127)
            // Half of a half: a quarter solid.
            ->and(abs(wmPixel($stamped->bytes, 200, 200)[3] - 95))->toBeLessThanOrEqual(2)
            ->and(wmPixel($stamped->bytes, 200, 200)[0])->toBeGreaterThan(240);
    });

    test('keeps the colour that a PNG names as transparent', function () {
        $image = imagecreatetruecolor(300, 300);
        imagefill($image, 0, 0, 0xFFFFFF);
        imagefilledrectangle($image, 0, 0, 100, 100, 0x202020);
        imagecolortransparent($image, 0xFFFFFF);
        ob_start();
        imagepng($image);

        $stamped = app(PageStamper::class)->stamp(ob_get_clean(), markPages());

        expect(wmPixel($stamped->bytes, 200, 50)[3])->toBe(127)
            ->and(wmPixel($stamped->bytes, 50, 50)[3])->toBe(0);
    });

    test('fits a tall logo and a tiny page', function () {
        $logo = wmImage(10, 400, '#000000');
        $path = 'watermark/mark-'.md5($logo).'.png';
        Storage::disk('media')->put($path, $logo);

        foreach ([[300, 200], [1, 1], [3, 900]] as [$width, $height]) {
            $stamped = app(PageStamper::class)->stamp(wmImage($width, $height, '#ffffff'), Mark::logo($path, size: 50));
            expect([$stamped->width, $stamped->height])->toBe([$width, $height]);
        }
    });

    test('shows a sideways JPEG the way a browser shows its original', function () {
        // Red on the left, and stored lying down: upright, the red is on top.
        $image = imagecreatetruecolor(600, 400);
        imagefilledrectangle($image, 0, 0, 300, 400, 0xFF0000);
        imagefilledrectangle($image, 301, 0, 600, 400, 0x0000FF);
        ob_start();
        imagejpeg($image, null, 95);
        $original = imageTestJpegWithOrientation(ob_get_clean(), 6);

        $stamped = app(PageStamper::class)->stamp($original, markPages());

        expect([$stamped->width, $stamped->height])->toBe([400, 600])
            ->and(wmPixel($stamped->bytes, 200, 50)[0])->toBeGreaterThan(200)
            ->and(wmPixel($stamped->bytes, 100, 500)[2])->toBeGreaterThan(200);
    });

    test('writes a text in white with a dark edge', function (string $text) {
        $page = wmImage(1000, 1000, '#808080');
        $stamped = app(PageStamper::class)->stamp($page, Mark::text($text, 'center', 50, 100));
        $image = imagecreatefromstring($stamped->bytes);
        $seen = ['light' => 0, 'dark' => 0, 'outside' => 0];

        for ($y = 0; $y < 1000; $y += 2) {
            for ($x = 0; $x < 1000; $x += 2) {
                $level = imagecolorat($image, $x, $y) & 0xFF;
                $kind = $level > 220 ? 'light' : ($level < 40 ? 'dark' : null);
                $kind === null ?: $seen[$kind]++;
                $kind === null || ($x >= 248 && $x <= 752) ?: $seen['outside']++;
            }
        }

        expect($seen['light'])->toBeGreaterThan(200)
            ->and($seen['dark'])->toBeGreaterThan(200)
            ->and($seen['outside'])->toBe(0);
    })->with(['komaengine.com', 'Tom & Jerry &#65;', 'Ünïcode Группа', 'A'])
        ->skip(fn () => ! function_exists('imagettftext'), 'needs FreeType');

    test('the font comes with its licence', function () {
        expect(hash_file('sha256', resource_path('fonts/NotoSans-Bold.ttf')))->toBe('87cb2d84472a7d66da659ee47b6cdb9552326e8c128245231f191b6ac72529d9')
            ->and(file_get_contents(resource_path('fonts/NotoSans-LICENSE.txt')))->toContain('SIL OPEN FONT LICENSE Version 1.1');
    });
});

describe('what a reader gets', function () {
    test('no route gives the original while its page is marked', function () {
        markPages();
        $chapter = wmUpload($this->admin, $this->series, '1', 1);
        $chapter->update(['status' => Chapter::STATUS_PUBLISHED, 'published_at' => now()->subMinute()]);
        $page = $chapter->pages()->sole();
        $original = Storage::disk('media')->get($page->clean_path);
        $marked = Storage::disk('media')->get($page->image_path);
        $editor = User::factory()->create();
        $editor->assignRole('Editor');
        $reader = User::factory()->create();

        foreach ([null, $reader, $editor, $this->admin] as $user) {
            $user === null ? auth()->logout() : $this->actingAs($user);

            expect($this->get($page->url())->assertOk()->streamedContent())->toBe($marked)
                ->and($this->get(route('reader', [$this->series, '1']))->assertOk()->getContent())
                ->not->toContain($page->clean_path)->not->toContain('/marked/');

            foreach (['/storage/media/', '/media/', '/storage/', '/'] as $prefix) {
                foreach ([$page->clean_path, $page->image_path, app(Watermark::class)->mark()->content] as $path) {
                    $response = $this->get($prefix.$path);
                    expect($response->status())->toBeGreaterThanOrEqual(400);
                }
            }
        }

        expect($original)->not->toBe($marked);
    });

    test('a CDN address changes with the mark, and is new again for the original', function () {
        config(['filesystems.media_cdn_url' => 'https://cdn.koma.test', 'filesystems.media_cdn_from_environment' => false]);
        $chapter = wmUpload($this->admin, $this->series, '1', 1);
        $chapter->update(['status' => Chapter::STATUS_PUBLISHED, 'published_at' => now()->subMinute()]);
        $url = function (): ?string {
            app()->forgetInstance(MediaUrls::class);

            return app(MediaUrls::class)->page(Page::query()->with('chapter.series')->sole());
        };
        $marker = app(PageMarker::class);
        $plain = $url();

        $this->travel(5)->minutes();
        $marker->apply(Page::query()->sole(), markPages());
        $red = $url();
        $this->travel(5)->minutes();
        $marker->apply(Page::query()->sole(), markPages('#20a020'));
        $green = $url();
        $this->travel(5)->minutes();
        $marker->remove(Page::query()->sole());

        // While it was marked, a reader with the page still open could have put
        // the marked copy on the CDN under the first address.
        expect($plain)->toStartWith('https://cdn.koma.test/')
            ->and(array_unique([$plain, $red, $green, $url()]))->toHaveCount(4);
    });
});

describe('two things at once', function () {
    beforeEach(function () {
        $this->chapter = wmUpload($this->admin, $this->series, '1', 2);
        $this->page = $this->chapter->pages()->first();
        $this->mark = markPages();
    });

    test('a page changed while its mark is drawn is left as it became', function (Closure $meanwhile, Closure $expect) {
        app()->instance(PageStamper::class, new StampThen(fn () => $meanwhile->call($this)));

        expect(app(PageMarker::class)->apply($this->page, $this->mark)->outcome)->toBe(MarkOutcome::Superseded)
            ->and(wmFiles())->toBe(Page::query()->get()->flatMap->files()->sort()->values()->all());
        $expect->call($this);
    })->with([
        'marked by another worker' => [
            fn () => app(PageMarker::class)->apply($this->page, $this->mark),
            fn () => expect($this->page->fresh()->mark)->toBe($this->mark->fingerprint()),
        ],
        'replaced' => [
            function () {
                app(Settings::class)->set(Watermark::KIND, 'off');
                app(ChapterPageService::class)->replace($this->chapter, $this->page, wmPage('replacement.jpg'), $this->admin);
            },
            fn () => expect($this->page->fresh()->clean_path)->toBeNull()
                ->and($this->page->fresh()->image_path)->not->toBe($this->page->image_path),
        ],
        'deleted' => [
            fn () => app(ChapterPageService::class)->delete($this->chapter, $this->page, $this->admin),
            fn () => expect($this->page->fresh())->toBeNull(),
        ],
        'deleted with its chapter' => [
            fn () => app(ChapterDeletionService::class)->delete($this->chapter),
            fn () => expect(wmFiles())->toBe([]),
        ],
    ]);

    test('a page is unmarked while a new mark is drawn', function () {
        app(PageMarker::class)->apply($this->page, $this->mark);
        app()->instance(PageStamper::class, new StampThen(fn () => app(PageMarker::class)->remove($this->page)));

        expect(app(PageMarker::class)->apply($this->page, markPages('#20a020'))->outcome)->toBe(MarkOutcome::Superseded);
        wmExpectFiles(2, null);
    });

    test('a stale page is read again, never written back', function () {
        $stale = $this->page->fresh();
        app(PageMarker::class)->apply($this->page, $this->mark);
        $green = markPages('#20a020');

        expect(app(PageMarker::class)->apply($stale, $green)->outcome)->toBe(MarkOutcome::Marked)
            ->and($stale->fresh()->clean_path)->toBe($this->page->image_path)
            ->and($stale->fresh()->clean_size)->toBe($this->page->file_size);
    });

    test('a failure at commit keeps both the old and the new file', function () {
        app(PageMarker::class)->apply($this->page, $this->mark);
        $before = wmFiles();
        $green = markPages('#20a020');
        // Every row is written, then the connection is lost: the server may or
        // may not have saved it, so either file may be the one in use.
        DB::partialMock()->shouldReceive('transaction')->once()->andReturnUsing(function (Closure $callback): never {
            $callback();

            throw new RuntimeException('connection lost during commit');
        });
        DB::shouldReceive('afterCommit')->once();

        expect(fn () => app(PageMarker::class)->apply($this->page, $green))->toThrow(RuntimeException::class, 'connection lost')
            ->and(array_diff($before, wmFiles()))->toBe([])
            ->and(wmFiles())->toHaveCount(count($before) + 1);
    });

    test('a failure before that removes the new file', function () {
        $before = wmFiles();
        DB::partialMock()->shouldReceive('transaction')->once()->andThrow(new RuntimeException('no connection'));

        expect(fn () => app(PageMarker::class)->apply($this->page, $this->mark))->toThrow(RuntimeException::class, 'no connection')
            ->and(wmFiles())->toBe($before);
    });

    test('an outer transaction that rolls back loses no file', function () {
        app(PageMarker::class)->apply($this->page, $this->mark);
        $before = $this->page->fresh();

        try {
            DB::transaction(function () {
                app(PageMarker::class)->remove($this->page);

                throw new RuntimeException('Something after it failed.');
            });
        } catch (RuntimeException) {
        }

        expect($this->page->fresh()->toArray())->toBe($before->toArray())
            ->and(Storage::disk('media')->exists($before->image_path))->toBeTrue()
            ->and(Storage::disk('media')->exists($before->clean_path))->toBeTrue();
    });
});

test('nothing outside a marked folder is ever deleted, whatever the row says', function () {
    wmUpload($this->admin, $this->series, '1', 2);
    [$page, $other] = Page::query()->orderBy('id')->get();
    $this->mock(ExceptionHandler::class)->shouldReceive('report')->once()->with(Mockery::type(LogicException::class));
    // A row that names another page's original as its marked copy.
    $page->forceFill(['clean_path' => $page->image_path, 'clean_size' => $page->file_size, 'mark' => 'x', 'image_path' => $other->image_path])->save();

    expect(app(PageMarker::class)->remove($page)->outcome)->toBe(MarkOutcome::Removed)
        ->and(Storage::disk('media')->exists($other->image_path))->toBeTrue();
});

test('a page whose original is missing keeps the image it has', function () {
    $mark = markPages();
    wmUpload($this->admin, $this->series, '1', 1);
    $page = Page::query()->sole();
    Storage::disk('media')->delete($page->clean_path);

    foreach ([fn () => app(PageMarker::class)->remove($page), fn () => app(PageMarker::class)->apply($page, markPages('#20a020'))] as $change) {
        $result = $change();
        expect($result->outcome)->toBe(MarkOutcome::Skipped)->and($result->reason)->toContain('missing');
    }

    expect($page->fresh()->toArray())->toBe($page->toArray())
        ->and(Storage::disk('media')->exists($page->image_path))->toBeTrue();
});

test('nothing is marked or unmarked while media changes are paused', function () {
    $mark = markPages();
    $chapter = wmUpload($this->admin, $this->series, '1', 1);
    $page = $chapter->pages()->sole();
    $files = wmFiles();
    MediaMigrationState::begin([
        'direction' => 'bucket', 'managed_by' => 'environment', 'source' => ['driver' => 'local'], 'target' => ['driver' => 's3'],
    ])->set(['phase' => 'delta', 'frozen_at' => time()])->save();

    expect(fn () => app(PageMarker::class)->apply($page, markPages('#20a020')))->toThrow(MediaWritesFrozen::class)
        ->and(fn () => app(PageMarker::class)->remove($page))->toThrow(MediaWritesFrozen::class)
        ->and(wmFiles())->toBe($files);

    // Begun between storing an original and marking it: the page stays, unmarked.
    $new = app(PageMarker::class)->newPages([['pages/1/1/009.webp', 5, fn () => wmImage(9, 9, '#ffffff')]], $mark);
    expect($new)->toBe([['image_path' => 'pages/1/1/009.webp', 'file_size' => 5]])
        ->and(wmFiles())->toBe($files);
});

test('backups and moves count both files, also before the columns exist', function () {
    $logo = markPages()->content;
    wmUpload($this->admin, $this->series, '1', 2);
    $paths = fn () => collect(ReferencedMedia::paths(DB::connection()))->sort()->values()->all();

    expect($paths())->toBe([...wmFiles(), $logo]);

    $marked = Page::query()->pluck('image_path')->sort()->values()->all();
    Schema::table('pages', fn ($table) => $table->dropColumn(['clean_path', 'clean_size', 'mark']));
    expect($paths())->toBe([...$marked, $logo]);
});

test('with no watermark set, nothing needs the new columns', function () {
    $chapter = wmUpload($this->admin, $this->series, '1', 2);
    $archive = $this->work.'/plain.koma.zip';
    app(SeriesArchiveExporter::class)->export($this->series->fresh(), $archive);
    Schema::table('pages', fn ($table) => $table->dropColumn(['clean_path', 'clean_size', 'mark']));

    app(ChapterPageService::class)->replace($chapter, $chapter->pages()->first(), wmPage('replacement.jpg'), $this->admin);
    wmUpload($this->admin, $this->series, '2', 1);
    app(SeriesArchiveImporter::class)->import($archive, ArchiveImportPolicy::REPLACE, $this->series->id, true);

    expect(wmFiles())->toBe(Page::query()->pluck('image_path')->sort()->values()->all())->toHaveCount(2);
});

test('rolling the columns back shows the originals again', function () {
    markPages();
    wmUpload($this->admin, $this->series, '1', 2);
    $originals = Page::query()->orderBy('id')->get(['clean_path', 'clean_size'])->map(fn ($page) => [$page->clean_path, $page->clean_size])->all();
    $migration = require database_path('migrations/2026_12_30_000100_add_watermark_columns_to_pages_table.php');

    $migration->down();

    expect(Schema::hasColumn('pages', 'mark'))->toBeFalse()
        ->and(DB::table('pages')->orderBy('id')->get()->map(fn ($page) => [$page->image_path, $page->file_size])->all())->toBe($originals);
    $migration->up();
});
