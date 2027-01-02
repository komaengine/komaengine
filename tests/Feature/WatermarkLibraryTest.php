<?php

use App\Archives\SeriesArchiveExporter;
use App\Archives\SeriesArchiveImporter;
use App\Engine\Settings\Settings;
use App\Engine\Updates\CoreUpdateEligibility;
use App\Engine\Updates\UpdateState;
use App\Jobs\ApplyWatermark;
use App\Jobs\MarkLatePages;
use App\Jobs\MigrateMediaStorage;
use App\Livewire\Admin\WatermarkLibrary;
use App\Media\Migration\MediaMigrationFailed;
use App\Media\Migration\MediaMigrationState;
use App\Media\Migration\MediaMigrator;
use App\Media\Watermark\LibraryMarker;
use App\Media\Watermark\Mark;
use App\Media\Watermark\MarkingTime;
use App\Media\Watermark\PageMarker;
use App\Media\Watermark\PageStamper;
use App\Media\Watermark\RunRefused;
use App\Media\Watermark\StrayCopies;
use App\Media\Watermark\Watermark;
use App\Media\Watermark\WatermarkRun;
use App\Models\Chapter;
use App\Models\Page;
use App\Models\Series;
use App\Models\SeriesArchiveImport;
use App\Models\User;
use App\Publishing\ChapterDeletionService;
use App\Publishing\ChapterPageService;
use App\Publishing\ChapterUploadService;
use App\Publishing\SeriesDeletionService;
use App\Recovery\SiteBackupCreator;
use App\Recovery\SiteBackupException;
use App\Support\Facades\Hook;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\Buckets;
use Tests\Support\FailingWritesDisk;
use Tests\Support\StampThen;

uses(RefreshDatabase::class);

// The pages already on the site (W3): one run marks them, updates an older
// mark, or removes every mark, in batches that can stop at any page.

beforeEach(function () {
    Storage::fake('media');
    Cache::flush();
    config(['koma.watermark.grace_seconds' => 0, 'queue.default' => 'database']);
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->set('installed_at', now()->toIso8601String());
    $this->admin = User::factory()->create();
    $this->admin->assignRole('Administrator');
    $this->series = Series::create(['title' => 'Harbor Lights', 'status' => 'ongoing', 'is_public' => true, 'content_rating' => 'safe']);
});

/** Chapters of small pages, no two alike. */
function libraryPages(int $pages, int $number = 1): Chapter
{
    $chapter = Chapter::create(['series_id' => test()->series->id, 'number' => $number, 'language' => 'en', 'status' => 'published', 'published_at' => now()->subDay()]);

    foreach (range(1, $pages) as $order) {
        $image = imagecreatetruecolor(120, 160);
        imagefill($image, 0, 0, $number * 65536 + $order * 256 + 200);
        ob_start();
        imagepng($image);
        $bytes = ob_get_clean();
        $path = "pages/{$chapter->series_id}/{$chapter->id}/{$order}.png";
        Storage::disk('media')->put($path, $bytes);
        Page::create(['chapter_id' => $chapter->id, 'sort_order' => $order, 'image_path' => $path, 'width' => 120, 'height' => 160, 'file_size' => strlen($bytes)]);
    }

    return $chapter;
}

function watermarkText(string $text = 'Scans'): Mark
{
    app(Settings::class)->setMany([Watermark::KIND => Mark::TEXT, Watermark::TEXT => $text]);

    return app(Watermark::class)->mark();
}

/** @return array<string, string> the originals' hashes, whether marked or not */
function originals(): array
{
    return Page::query()->orderBy('id')->get()->mapWithKeys(fn (Page $page) => [
        $page->originalPath() => hash('sha256', (string) Storage::disk('media')->get($page->originalPath())),
    ])->all();
}

/** Every page carries this mark, or none, and the disk holds exactly the files they name. */
function expectLibrary(?Mark $mark, array $originals): void
{
    $pages = Page::query()->get();

    expect($pages->pluck('mark')->unique()->values()->all())->toBe([$mark?->fingerprint()])
        ->and(originals())->toBe($originals)
        ->and(collect(Storage::disk('media')->allFiles('pages'))->sort()->values()->all())
        ->toBe($pages->flatMap(fn (Page $page) => $page->files())->sort()->values()->all());
}

/** A worker that takes one page, then leaves, as a batch at its time limit does. */
function onePage(WatermarkRun $run): bool
{
    app()->bind(PageStamper::class, fn () => new class extends PageStamper {});
    $done = (int) WatermarkRun::current()->get('changed');
    $marker = app(LibraryMarker::class);

    do {
        $more = $marker->work((string) $run->get('token'), microtime(true) + 0.001);
    } while ($more && (int) WatermarkRun::current()->get('changed') === $done);

    return $more;
}

function runToEnd(WatermarkRun $run): void
{
    expect(app(LibraryMarker::class)->work((string) $run->get('token'), INF))->toBeFalse();
}

/** Uploads have no time left to add the mark. */
function noTimeToMark(): void
{
    app()->instance(MarkingTime::class, new class extends MarkingTime
    {
        public function deadline(): float
        {
            return 0.0;
        }
    });
}

function runStatus(): ?string
{
    return app(LibraryMarker::class)->status()['status'] ?? null;
}

function libraryPanel(?User $user = null)
{
    return Livewire::actingAs($user ?? test()->admin)->test(WatermarkLibrary::class);
}

function libraryFlow(): void
{
    libraryPages(3);
    libraryPages(2, 2);
    $originals = originals();

    $first = watermarkText();
    runToEnd(app(LibraryMarker::class)->start('apply'));
    expectLibrary($first, $originals);

    // A changed mark replaces the earlier one, drawn on the original again.
    $second = watermarkText('Other');
    runToEnd(app(LibraryMarker::class)->start('apply'));
    expectLibrary($second, $originals);

    runToEnd(app(LibraryMarker::class)->start('remove'));
    expectLibrary(null, $originals);
    expect(app(LibraryMarker::class)->status())->toMatchArray(['status' => 'done', 'action' => 'remove', 'total' => 5, 'changed' => 5, 'skipped' => 0, 'left' => 0]);
}

test('a run marks every page, updates an older mark, and removes them all', fn () => libraryFlow());

test('a run does the same in a bucket', function () {
    Storage::set('media', Buckets::disk());
    libraryFlow();
})->group('s3');

