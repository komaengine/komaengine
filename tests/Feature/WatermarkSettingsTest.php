<?php

use App\Engine\Settings\Settings;
use App\Livewire\Admin\Settings as SettingsComponent;
use App\Livewire\Admin\SystemHealth;
use App\Livewire\Admin\WatermarkLibrary;
use App\Media\Migration\MediaMigrationState;
use App\Media\ReferencedMedia;
use App\Media\Watermark\LibraryMarker;
use App\Media\Watermark\Mark;
use App\Media\Watermark\PageStamper;
use App\Media\Watermark\Watermark;
use App\Media\Watermark\WatermarkPreview;
use App\Models\Chapter;
use App\Models\Page;
use App\Models\Series;
use App\Models\User;
use App\Publishing\ChapterAccess;
use App\Publishing\ChapterAccessDecision;
use App\Support\Facades\Hook;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Tests\Support\Buckets;

uses(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('media');
    Cache::flush();
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->set('installed_at', now()->toIso8601String());
    $this->admin = User::factory()->create();
    $this->admin->assignRole('Administrator');
});

function watermarkForm(?User $user = null): Testable
{
    return Livewire::actingAs($user ?? test()->admin)->test(SettingsComponent::class, ['tab' => 'media']);
}

function savedMark(): ?Mark
{
    return app(Watermark::class)->mark();
}

/** What the preview answers for the form as it stands. */
function askPreview(Testable $form): array
{
    $form->call('previewWatermark');

    return $form->effects['returns'][0];
}

/** @return GdImage the preview's image */
function previewImage(array $answer): GdImage
{
    expect($answer)->toHaveKeys(['image', 'caption'])
        ->and($answer['image'])->toStartWith('data:image/webp;base64,');

    return imagecreatefromstring(base64_decode(substr($answer['image'], strlen('data:image/webp;base64,'))));
}

/** A server whose PHP lacks what drawing needs. */
function serverWithout(string ...$missing): void
{
    app()->instance(PageStamper::class, new class($missing) extends PageStamper
    {
        public function __construct(private array $missing)
        {
            parent::__construct();
        }

        public function drawsText(): bool
        {
            return ! in_array('text', $this->missing, true) && parent::drawsText();
        }

        public function webpAvailable(): bool
        {
            return ! in_array('webp', $this->missing, true);
        }
    });
}

/** A chapter whose pages are one colour each. */
function colouredChapter(Series $series, int $number, array $colors, array $chapter = [], int $width = 300, int $height = 400): Chapter
{
    $chapter = Chapter::create([
        'series_id' => $series->id, 'number' => $number, 'language' => 'en',
        'status' => 'published', 'published_at' => now()->subDays(10 - $number), ...$chapter,
    ]);

    foreach ($colors as $index => $color) {
        $image = imagecreatetruecolor($width, $height);
        imagefill($image, 0, 0, $color);
        ob_start();
        imagepng($image);
        $bytes = ob_get_clean();
        $path = "pages/{$series->id}/{$chapter->id}/00{$index}.png";
        Storage::disk('media')->put($path, $bytes);
        Page::create([
            'chapter_id' => $chapter->id, 'sort_order' => $index + 1, 'image_path' => $path,
            'width' => $width, 'height' => $height, 'file_size' => strlen($bytes),
        ]);
    }

    return $chapter;
}

function wsSeries(string $title = 'Harbor Lights', bool $public = true): Series
{
    return Series::create(['title' => $title, 'status' => 'ongoing', 'is_public' => $public, 'content_rating' => 'safe']);
}

test('an administrator turns on a text watermark with the default look', function () {
    watermarkForm()
        ->assertSet('values.watermark_kind', 'off')
        ->assertSet('values.watermark_position', 'bottom-right')
        ->assertSet('values.watermark_size', 20)
        ->assertSet('values.watermark_opacity', 60)
        ->set('values.watermark_kind', 'text')
        ->set('values.watermark_text', "  Harbor\u{200B} \t Scans ")
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('Media & Storage settings saved. New pages now get the watermark.');

    expect(savedMark())->toEqual(Mark::text('Harbor Scans'));
});