describe('stopping and going on', function () {
    test('a batch stops at its time, and the next goes on from there', function () {
        libraryPages(4);
        $originals = originals();
        $mark = watermarkText();
        $run = app(LibraryMarker::class)->start('apply');

        expect(onePage($run))->toBeTrue()
            ->and(Page::query()->whereNotNull('mark')->count())->toBe(1)
            ->and(app(LibraryMarker::class)->status())->toMatchArray(['status' => 'running', 'total' => 4, 'left' => 3, 'changed' => 1]);

        runToEnd($run);
        expectLibrary($mark, $originals);
        expect(app(LibraryMarker::class)->status())->toMatchArray(['status' => 'done', 'changed' => 4]);
    });

    test('a worker killed at a page leaves nothing behind once the run is finished', function () {
        libraryPages(3);
        $originals = originals();
        $mark = watermarkText();
        $run = app(LibraryMarker::class)->start('apply');
        onePage($run);

        // Killed after the copy was written and before the page was saved.
        $second = Page::query()->orderBy('id')->skip(1)->first();
        $stray = dirname($second->image_path).'/marked/2-abcdefghijkl.webp';
        Storage::disk('media')->put($stray, 'half a page');
        $run->change(fn (array $values) => ['at' => $second->id, 'seen_at' => time() - 600, 'queued_at' => time() - 900] + $values);
        expect(runStatus())->toBe('stalled');

        $resumed = app(LibraryMarker::class)->resume();
        // The dead worker's batch comes back an hour later, and has nothing to do.
        expect(app(LibraryMarker::class)->work((string) $run->get('token'), INF))->toBeFalse()
            ->and(Page::query()->whereNotNull('mark')->count())->toBe(1);

        runToEnd($resumed);
        Storage::disk('media')->assertMissing($stray);
        expectLibrary($mark, $originals);
        expect(WatermarkRun::current()->get('skipped'))->toBe(0);
    });

    test('a page that kills the worker twice is passed over', function () {
        libraryPages(3);
        watermarkText();
        $run = app(LibraryMarker::class)->start('apply');
        $deadly = Page::query()->orderBy('id')->skip(1)->first();
        DB::listen(function ($query) use ($deadly) {
            if (str_starts_with($query->sql, 'update "settings"') && str_contains((string) $query->bindings[0], '"at":'.$deadly->id.',')) {
                throw new RuntimeException('Killed.');
            }
        });

        foreach ([1, 2] as $time) {
            expect(fn () => app(LibraryMarker::class)->work((string) $run->get('token'), INF))->toThrow(RuntimeException::class, 'Killed.');
            expect(WatermarkRun::current()->get('at'))->toBe($deadly->id);
        }
        runToEnd($run);

        expect($deadly->fresh()->mark)->toBeNull()
            ->and(WatermarkRun::current()->get('list'))->toBe([['page' => $deadly->id, 'reason' => 'The server stopped twice at this page.']])
            ->and(app(LibraryMarker::class)->status())->toMatchArray(['status' => 'done', 'changed' => 2, 'skipped' => 1]);
    });

    test('a stop at one page is not held against another', function () {
        libraryPages(3);
        $mark = watermarkText();
        $run = app(LibraryMarker::class)->start('apply');
        $kill = fn (Page $page) => WatermarkRun::current()->change(fn (array $values) => ['at' => $page->id] + $values);
        [$first, $second, $third] = Page::query()->orderBy('id')->get()->all();

        // Stopped at the first, which then works.
        $kill($first);
        onePage($run);
        expect($first->fresh()->mark)->toBe($mark->fingerprint())->and(WatermarkRun::current()->get('died'))->toBe(0);

        // Stopped once at the second, then after it was saved and before it was counted.
        $kill($second);
        app(PageMarker::class)->apply($second, $mark);
        $kill($second);
        app(LibraryMarker::class)->work((string) $run->get('token'), 0.0);
        expect(WatermarkRun::current()->get('died'))->toBe(0);

        runToEnd($run);
        expect(app(LibraryMarker::class)->status())->toMatchArray(['status' => 'done', 'changed' => 3, 'skipped' => 0]);
    });

    test('a batch does at least one page, however long it took to begin', function () {
        libraryPages(2);
        watermarkText();
        $run = app(LibraryMarker::class)->start('apply');

        expect(app(LibraryMarker::class)->work((string) $run->get('token'), 0.0))->toBeTrue()
            ->and(WatermarkRun::current()->get('changed'))->toBe(1);
    });

    test('of two that start at once, the later one is refused', function () {
        libraryPages(1);
        watermarkText();
        $values = ['action' => 'apply', 'token' => 'a', 'queued_at' => time(), 'mark' => 'x', 'total' => 1, 'last_id' => 1];
        $first = WatermarkRun::begin($values);

        expect(fn () => WatermarkRun::begin(['action' => 'remove'] + $values))->toThrow(RunRefused::class, 'It is running already.')
            ->and(WatermarkRun::current()->get('id'))->toBe($first->get('id'));
        // One that nobody works on any more does not stand in the way.
        $first->change(fn (array $values) => ['queued_at' => time() - 600] + $values);
        expect(WatermarkRun::begin(['action' => 'remove'] + $values)->get('action'))->toBe('remove');
    });

    test('pause and cancel take effect after the page at hand, and are never lost', function (string $action, string $status) {
        libraryPages(3);
        watermarkText();
        $run = app(LibraryMarker::class)->start('apply');
        $during = null;
        app()->instance(PageStamper::class, new StampThen(function () use ($action, &$during) {
            app(LibraryMarker::class)->{$action}();
            $during = app(LibraryMarker::class)->status();
        }));

        // The panel looks again until the page at hand is counted.
        expect(app(LibraryMarker::class)->work((string) $run->get('token'), INF))->toBeFalse()
            ->and($during)->toMatchArray(['status' => $status, 'changed' => 0, 'finishing_page' => true])
            ->and(app(LibraryMarker::class)->status())->toMatchArray(['status' => $status, 'changed' => 1, 'finishing_page' => false])
            ->and(Page::query()->whereNotNull('mark')->count())->toBe(1)
            ->and(WatermarkRun::current()->get('at'))->toBeNull();
    })->with([['pause', 'paused'], ['cancel', 'cancelled']]);

    test('a paused run goes on, and a cancelled one does not', function () {
        libraryPages(2);
        $mark = watermarkText();
        app(LibraryMarker::class)->start('apply');
        app(LibraryMarker::class)->pause();
        runToEnd(app(LibraryMarker::class)->resume());
        expect(Page::query()->where('mark', $mark->fingerprint())->count())->toBe(2);

        app(LibraryMarker::class)->start('remove');
        app(LibraryMarker::class)->cancel();
        expect(fn () => app(LibraryMarker::class)->resume())->toThrow(RunRefused::class, 'There is nothing to resume.');
    });

    test('a page finished while another batch takes over still counts', function () {
        libraryPages(3);
        watermarkText();
        $run = app(LibraryMarker::class)->start('apply');
        $next = null;
        $takeOver = function () use (&$next) {
            $next = app(LibraryMarker::class)->resume();
        };
        app()->instance(PageStamper::class, new StampThen($takeOver));

        expect(app(LibraryMarker::class)->work((string) $run->get('token'), INF))->toBeFalse()
            ->and(WatermarkRun::current()->get('changed'))->toBe(1)->and(WatermarkRun::current()->runs((string) $next->get('token')))->toBeTrue();
        // Taken over once more at the next page: neither of them stopped the server.
        app()->instance(PageStamper::class, new StampThen($takeOver));
        app(LibraryMarker::class)->work((string) $next->get('token'), INF);
        runToEnd($next);
        expect(app(LibraryMarker::class)->status())->toMatchArray(['status' => 'done', 'changed' => 3, 'skipped' => 0]);
    });

    test('a pause at the last page finds nothing to pause', function () {
        libraryPages(1);
        watermarkText();
        $run = app(LibraryMarker::class)->start('apply');
        app()->instance(PageStamper::class, new StampThen(fn () => app(LibraryMarker::class)->pause()));
        runToEnd($run);
        expect(runStatus())->toBe('done');
    });

    test('only one batch works at a time', function () {
        libraryPages(1);
        watermarkText();
        $run = app(LibraryMarker::class)->start('apply');
        $lock = fopen(storage_path('app/watermark.lock'), 'c');
        flock($lock, LOCK_EX);

        try {
            app(LibraryMarker::class)->work((string) $run->get('token'), INF);
            $this->fail('A second batch ran.');
        } catch (RunRefused $refused) {
            expect($refused->busy)->toBeTrue();
        } finally {
            fclose($lock);
        }

        expect(Page::query()->whereNotNull('mark')->count())->toBe(0);
    });

    test('progress saved by a batch does not undo what somebody else changed', function () {
        libraryPages(1);
        watermarkText();
        $run = app(LibraryMarker::class)->start('apply');
        $asked = 0;

        $saved = $run->change(function (array $values) use (&$asked) {
            if (++$asked === 1) {
                app(LibraryMarker::class)->pause();
            }

            return ['cursor' => 7] + $values;
        });

        expect($asked)->toBe(2)->and($saved->get('status'))->toBe('paused')->and($saved->get('cursor'))->toBe(7);
    });
});

describe('what changes while it runs', function () {
    test('a changed watermark starts it again with the new one', function () {
        libraryPages(3);
        $originals = originals();
        watermarkText();
        $run = app(LibraryMarker::class)->start('apply');
        onePage($run);
        $new = watermarkText('New');

        while (app(LibraryMarker::class)->work((string) $run->get('token'), INF));

        expectLibrary($new, $originals);
        expect(app(LibraryMarker::class)->status())->toMatchArray(['status' => 'done', 'total' => 3, 'changed' => 3]);
    });

    test('a change in the middle of a batch is noticed at the next page', function () {
        libraryPages(3);
        watermarkText();
        $run = app(LibraryMarker::class)->start('apply');
        app()->instance(PageStamper::class, new StampThen(fn () => watermarkText('New')));

        expect(app(LibraryMarker::class)->work((string) $run->get('token'), INF))->toBeTrue()
            ->and(Page::query()->whereNotNull('mark')->count())->toBe(1);
        runToEnd($run);
        expect(Page::query()->pluck('mark')->unique()->all())->toBe([app(Watermark::class)->mark()->fingerprint()]);
    });

    test('a watermark turned off ends it, and marked pages stay marked', function () {
        libraryPages(3);
        watermarkText();
        $run = app(LibraryMarker::class)->start('apply');
        onePage($run);
        app(Settings::class)->set(Watermark::KIND, Watermark::OFF);

        expect(app(LibraryMarker::class)->work((string) $run->get('token'), INF))->toBeFalse()
            ->and(app(LibraryMarker::class)->status())->toMatchArray(['status' => 'cancelled', 'changed' => 1])
            ->and(WatermarkRun::current()->get('message'))->toStartWith('The watermark was turned off')
            ->and(Page::query()->whereNotNull('mark')->count())->toBe(1);
    });

    test('a page deleted or replaced at that moment does not stop it', function (Closure $meanwhile, int $left) {
        $chapter = libraryPages(3);
        libraryPages(2, 2);
        $mark = watermarkText();
        $run = app(LibraryMarker::class)->start('apply');
        app()->instance(PageStamper::class, new StampThen(fn () => $meanwhile($chapter)));

        runToEnd($run);

        expect(Page::query()->count())->toBe($left);
        expectLibrary($mark, originals());
        expect(app(LibraryMarker::class)->status())->toMatchArray(['status' => 'done', 'skipped' => 0]);
    })->with([
        'deleted' => [fn (Chapter $chapter) => app(ChapterPageService::class)->delete($chapter, $chapter->pages()->orderBy('id')->first()), 4],
        'replaced' => [fn (Chapter $chapter) => app(ChapterPageService::class)->replace(
            $chapter, $chapter->pages()->orderBy('id')->first(), UploadedFile::fake()->image('new.png', 100, 140)), 5],
        'its chapter deleted' => [fn (Chapter $chapter) => app(ChapterDeletionService::class)->delete($chapter), 2],
    ]);

    test('new pages are not unmarked by a run that removes marks', function () {
        libraryPages(2);
        $mark = watermarkText();
        runToEnd(app(LibraryMarker::class)->start('apply'));
        $run = app(LibraryMarker::class)->start('remove');
        $new = libraryPages(1, 2)->pages()->sole();
        app(PageMarker::class)->apply($new, $mark);

        runToEnd($run);
        expect(Page::query()->whereNotNull('mark')->pluck('id')->all())->toBe([$new->id]);
    });
});