test('a logo is stored apart from the site logo, without a public address', function () {
    watermarkForm()
        ->set('watermarkUpload', UploadedFile::fake()->image('logo.png', 3000, 1000))
        ->assertHasNoErrors()
        ->assertSet('watermarkUpload', null)
        ->assertDispatched('watermark-logo-changed')
        ->assertSee('Watermark logo saved.')
        ->assertSee('1,200 × 400 pixels')
        ->set('values.watermark_kind', 'logo')
        ->set('values.watermark_position', 'center')
        ->set('values.watermark_size', '35')
        ->set('values.watermark_opacity', '80')
        ->call('save')
        ->assertHasNoErrors();

    $files = Storage::disk('media')->allFiles();
    expect($files)->toHaveCount(1)
        ->and($files[0])->toMatch('#\Awatermark/mark-[a-f0-9]{32}\.webp\z#')
        ->and(savedMark())->toEqual(Mark::logo($files[0], 'center', 35, 80))
        ->and(iterator_to_array(ReferencedMedia::paths(DB::connection()), false))->toBe($files)
        ->and(app(Settings::class)->get('branding_logo'))->toBeNull();

    $name = basename($files[0]);
    foreach (["/branding/{$name}", "/media/{$files[0]}", "/storage/{$files[0]}", "/{$files[0]}", "/watermark/{$name}"] as $address) {
        // Laravel's private disk answers 403 to every address it did not sign; media is on another disk.
        $response = $this->actingAs($this->admin)->get($address);
        expect($response->status())->toBeIn([403, 404])
            ->and((string) $response->headers->get('Content-Type'))->not->toContain('image');
    }

    $html = watermarkForm()->html();
    expect($html)->not->toContain($name);
});

test('replacing the logo removes the old file and gives new pages the new one', function () {
    $form = watermarkForm()->set('watermarkUpload', UploadedFile::fake()->image('one.png', 200, 100));
    $form->set('values.watermark_kind', 'logo')->call('save')->assertHasNoErrors();
    $before = savedMark();

    $form->set('watermarkUpload', UploadedFile::fake()->image('two.png', 300, 100))->assertHasNoErrors();

    expect(savedMark()->fingerprint())->not->toBe($before->fingerprint())
        ->and(Storage::disk('media')->allFiles())->toBe([savedMark()->content]);

    // The same file again keeps its name, so it must not delete itself.
    $form->set('watermarkUpload', UploadedFile::fake()->image('two.png', 300, 100))->assertHasNoErrors();
    expect(Storage::disk('media')->allFiles())->toBe([savedMark()->content]);
});

test('removing the logo turns off a watermark that uses it, and only that one', function (string $kind, ?string $left) {
    $form = watermarkForm()->set('watermarkUpload', UploadedFile::fake()->image('logo.png', 200, 100))
        ->set('values.watermark_kind', $kind)->set('values.watermark_text', 'Scans')
        ->call('save')->assertHasNoErrors();

    $form->call('removeWatermarkLogo')
        ->assertDispatched('watermark-logo-changed')
        ->assertSet('values.watermark_kind', $left ?? 'off')
        ->assertSee($left === null ? 'Watermark logo removed. The watermark is off.' : 'Watermark logo removed.');

    expect(savedMark()?->kind)->toBe($left)
        ->and(app(Watermark::class)->isOn())->toBe($left !== null)
        ->and(Storage::disk('media')->allFiles())->toBe([]);
})->with([['logo', null], ['text', 'text']]);

test('a file that is not an image is refused and changes nothing', function () {
    $form = watermarkForm()->set('watermarkUpload', UploadedFile::fake()->image('logo.png', 200, 100));
    $files = Storage::disk('media')->allFiles();

    foreach ([
        UploadedFile::fake()->createWithContent('logo.png', '<?php echo 1;'),
        UploadedFile::fake()->createWithContent('logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'),
        UploadedFile::fake()->image('tiny.png', 8, 8),
    ] as $file) {
        $form->set('watermarkUpload', $file)->assertHasErrors('watermarkUpload');
    }

    expect(Storage::disk('media')->allFiles())->toBe($files);
});

test('the logo cannot change while a media move has paused changes', function () {
    $form = watermarkForm()->set('watermarkUpload', UploadedFile::fake()->image('logo.png', 200, 100));
    $files = Storage::disk('media')->allFiles();
    MediaMigrationState::begin([
        'direction' => 'bucket', 'managed_by' => 'environment', 'source' => ['driver' => 'local'], 'target' => ['driver' => 's3'],
    ])->set(['phase' => 'delta', 'frozen_at' => time()])->save();

    $form->set('watermarkUpload', UploadedFile::fake()->image('other.png', 300, 100))->assertHasErrors('watermarkUpload');
    $form->call('removeWatermarkLogo')->assertHasErrors('watermarkUpload');

    expect(Storage::disk('media')->allFiles())->toBe($files);
});

test('values that make no watermark are refused with a reason', function (array $values, string $field, string $message) {
    $form = watermarkForm();
    foreach ($values as $key => $value) {
        $form->set('values.'.$key, $value);
    }

    $form->call('save')->assertHasErrors($field)->assertSee($message);
    expect(savedMark())->toBeNull();
})->with([
    'a logo that was never uploaded' => [['watermark_kind' => 'logo'], 'watermarkUpload', 'Upload a logo for the watermark first.'],
    'no text' => [['watermark_kind' => 'text', 'watermark_text' => " \u{200B} "], 'values.watermark_text', 'Enter the text for the watermark.'],
    'a long text' => [['watermark_kind' => 'text', 'watermark_text' => str_repeat('a', 61)], 'values.watermark_text', 'must not be greater than 60'],
    'characters the font lacks' => [['watermark_kind' => 'text', 'watermark_text' => 'Koma 漫画 😀 漫'], 'values.watermark_text', 'The watermark font does not have 漫 画 😀. Use other characters, or a logo.'],
    'an unknown kind' => [['watermark_kind' => 'video'], 'values.watermark_kind', 'watermark is invalid'],
    'an unknown position' => [['watermark_kind' => 'text', 'watermark_text' => 'A', 'watermark_position' => 'left'], 'values.watermark_position', 'position is invalid'],
    'too large' => [['watermark_kind' => 'text', 'watermark_text' => 'A', 'watermark_size' => 51], 'values.watermark_size', 'must not be greater than 50'],
    'too faint' => [['watermark_kind' => 'text', 'watermark_text' => 'A', 'watermark_opacity' => 9], 'values.watermark_opacity', 'must be at least 10'],
]);

test('a text is saved as it is drawn, without what a paste brings along', function (string $typed, string $saved) {
    watermarkForm()->set('values.watermark_kind', 'text')->set('values.watermark_text', $typed)
        ->call('save')->assertHasNoErrors()->assertSet('values.watermark_text', $saved);

    expect(app(Settings::class)->get(Watermark::TEXT))->toBe($saved)
        ->and(savedMark()->content)->toBe($saved)
        ->and(Watermark::tidyText($saved))->toBe($saved);
})->with([
    'an emoji picker\'s ©' => ["\u{00A9}\u{FE0F} Harbor", '© Harbor'],
    'an invisible space between spaces' => ["a \u{200B} b", 'a b'],
    'line breaks and a no-break space' => ["a\n\tb\u{00A0}c", 'a b c'],
]);

test('the notice about the logo does not outlive the next action', function () {
    $form = watermarkForm()->set('watermarkUpload', UploadedFile::fake()->image('logo.png', 200, 100))
        ->set('values.watermark_kind', 'logo')->call('save')->assertDontSee('Watermark logo saved.');
    $form->set('watermarkUpload', UploadedFile::fake()->image('tiny.png', 8, 8))->assertHasErrors('watermarkUpload');

    $form->call('removeWatermarkLogo')->assertHasNoErrors()->assertSee('Watermark logo removed.')
        ->set('values.watermark_kind', 'text')->set('values.watermark_text', 'Scans')
        ->call('save')->assertSee('New pages now get the watermark.')->assertDontSee('Watermark logo removed.');
});