describe('pages and storage that fail', function () {
    test('pages that cannot be marked are listed and do not stop it', function () {
        libraryPages(4);
        $mark = watermarkText();
        [$broken, $gone] = Page::query()->orderBy('id')->limit(2)->get()->all();
        Storage::disk('media')->put($broken->image_path, 'not an image');
        Storage::disk('media')->delete($gone->image_path);

        runToEnd(app(LibraryMarker::class)->start('apply'));

        expect(Page::query()->where('mark', $mark->fingerprint())->count())->toBe(2)
            ->and(app(LibraryMarker::class)->status())->toMatchArray(['status' => 'done', 'changed' => 2, 'skipped' => 2])
            ->and(LibraryMarker::named(WatermarkRun::current()->get('list')))->sequence(
                fn ($entry) => $entry->label->toBe('Harbor Lights, chapter 1, page 1'),
                fn ($entry) => $entry->toMatchArray(['label' => 'Harbor Lights, chapter 1, page 2', 'reason' => "The page's image is missing."]),
            );
    });

    test('storage that refuses writes stops it, and resuming does every page', function () {
        Sleep::fake();
        $broken = libraryPages(2)->pages()->orderBy('id')->first();
        $chapter = libraryPages(4, 2);
        $working = Storage::disk('media');
        $working->put($broken->image_path, 'not an image');
        $mark = watermarkText();
        Storage::set('media', FailingWritesDisk::wrap($working, ["pages/{$chapter->series_id}/{$chapter->id}", 'watermark']));

        runToEnd(app(LibraryMarker::class)->start('apply'));
        // The page that is broken for itself stays in the list, and the others are tried again.
        expect(app(LibraryMarker::class)->status())->toMatchArray(['status' => 'stopped', 'changed' => 1, 'skipped' => 1, 'left' => 4])
            ->and(array_column(WatermarkRun::current()->get('list'), 'page'))->toBe([$broken->id])
            ->and(WatermarkRun::current()->get('message'))->toStartWith('The media storage could not be read or written');

        Storage::set('media', $working);
        runToEnd(app(LibraryMarker::class)->resume());
        expect(app(LibraryMarker::class)->status())->toMatchArray(['status' => 'done', 'changed' => 5, 'skipped' => 1])
            ->and(Page::query()->where('mark', $mark->fingerprint())->count())->toBe(5);
    });

    test('pages that cannot be stored do not keep the others from their turn', function () {
        Sleep::fake();
        $chapter = libraryPages(4);
        libraryPages(2, 2);
        watermarkText();
        $working = Storage::disk('media');
        // One chapter's folder belongs to somebody else, for instance.
        Storage::set('media', FailingWritesDisk::wrap($working, "pages/{$chapter->series_id}/{$chapter->id}"));

        runToEnd(app(LibraryMarker::class)->start('apply'));
        expect(app(LibraryMarker::class)->status())->toMatchArray(['status' => 'done', 'changed' => 2, 'skipped' => 4])
            ->and(LibraryMarker::named(WatermarkRun::current()->get('list'))[0])->toBe(
                ['label' => 'Harbor Lights, chapter 1, page 1', 'reason' => 'Its files could not be read or stored. The log says more.'])
            ->and($working->allFiles('watermark'))->toBe([]);
    });

    test('failures with a good page between them are not the storage', function () {
        Sleep::fake();
        $folder = fn (Chapter $chapter): string => "pages/{$chapter->series_id}/{$chapter->id}";
        $failing = [$folder(libraryPages(2)), 'watermark'];
        libraryPages(1, 2);
        $failing[] = $folder(libraryPages(2, 3));
        watermarkText();
        Storage::set('media', FailingWritesDisk::wrap(Storage::disk('media'), $failing));

        runToEnd(app(LibraryMarker::class)->start('apply'));
        expect(app(LibraryMarker::class)->status())->toMatchArray(['status' => 'done', 'changed' => 1, 'skipped' => 4]);
    });

    test('files that cannot be swept are no reason to call it unfinished', function () {
        libraryPages(1);
        watermarkText();
        $disk = Storage::disk('media');
        Storage::set('media', new class($disk->getDriver(), $disk->getAdapter(), $disk->getConfig()) extends FilesystemAdapter
        {
            public function getDriver()
            {
                throw new RuntimeException('The folder could not be listed.');
            }
        });

        runToEnd(app(LibraryMarker::class)->start('apply'));
        expect(app(LibraryMarker::class)->status())->toMatchArray(['status' => 'done', 'changed' => 1]);
    });

    test('marked copies lost with a restored database come back by removing and adding', function () {
        libraryPages(2);
        $originals = originals();
        $mark = watermarkText();
        runToEnd(app(LibraryMarker::class)->start('apply'));
        Storage::disk('media')->delete(Page::query()->orderBy('id')->first()->image_path);

        runToEnd(app(LibraryMarker::class)->start('remove'));
        expectLibrary(null, $originals);
        runToEnd(app(LibraryMarker::class)->start('apply'));
        expectLibrary($mark, $originals);
    });

    test('a failure that passes is tried again', function () {
        Sleep::fake();
        libraryPages(1);
        $mark = watermarkText();
        app()->instance(PageStamper::class, new StampThen(fn () => throw new RuntimeException('The network blinked.')));

        runToEnd(app(LibraryMarker::class)->start('apply'));
        expect(Page::query()->sole()->mark)->toBe($mark->fingerprint());
    });

    test('it needs the space before it starts, and looks again as it goes', function () {
        libraryPages(3);
        watermarkText();
        app()->singleton(LibraryMarker::class, FullDisk::class);
        $marker = app(LibraryMarker::class);
        $marker->free = LibraryMarker::RESERVE;

        expect(fn () => $marker->start('apply'))->toThrow(RunRefused::class, 'There is not enough free disk space')
            ->and(WatermarkRun::current())->toBeNull();

        $marker->free = LibraryMarker::RESERVE * 2;
        $run = $marker->start('apply');
        app()->forgetInstance(LibraryMarker::class);
        app()->instance(PageStamper::class, new StampThen(function () {
            app(LibraryMarker::class)->free = 1000;
        }));
        app(LibraryMarker::class)->free = LibraryMarker::RESERVE * 2;
        runToEnd($run);

        expect(app(LibraryMarker::class)->status())->toMatchArray(['status' => 'stopped', 'changed' => 1, 'left' => 2])
            ->and(WatermarkRun::current()->get('message'))->toStartWith('There is not enough free disk space');

        // A batch needs the space for all that is left before its first page.
        app(LibraryMarker::class)->free = LibraryMarker::RESERVE * 2;
        $resumed = app(LibraryMarker::class)->resume();
        app(LibraryMarker::class)->free = LibraryMarker::RESERVE;
        runToEnd($resumed);
        expect(app(LibraryMarker::class)->status())->toMatchArray(['status' => 'stopped', 'changed' => 1]);

        // Taking marks off needs none.
        app(LibraryMarker::class)->free = 1000;
        runToEnd(app(LibraryMarker::class)->start('remove'));
        expect(Page::query()->whereNotNull('mark')->count())->toBe(0);
    });

    test('a logo that is gone stops it before every page is listed', function () {
        libraryPages(5);
        $path = 'watermark/mark-'.str_repeat('a', 32).'.png';
        app(Settings::class)->setMany([Watermark::KIND => Mark::LOGO, Watermark::LOGO => ['path' => $path]]);

        expect(fn () => app(LibraryMarker::class)->start('apply'))->toThrow(RunRefused::class, 'The watermark logo cannot be read.');
    });
});