test('a logo whose setting was saved keeps its file when what follows fails', function () {
    app()->instance(Settings::class, new class extends Settings
    {
        public function set(string $key, mixed $value): void
        {
            parent::set($key, $value);
            throw new RuntimeException('The cache went away.');
        }
    });
    watermarkForm()->set('watermarkUpload', UploadedFile::fake()->image('logo.png', 200, 100))->assertHasErrors('watermarkUpload');
    app()->forgetInstance(Settings::class);

    $paths = iterator_to_array(ReferencedMedia::paths(DB::connection()), false);
    expect($paths)->toHaveCount(1)->and(Storage::disk('media')->allFiles())->toBe($paths);
});

test('a bucket that does not answer breaks neither the settings, the preview, nor Health', function () {
    watermarkForm()->set('watermarkUpload', UploadedFile::fake()->image('logo.png', 200, 100))
        ->set('values.watermark_kind', 'logo')->call('save')->assertHasNoErrors();
    colouredChapter(wsSeries(), 1, [0xFF0000]);
    Buckets::useMedia([
        'MEDIA_DISK_DRIVER' => 's3', 'MEDIA_S3_ENDPOINT' => 'http://127.0.0.1:9', 'MEDIA_S3_REGION' => 'us-east-1',
        'MEDIA_S3_BUCKET' => 'koma-media', 'MEDIA_S3_ACCESS_KEY_ID' => 'nobody', 'MEDIA_S3_SECRET_ACCESS_KEY' => 'nothing',
        'MEDIA_S3_ALLOW_HTTP' => true,
    ]);

    $form = watermarkForm();
    expect(askPreview($form))->toBe(['problem' => 'There is no preview, because media storage cannot be reached.']);
    $form->set('values.watermark_size', 30)->call('save')->assertHasNoErrors();
    expect(savedMark()->size)->toBe(30);

    Livewire::actingAs($this->admin)->test(SystemHealth::class)
        ->assertSeeText('Its logo could not be checked, because media storage cannot be reached.')
        ->assertViewHas('watermark', fn (array $watermark) => $watermark['unchecked'] && $watermark['problem'] === null);
});

test('the font has the letters of many languages', function (string $text, array $missing) {
    expect(app(PageStamper::class)->missingCharacters($text))->toBe($missing);
})->with([
    ['Harbor Scans – harbor-scans.example & friends © 2026', []],
    ['Ünïcödé Žluťoučký Ελληνικά Команда Tiếng Việt', []],
    ['漫画 Koma', ['漫', '画']],
    ['한 ع א', ['한', 'ع', 'א']],
    ['ok 😀', ['😀']],
]);

test('without FreeType, text is not offered, and the panel and the preview say why', function () {
    serverWithout('text');
    $form = watermarkForm()
        ->assertSeeHtml('data-testid="watermark-unavailable"')
        ->assertSee('Text is not available')
        ->assertDontSee('A line of text')
        ->set('values.watermark_kind', 'text')->set('values.watermark_text', 'Scans');

    expect(askPreview($form))->toBe(['problem' => "This server's PHP cannot draw text. Use a logo as the watermark."]);
    $form->call('save')->assertHasErrors('values.watermark_kind');
    expect(savedMark())->toBeNull();

    $form->set('watermarkUpload', UploadedFile::fake()->image('logo.png', 200, 100))
        ->set('values.watermark_kind', 'logo')->call('save')->assertHasNoErrors();
    previewImage(askPreview($form));
});

test('without WebP nothing is offered, and a logo is refused too', function () {
    serverWithout('webp');
    $reason = "This server's PHP cannot write WebP images, so it cannot add a watermark.";
    $form = watermarkForm()->assertSee($reason)->assertDontSee('A line of text')->assertDontSeeHtml('<option value="logo">')
        ->set('watermarkUpload', UploadedFile::fake()->image('logo.png', 200, 100))
        ->set('values.watermark_kind', 'logo');

    expect(askPreview($form))->toBe(['problem' => $reason]);
    $form->call('save')->assertHasErrors('values.watermark_kind');
    expect(savedMark())->toBeNull();
});

test('a server that can no longer draw the saved watermark can still save its other settings', function () {
    watermarkForm()->set('values.watermark_kind', 'text')->set('values.watermark_text', 'Scans')->call('save');
    serverWithout('text', 'webp');

    watermarkForm()->assertSee('A line of text')
        ->set('values.webp_quality', 70)->call('save')->assertHasNoErrors()
        ->assertSee('Media & Storage settings saved.')->assertDontSee('New pages');
    expect(app(Settings::class)->get('webp_quality'))->toBe(70);

    watermarkForm()->set('values.watermark_size', 30)->call('save')->assertHasErrors('values.watermark_kind');
    watermarkForm()->set('values.watermark_kind', 'off')->call('save')->assertHasNoErrors()
        ->assertSee('New pages no longer get a watermark.');
});

test('hidden watermark fields do not hold up a save while it is off', function () {
    watermarkForm()->set('values.watermark_size', 900)->set('values.watermark_text', str_repeat('a', 80))
        ->call('save')->assertHasNoErrors();

    expect(app(Settings::class)->get('watermark_size'))->toBe(20)
        ->and(app(Settings::class)->get('watermark_text'))->toBe('');
});

test('only people who manage settings can change or preview the watermark', function () {
    $editor = User::factory()->create();
    $editor->assignRole('Editor');
    $this->actingAs($editor)->get(route('admin.settings', ['tab' => 'media']))->assertForbidden();

    foreach (['save', 'previewWatermark', 'removeWatermarkLogo'] as $action) {
        watermarkForm($editor)->call($action)->assertForbidden();
    }
    watermarkForm($editor)->set('watermarkUpload', UploadedFile::fake()->image('logo.png', 200, 100))->assertForbidden();

    expect(Storage::disk('media')->allFiles())->toBe([]);
});

test('on a bucket, the logo is stored, previewed, replaced, and removed', function () {
    Storage::set('media', Buckets::disk());
    $form = watermarkForm()->set('watermarkUpload', UploadedFile::fake()->image('one.png', 200, 100))
        ->set('values.watermark_kind', 'logo')->call('save')->assertHasNoErrors();
    $first = savedMark()->content;
    previewImage(askPreview($form));

    $form->set('watermarkUpload', UploadedFile::fake()->image('two.png', 300, 100))->assertHasNoErrors();
    previewImage(askPreview($form));
    expect(Storage::disk('media')->allFiles())->toBe([savedMark()->content])
        ->and(savedMark()->content)->not->toBe($first);

    $form->call('removeWatermarkLogo')->assertHasNoErrors();
    expect(Storage::disk('media')->allFiles())->toBe([]);
})->group('s3');