/** A disk with as much room as a test says. */
class FullDisk extends LibraryMarker
{
    public int $free = 0;

    protected function freeBytes(): ?int
    {
        return $this->free;
    }
}

describe('files no page shows', function () {
    test('stray copies are swept, and everything else stays', function () {
        $chapter = libraryPages(1);
        $folder = "pages/{$chapter->series_id}/{$chapter->id}";
        $disk = Storage::disk('media');
        $stray = "{$folder}/marked/1-aaaaaaaaaaaa.webp";
        $abandoned = "{$folder}/marked/lost-bbbbbbbbbbbb.webp";
        $kept = [
            "{$folder}/marked/uploading-cccccccccccc.webp",   // its page is not saved yet
            "{$folder}/marked/notes.txt",
            "{$folder}/1-dddddddddddd.webp",                  // not in a marked folder
        ];
        foreach ([$stray, $abandoned, ...$kept] as $path) {
            $disk->put($path, 'x');
        }
        touch($disk->path($abandoned), time() - 90000);
        watermarkText();

        runToEnd(app(LibraryMarker::class)->start('apply'));

        $disk->assertMissing($stray);
        $disk->assertMissing($abandoned);
        $disk->assertExists([...$kept, "{$folder}/1.png", Page::query()->sole()->image_path]);
    });

    test('a copy whose page is saved during the sweep stays', function () {
        $page = libraryPages(1)->pages()->sole();
        $copy = dirname($page->image_path).'/marked/1-aaaaaaaaaaaa.webp';
        Storage::disk('media')->put($copy, 'x');
        // The upload that wrote it saves its page after the first look.
        onQuery('"image_path" in', fn () => $page->forceFill(['clean_path' => $page->image_path, 'image_path' => $copy, 'mark' => 'x'])->saveQuietly());

        app(StrayCopies::class)->delete(fn () => null);
        Storage::disk('media')->assertExists($copy);
    });

    test('an old copy stays a moment for readers who were just sent to it', function () {
        libraryPages(1);
        watermarkText();
        runToEnd(app(LibraryMarker::class)->start('apply'));
        $old = Page::query()->sole()->image_path;
        config(['koma.watermark.grace_seconds' => 1]);
        $left = null;
        $disk = Storage::disk('media');
        $watched = Mockery::mock($disk)->makePartial();
        $watched->shouldReceive('delete')->with($old)->once()->andReturnUsing(function () use ($disk, $old, &$left) {
            $left = Page::query()->sole()->mark === null ? microtime(true) : null;

            return $disk->delete($old);
        });
        Storage::set('media', $watched);
        $began = microtime(true);

        runToEnd(app(LibraryMarker::class)->start('remove'));
        expect($left - $began)->toBeGreaterThan(1.0);
        $disk->assertMissing($old);
    });
});

/** A whole-site task that begins right after this query. */
function onQuery(string $part, Closure $begin): void
{
    $begun = false;
    DB::listen(function ($query) use ($part, $begin, &$begun) {
        if (! $begun && str_contains($query->sql, $part)) {
            $begun = true;
            $begin();
        }
    });
}