describe('the preview', function () {
    test('draws the unsaved form on the second page of the newest chapter, and stores nothing', function () {
        $series = wsSeries();
        colouredChapter($series, 1, [0x00FF00, 0x00FF00]);
        colouredChapter($series, 2, [0xFF0000, 0x0000FF, 0xFF0000]);
        $files = Storage::disk('media')->allFiles();
        $settings = app(Settings::class)->all();

        $form = watermarkForm()->set('values.watermark_kind', 'text')->set('values.watermark_text', 'KOMA')
            ->set('values.watermark_position', 'center')->set('values.watermark_size', 50)->set('values.watermark_opacity', 100);
        $answer = askPreview($form);
        $image = previewImage($answer);

        expect($answer['caption'])->toBe('On page 2 of Harbor Lights, chapter 2.')
            ->and([imagesx($image), imagesy($image)])->toBe([300, 400])
            ->and(imagecolorat($image, 5, 5) & 0xFF)->toBeGreaterThan(240)
            ->and(imagecolorat($image, 5, 5) >> 16 & 0xFF)->toBeLessThan(15);

        // White letters in the middle of a blue page.
        $white = 0;
        for ($x = 75; $x < 225; $x++) {
            $color = imagecolorat($image, $x, 200);
            $white += ($color >> 16 & 0xFF) > 200 && ($color >> 8 & 0xFF) > 200 ? 1 : 0;
        }
        expect($white)->toBeGreaterThan(10)
            ->and(Storage::disk('media')->allFiles())->toBe($files)
            ->and(app(Settings::class)->all())->toBe($settings)
            ->and($form->effects)->not->toHaveKey('html');
    });

    test('uses the original of a page that already has a mark', function () {
        $page = colouredChapter(wsSeries(), 1, [0x0000FF])->pages()->sole();
        Storage::disk('media')->put('pages/1/1/marked/x.webp', 'the marked copy');
        $page->forceFill(['clean_path' => $page->image_path, 'clean_size' => 1, 'mark' => 'old', 'image_path' => 'pages/1/1/marked/x.webp'])->save();

        $image = previewImage(askPreview(watermarkForm()->set('values.watermark_kind', 'text')->set('values.watermark_text', 'A')));
        expect(imagecolorat($image, 5, 5) & 0xFF)->toBeGreaterThan(240);
    });

    test('shows only a chapter that this person may read', function () {
        $hidden = wsSeries('Hidden', public: false);
        $series = wsSeries();
        colouredChapter($series, 1, [0x0000FF]);
        $paid = colouredChapter($series, 2, [0xFF0000]);
        colouredChapter($series, 3, [0xFF0000], ['status' => 'draft']);
        colouredChapter($hidden, 4, [0xFF0000]);
        Hook::addFilter(ChapterAccess::FILTER, fn (ChapterAccessDecision $decision, Chapter $chapter) => $chapter->is($paid)
            ? $decision->deny('paid') : $decision);

        $answer = app(WatermarkPreview::class)->of(Mark::text('A'), $this->admin);
        expect($answer['caption'])->toBe('On page 1 of Harbor Lights, chapter 1.');
    });

    test('falls back to the sample page without one of its own', function (Closure $given, string $caption) {
        $given();
        $answer = app(WatermarkPreview::class)->of(Mark::text('A'), $this->admin);
        $image = previewImage($answer);

        expect($answer['caption'])->toBe($caption)
            ->and([imagesx($image), imagesy($image)])->toBe([720, 1040]);
    })->with([
        'no chapter' => [fn () => null, 'On a sample page. Once a chapter is published, one of its pages is shown here.'],
        'a chapter without pages' => [fn () => colouredChapter(wsSeries(), 1, []), 'On a sample page, because none of your newest chapters could be shown.'],
        'a page whose file is gone' => [function () {
            colouredChapter(wsSeries(), 1, [0]);
            Storage::disk('media')->deleteDirectory('pages');
        }, 'On a sample page, because none of your newest chapters could be shown.'],
    ]);

    test('passes over a page that cannot be opened', function () {
        $series = wsSeries();
        colouredChapter($series, 1, [0x0000FF]);
        Storage::disk('media')->put(colouredChapter($series, 2, [0xFF0000])->pages()->sole()->image_path, 'not an image');

        expect(app(WatermarkPreview::class)->of(Mark::text('A'), $this->admin)['caption'])->toBe('On page 1 of Harbor Lights, chapter 1.');
    });

    test('is a small copy of a large page', function () {
        colouredChapter(wsSeries(), 1, [0x0000FF], width: 1800, height: 2400);
        $image = previewImage(askPreview(watermarkForm()->set('values.watermark_kind', 'text')->set('values.watermark_text', 'A')));

        expect([imagesx($image), imagesy($image)])->toBe([720, 960]);
    });

    test('shows the part of a long strip where the mark is', function (string $position, int $red) {
        $strip = imagecreatetruecolor(100, 1000);
        // Redder further down.
        for ($y = 0; $y < 1000; $y++) {
            imageline($strip, 0, $y, 99, $y, (int) ($y / 4) << 16);
        }
        ob_start();
        imagepng($strip);
        $image = imagecreatefromstring(app(PageStamper::class)->preview(ob_get_clean(), Mark::text('A', $position, 5), 720)->bytes);

        expect([imagesx($image), imagesy($image)])->toBe([100, 150])
            ->and(abs((imagecolorat($image, 5, 75) >> 16 & 0xFF) - $red))->toBeLessThan(12);
    })->with([['top-left', 19], ['center', 125], ['bottom-center', 231]]);

    test('says why there is none', function () {
        $form = watermarkForm()->set('values.watermark_kind', 'logo');
        expect(askPreview($form))->toBe(['problem' => 'Upload a logo for the watermark first.']);

        $form->set('watermarkUpload', UploadedFile::fake()->image('logo.png', 200, 100));
        previewImage(askPreview($form));
        Storage::disk('media')->deleteDirectory('watermark');
        expect(askPreview($form))->toBe(['problem' => 'The watermark logo is missing. Upload it again.']);

        $form->set('values.watermark_kind', 'text')->set('values.watermark_size', 70);
        expect(askPreview($form)['problem'])->toContain('50');
        $form->assertHasNoErrors();
    });
});

test('a save that changes the watermark says what it means for existing pages', function () {
    colouredChapter(wsSeries(), 1, [1, 2, 3, 4]);
    $form = watermarkForm()->assertSeeLivewire(WatermarkLibrary::class);

    $form->set('values.watermark_kind', 'text')->set('values.watermark_text', 'Scans')->call('save')->assertDispatched('watermark-saved')
        ->assertSee('New pages now get the watermark. The 4 pages already on this site stay as they are until you change them below.');
    app(LibraryMarker::class)->start('apply');
    $form->set('values.watermark_opacity', 50)->call('save')
        ->assertSee('New pages now get the changed watermark. Adding it to the pages already on this site starts again with this one.');

    app(LibraryMarker::class)->pause();
    $form->set('values.watermark_opacity', 45)->call('save')
        ->assertSee('Adding it to the pages already on this site starts again with this one, once you resume it.');
    app(LibraryMarker::class)->cancel();
    $form->set('values.watermark_opacity', 40)->call('save')
        ->assertSee('New pages now get the changed watermark. The 4 pages already on this site stay as they are until you change them below.');
    $form->set('values.watermark_kind', 'off')->call('save')->assertSee('New pages no longer get a watermark.');
});

test('the storage figure counts the originals beside marked pages', function () {
    $pages = colouredChapter(wsSeries(), 1, [1, 2])->pages()->get();
    $pages[0]->forceFill(['file_size' => 3 * 1024 ** 2, 'clean_path' => 'pages/x.webp', 'clean_size' => 2 * 1024 ** 2, 'mark' => 'x'])->save();
    $pages[1]->forceFill(['file_size' => 1024 ** 2])->save();

    expect(watermarkForm()->viewData('storage')['used_bytes'])->toBe(6 * 1024 ** 2);
});

describe('System Health', function () {
    $health = fn () => Livewire::actingAs(test()->admin)->test(SystemHealth::class);

    test('says that it is off, and what the server can draw', function () use ($health) {
        $health()->assertSeeText('Off. New pages are not marked.')->assertSeeText('This server can draw a logo or text.');
        serverWithout('text');
        $health()->assertSeeText('This server can draw a logo, but not text');
        serverWithout('webp');
        $health()->assertSeeText("This server's PHP cannot write WebP images")->assertDontSeeText('This server can draw');
    });

    test('warns when the saved watermark cannot be drawn', function () use ($health) {
        app(Settings::class)->setMany([Watermark::KIND => 'text', Watermark::TEXT => 'Scans']);
        $before = $health()->assertSeeText('On. New pages are marked with a line of text.')->viewData('problems');

        serverWithout('text');
        $health()->assertSeeText("This server's PHP cannot draw text.")->assertViewHas('problems', $before + 1);

        app(Settings::class)->setMany([Watermark::KIND => 'logo', Watermark::LOGO => ['path' => 'watermark/mark-'.str_repeat('a', 32).'.webp']]);
        $health()->assertSeeText('The watermark logo is missing. Upload it again.');
        app(Settings::class)->forget(Watermark::LOGO);
        $health()->assertSeeText('On, but new pages are not marked.')->assertSeeText('Its logo or text is missing.');
    });
});