describe('beside other work on the whole site', function () {
    test('of two that start at the same moment, the run gives way', function () {
        libraryPages(1);
        watermarkText();
        onQuery('insert or ignore into "settings"', fn () => MediaMigrationState::begin(['direction' => 'bucket'])->save());

        expect(fn () => app(LibraryMarker::class)->start('apply'))->toThrow(RunRefused::class, 'Media is moving to new storage.')
            ->and(runStatus())->toBe('cancelled');
    });

    test('it does not go on during other work', function () {
        libraryPages(1);
        watermarkText();
        app(LibraryMarker::class)->start('apply');
        app(LibraryMarker::class)->pause();
        MediaMigrationState::begin(['direction' => 'bucket'])->save();

        expect(fn () => app(LibraryMarker::class)->resume())->toThrow(RunRefused::class, 'Media is moving to new storage.')
            ->and(runStatus())->toBe('paused');
    });

    test('media paused in the middle of a batch stops the run where it is', function () {
        libraryPages(3);
        watermarkText();
        $run = app(LibraryMarker::class)->start('apply');
        app()->instance(PageStamper::class, new StampThen(fn () => MediaMigrationState::begin(['direction' => 'bucket'])->set(['phase' => 'delta', 'frozen_at' => time()])->save()));

        runToEnd($run);
        expect(runStatus())->toBe('stopped')
            ->and(WatermarkRun::current()->get('message'))->toStartWith('Media changes are paused while media moves to new storage.')
            ->and(Page::query()->whereNotNull('mark')->count())->toBeLessThan(2);
    });

    test('it does not start during other work', function (Closure $begin, string $reason) {
        libraryPages(1);
        watermarkText();
        $begin();

        expect(fn () => app(LibraryMarker::class)->start('apply'))->toThrow(RunRefused::class, $reason)
            ->and(WatermarkRun::active())->toBeFalse();
    })->with([
        'a media move' => [fn () => MediaMigrationState::begin(['direction' => 'bucket'])->save(), 'Media is moving to new storage.'],
        'an archive import' => [fn () => SeriesArchiveImport::create([
            'user_id' => test()->admin->id, 'source_path' => 'a.zip', 'source_name' => 'a.zip',
            'conflict_policy' => 'fail', 'status' => SeriesArchiveImport::STATUS_IMPORTING, 'progress' => 5, 'stage' => 'x', 'message' => 'x',
        ]), 'An archive import is running.'],
        'an update' => [fn () => app()->instance(UpdateState::class, Mockery::mock(UpdateState::class)->shouldReceive('current')->andReturn(['phase' => 'staging'])->getMock()),
            'KomaEngine is being updated.'],
        'a backup' => [function () {
            app()->maintenanceMode()->activate(['status' => 503]);
            test()->beforeApplicationDestroyed(fn () => app()->maintenanceMode()->deactivate());
        }, 'The site is in maintenance mode'],
    ]);

    test('a batch that finds other work under way stops, and says why', function () {
        libraryPages(2);
        watermarkText();
        $run = app(LibraryMarker::class)->start('apply');
        MediaMigrationState::begin(['direction' => 'bucket'])->save();

        runToEnd($run);
        expect(runStatus())->toBe('stopped')
            ->and(WatermarkRun::current()->get('message'))->toStartWith('Media is moving to new storage.')
            ->and(Page::query()->whereNotNull('mark')->count())->toBe(0);
    });

    test('a media move, an update, and a site backup do not start while it runs', function () {
        libraryPages(1);
        watermarkText();
        $update = fn () => collect(app(CoreUpdateEligibility::class)->evaluate(null)['checks'])->firstWhere('key', 'watermark')['ok'];
        config(['koma.runtime' => 'standard']);
        expect($update())->toBeTrue();

        app(LibraryMarker::class)->start('apply');

        expect(fn () => app(MediaMigrator::class)->plan('bucket'))->toThrow(MediaMigrationFailed::class, WatermarkRun::REFUSAL)
            ->and(fn () => app(MediaMigrator::class)->start('bucket'))->toThrow(MediaMigrationFailed::class, WatermarkRun::REFUSAL)
            ->and(fn () => app(SiteBackupCreator::class)->create(storage_path('backups/w3'), null))->toThrow(SiteBackupException::class, WatermarkRun::REFUSAL)
            ->and($update())->toBeFalse();

        // Paused, or stalled with its worker, it is in nobody's way.
        app(LibraryMarker::class)->pause();
        expect($update())->toBeTrue()->and(WatermarkRun::active())->toBeFalse();
        app(LibraryMarker::class)->resume()->change(fn (array $values) => ['queued_at' => time() - 600] + $values);
        expect($update())->toBeTrue();
    });
});

test('nothing begins while a paused run is still at its last page', function () {
    libraryPages(2);
    watermarkText();
    $run = app(LibraryMarker::class)->start('apply');
    $during = [];
    app()->instance(PageStamper::class, new StampThen(function () use (&$during) {
        app(LibraryMarker::class)->pause();
        $during = [WatermarkRun::active(), LibraryMarker::atWork()];
        expect(fn () => app(SiteBackupCreator::class)->create(storage_path('backups/w3'), null))->toThrow(SiteBackupException::class, WatermarkRun::REFUSAL);
    }));
    runToEnd($run);

    expect($during)->toBe([false, true])->and(runStatus())->toBe('paused')->and(LibraryMarker::atWork())->toBeFalse();
});

test('one hook runs at the end, and none for each page', function () {
    libraryPages(2);
    watermarkText();
    $heard = [];
    Hook::addAction('watermark.finished', function (string $action, int $changed, int $skipped) use (&$heard) {
        $heard[] = [$action, $changed, $skipped];
        throw new RuntimeException('A plugin that fails.');
    });
    Hook::addAction('page.saved', function () use (&$heard) {
        $heard[] = 'page.saved';
    });

    $run = app(LibraryMarker::class)->start('apply');
    onePage($run);
    expect($heard)->toBe([]);
    runToEnd($run);
    expect($heard)->toBe([['apply', 2, 0]])->and(runStatus())->toBe('done')
        ->and(collect(config('koma.hooks'))->pluck('name'))->toContain('watermark.finished');
});

test('saving progress leaves the settings cache alone', function () {
    libraryPages(2);
    watermarkText();
    $run = app(LibraryMarker::class)->start('apply');
    app(Settings::class)->all();
    Cache::spy();
    $run->change(fn (array $values) => ['cursor' => 1] + $values);
    Cache::shouldNotHaveReceived('forget');
});

describe('the queue', function () {
    test('a batch queues the next one until it is done', function () {
        Queue::fake();
        config(['koma.watermark.batch_seconds' => 0]);
        libraryPages(2);
        watermarkText();
        $run = app(LibraryMarker::class)->start('apply');
        $job = new ApplyWatermark((string) $run->get('token'));

        app()->call([$job, 'handle']);
        Queue::assertPushedOn('default', ApplyWatermark::class, fn (ApplyWatermark $next) => $next->token === $job->token);

        Queue::fake();
        config(['koma.watermark.batch_seconds' => 60]);
        app()->call([$job, 'handle']);
        Queue::assertNothingPushed();
        expect(runStatus())->toBe('done');
    });

    test('a batch that finds another at work comes back in a moment', function () {
        Queue::fake();
        libraryPages(1);
        watermarkText();
        $token = (string) app(LibraryMarker::class)->start('apply')->get('token');
        $lock = fopen(storage_path('app/watermark.lock'), 'c');
        flock($lock, LOCK_EX);
        app()->call([new ApplyWatermark($token), 'handle']);

        // Not for ever, where the lock itself does not work.
        expect(runStatus())->toBe('queued');
        app()->call([new ApplyWatermark($token, 40), 'handle']);
        expect(runStatus())->toBe('stopped');
        Queue::assertPushedTimes(ApplyWatermark::class, 1);
        fclose($lock);
        Queue::assertPushed(ApplyWatermark::class, fn (ApplyWatermark $job) => $job->token === $token && $job->delay === 15 && $job->busy === 1);
    });

    test('a job that fails for good stops the run it belongs to', function () {
        libraryPages(2);
        watermarkText();
        $run = app(LibraryMarker::class)->start('apply');
        (new ApplyWatermark('another'))->failed(null);
        expect(runStatus())->not->toBe('stopped');
        (new ApplyWatermark((string) $run->get('token')))->failed(null);
        expect(runStatus())->toBe('stopped');
    });

    test('pages an upload had no time for are marked by the queue', function () {
        Queue::fake();
        $mark = watermarkText();
        noTimeToMark();
        $chapter = app(ChapterUploadService::class)->store($this->series, ['number' => 5],
            [UploadedFile::fake()->image('1.png', 100, 140), UploadedFile::fake()->image('2.png', 100, 140)], true, null, $this->admin);
        $ids = $chapter->pages()->orderBy('id')->pluck('id')->all();
        expect($chapter->pages()->whereNotNull('mark')->count())->toBe(0);
        Queue::assertPushedTimes(MarkLatePages::class, 1);

        $job = Queue::pushed(MarkLatePages::class)->sole();
        expect($job->pages)->toBe($ids);
        Queue::fake();
        app()->call([$job, 'handle']);
        expect($chapter->pages()->where('mark', $mark->fingerprint())->count())->toBe(2);
        Queue::assertNothingPushed();
    });

    test('a replaced page, and pages of an import, are marked by the queue as well', function () {
        libraryPages(2);
        $archive = storage_path('framework/testing/late-'.Str::uuid().'.koma.zip');
        $this->beforeApplicationDestroyed(fn () => @unlink($archive));
        app(SeriesArchiveExporter::class)->export($this->series, $archive);
        app(SeriesDeletionService::class)->delete($this->series->fresh());
        $this->series = Series::create(['title' => 'Paper Cranes', 'status' => 'ongoing', 'is_public' => true, 'content_rating' => 'safe']);
        $chapter = libraryPages(2);
        watermarkText();
        noTimeToMark();

        Queue::fake();
        $page = app(ChapterPageService::class)->replace($chapter, $chapter->pages()->orderBy('id')->first(), UploadedFile::fake()->image('new.png', 100, 140));
        Queue::assertPushed(MarkLatePages::class, fn (MarkLatePages $job) => $job->pages === [$page->id]);

        Queue::fake();
        $chapters = app(SeriesArchiveImporter::class)->import($archive)->series->chapters()->pluck('id');
        $pages = Page::query()->whereIn('chapter_id', $chapters)->pluck('id')->all();
        expect($pages)->toHaveCount(2);
        Queue::assertPushed(MarkLatePages::class, fn (MarkLatePages $job) => $job->pages === $pages);
    });

    test('nothing is queued where the queue runs inside the request', function () {
        config(['queue.default' => 'sync']);
        Queue::fake();
        MarkLatePages::onceSaved([1]);
        Queue::assertNothingPushed();
    });

    test('uploads that are marked in time queue nothing', function () {
        Queue::fake();
        watermarkText();
        app(ChapterUploadService::class)->store($this->series, ['number' => 5], [UploadedFile::fake()->image('1.png', 100, 140)], true, null, $this->admin);
        app(Settings::class)->set(Watermark::KIND, Watermark::OFF);
        app(ChapterUploadService::class)->store($this->series, ['number' => 6], [UploadedFile::fake()->image('1.png', 100, 140)], true, null, $this->admin);
        Queue::assertNothingPushed();
    });

    test('late pages wait for other work, and are left alone once the watermark is off', function () {
        Queue::fake();
        $page = libraryPages(1)->pages()->sole();
        watermarkText();
        $lock = fopen(storage_path('app/watermark.lock'), 'c');
        flock($lock, LOCK_EX);
        app()->call([new MarkLatePages([$page->id], time()), 'handle']);
        Queue::assertPushed(MarkLatePages::class, fn (MarkLatePages $job) => $job->pages === [$page->id] && $job->delay === 60);

        Queue::fake();
        app()->call([new MarkLatePages([$page->id], time() - 90000), 'handle']);
        Queue::assertNothingPushed();
        fclose($lock);

        // A backup or an update is under way.
        app()->maintenanceMode()->activate(['status' => 503]);
        app()->call([new MarkLatePages([$page->id], time()), 'handle']);
        app()->maintenanceMode()->deactivate();
        Queue::assertPushedTimes(MarkLatePages::class, 1);
        expect($page->fresh()->mark)->toBeNull();
        Queue::fake();

        app(Settings::class)->set(Watermark::KIND, Watermark::OFF);
        app()->call([new MarkLatePages([$page->id], time()), 'handle']);
        expect($page->fresh()->mark)->toBeNull();
        Queue::assertNothingPushed();
    });
});

describe('the command', function () {
    test('marks, says how it stands, and removes', function () {
        libraryPages(2);
        $mark = watermarkText();

        $this->artisan('koma:watermark', ['action' => 'status'])->expectsOutput('On this site now: 2 pages, 0 with a watermark.')->assertSuccessful();
        $this->artisan('koma:watermark', ['action' => 'apply'])
            ->expectsOutputToContain('Adding the watermark to 2 pages.')
            ->expectsOutput('Finished: the watermark was added to 2 pages.')->assertSuccessful();
        expect(Page::query()->where('mark', $mark->fingerprint())->count())->toBe(2);
        $this->artisan('koma:watermark', ['action' => 'apply'])->expectsOutput('Every page has the saved watermark.')->assertFailed();
        $this->artisan('koma:watermark', ['action' => 'remove'])->expectsOutput('Finished: the watermark was removed from 2 pages.')->assertSuccessful();
        $this->artisan('koma:watermark', ['action' => 'nonsense'])->assertExitCode(2);
    });

    test('goes on with a run that nobody finishes', function () {
        libraryPages(3);
        watermarkText();
        onePage(app(LibraryMarker::class)->start('apply'));

        $this->artisan('koma:watermark', ['action' => 'remove'])->expectsOutput('It is running already.')->assertFailed();
        $this->artisan('koma:watermark', ['action' => 'apply'])->expectsOutput('Continuing from where it stopped.')
            ->expectsOutput('Finished: the watermark was added to 3 pages.')->assertSuccessful();
    });

    test('waits for another batch as long at every step', function () {
        Sleep::fake();
        $this->freezeTime();
        libraryPages(1);
        watermarkText();
        $marker = new class(...array_map(app(...), [PageMarker::class, PageStamper::class, Watermark::class, StrayCopies::class, UpdateState::class])) extends LibraryMarker
        {
            public int $slices = 0;

            public function work(string $token, float $until): bool
            {
                if (++$this->slices === 1) {
                    Carbon::setTestNow(now()->addMinutes(5));

                    return true;
                }

                return $this->slices === 2 ? throw new RunRefused('Another batch is still at work.', busy: true) : parent::work($token, INF);
            }
        };
        app()->instance(LibraryMarker::class, $marker);

        $this->artisan('koma:watermark', ['action' => 'apply'])->expectsOutput('Finished: the watermark was added to 1 page.')->assertSuccessful();
        expect($marker->slices)->toBe(3);
    });

    test('names the pages it left', function () {
        $page = libraryPages(2)->pages()->orderBy('id')->first();
        Storage::disk('media')->put($page->image_path, 'not an image');
        watermarkText();
        $this->artisan('koma:watermark', ['action' => 'apply'])
            ->expectsOutputToContain('Left as it was: Harbor Lights, chapter 1, page 1.')->assertSuccessful();
    });
});

describe('the panel', function () {
    test('says what the pages carry, and that turning it off removes nothing', function () {
        $says = fn (string $text) => libraryPanel()->assertSeeText($text);
        $says('There are none yet.');
        $pages = libraryPages(4)->pages()->orderBy('id')->get();
        $says('None of them has a watermark.');
        $mark = watermarkText();
        $carry = fn (Page $page, string $mark) => $page->forceFill(['clean_path' => $page->image_path, 'clean_size' => 1000, 'mark' => $mark])->save();
        $carry($pages[0], $mark->fingerprint());
        $carry($pages[1], 'an-older-mark');
        $carry($pages[2], 'an-older-mark');

        $says('1 page with the saved watermark, 2 with an earlier one, and 1 without.')->assertSeeText('Add to 3 pages')->assertSeeText('Remove from 3 pages');
        app(Settings::class)->set(Watermark::KIND, Watermark::OFF);
        $says('The watermark is off, and 3 pages still carry one. Turning it off does not remove it from them.')->assertDontSeeText('Add to');
    });

    test('shows a plan first, starts on the queue, and follows the run', function () {
        Queue::fake();
        libraryPages(3);
        watermarkText();

        $panel = libraryPanel()->assertSee('0 pages with the saved watermark, 0 with an earlier one, and 3 without.')
            ->assertSee('Add to 3 pages')->assertDontSee('Remove from')
            ->call('review', 'apply')->assertSee('Add the saved watermark to 3 pages?')->assertSee('more storage')
            ->assertSee('Checking for a queue worker')->assertSeeHtml('wire:poll');
        Queue::assertPushed(MigrateMediaStorage::class, fn ($job) => $job->action === MigrateMediaStorage::PING);

        $panel->call('start')->assertHasNoErrors()->assertSeeHtml('data-status="queued"')->assertSee('0 of 3 pages done');
        Queue::assertPushed(ApplyWatermark::class, fn (ApplyWatermark $job) => WatermarkRun::current()->runs($job->token));

        onePage(WatermarkRun::current());
        $panel->call('$refresh')->assertSeeHtml('data-status="running"')->assertSee('1 of 3 pages done')
            ->call('pause')->assertSee('Paused. Resume goes on from here.')->assertDontSeeHtml('wire:poll')
            ->call('resume')->assertHasNoErrors();
        runToEnd(WatermarkRun::current());
        $panel->call('$refresh')->assertSee('Added the watermark to 3 pages')->assertDontSee('Add to')->assertSee('Remove from 3 pages');
    });

    test('says so when no worker answers, starts nothing, or stops', function () {
        Queue::fake();
        libraryPages(2);
        watermarkText();
        $panel = libraryPanel()->call('review', 'apply');
        Carbon::setTestNow(now()->addSeconds(30));
        $panel->call('$refresh')->assertSee('No queue worker has answered.')->assertSee('koma:watermark apply');
        Carbon::setTestNow();

        $panel->call('start');
        WatermarkRun::current()->change(fn (array $values) => ['queued_at' => time() - 90] + $values);
        $panel->call('$refresh')->assertSee('No queue worker has started it yet.');
        WatermarkRun::current()->change(fn (array $values) => ['queued_at' => time() - 900, 'seen_at' => time() - 800] + $values);
        $panel->call('$refresh')->assertSee('Nothing has happened for a few minutes.')->assertSee('Resume');
        $panel->call('cancel')->assertSee('Cancelled after 0 pages.');
    });

    test('points a site without a worker at the command', function () {
        config(['queue.default' => 'sync']);
        libraryPages(1);
        watermarkText();
        libraryPanel()->call('review', 'apply')->assertSee('php artisan koma:watermark apply')->assertDontSeeHtml('wire:click="start"')
            ->call('start');
        expect(WatermarkRun::current())->toBeNull();
    });

    test('names the pages it could not mark', function () {
        $chapter = libraryPages(2);
        Storage::disk('media')->put($chapter->pages()->orderBy('id')->first()->image_path, 'not an image');
        watermarkText();
        runToEnd(app(LibraryMarker::class)->start('apply'));
        libraryPanel()->assertSee('1 page left as it was')->assertSee('Harbor Lights, chapter 1, page 1.');
    });

    test('says why it cannot start', function () {
        libraryPages(1);
        watermarkText();
        $panel = libraryPanel()->call('review', 'apply');
        MediaMigrationState::begin(['direction' => 'bucket'])->save();
        $panel->call('start')->assertHasErrors('run')->assertSee('Media is moving to new storage.');
        $panel->call('review', 'apply')->assertSee('Media is moving to new storage.')->assertDontSeeHtml('wire:click="start"');
    });

    test('only people who manage settings can use it', function () {
        libraryPages(1);
        watermarkText();
        app(LibraryMarker::class)->start('apply');
        $editor = User::factory()->create();
        $editor->assignRole('Editor');

        foreach ([['review', 'remove'], ['start'], ['pause'], ['resume'], ['cancel']] as $call) {
            libraryPanel($editor)->call(...$call)->assertForbidden();
        }
        expect(WatermarkRun::current()->is(WatermarkRun::RUNNING))->toBeTrue();
        libraryPanel()->call('review', 'everything')->assertStatus(422);
    });
});
