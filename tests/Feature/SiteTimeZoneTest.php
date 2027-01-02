<?php

use App\Archives\ArchiveImportPolicy;
use App\Archives\ArchivePublishingMode;
use App\Archives\SeriesArchiveExporter;
use App\Archives\SeriesArchiveImporter;
use App\Engine\Settings\Settings;
use App\Engine\Settings\SettingsConfigBridge;
use App\Livewire\Admin\ReviewQueue;
use App\Livewire\Admin\Series\Edit;
use App\Livewire\Admin\Uploader;
use App\Models\ApiToken;
use App\Models\Chapter;
use App\Models\Series;
use App\Models\User;
use App\Publishing\ChapterReview;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    Storage::fake('media');
    $this->editor = User::factory()->create();
    $this->editor->assignRole('Editor');
    $this->series = Series::create([
        'title' => 'Zone Tale', 'slug' => 'zone-tale', 'status' => 'ongoing',
        'reading_direction' => 'rtl', 'content_rating' => 'safe', 'is_public' => true,
    ]);
});

afterEach(function () {
    config()->set('app.timezone', 'UTC');
    date_default_timezone_set('UTC');
});

/** Choose the site's time zone as Settings does, at noon there on December 29, 2026. */
function siteInZone(string $zone): void
{
    app(Settings::class)->set('timezone', $zone);
    app(SettingsConfigBridge::class)->apply();
    test()->travelTo(CarbonImmutable::parse('2026-12-29 12:00:00', $zone));
}

dataset('site zones', ['UTC', 'America/New_York', 'Asia/Tokyo', 'Europe/Berlin']);

/** Whether the chapter is out at 17:30 and at 18:01, site time. */
function outAroundSix(Chapter $chapter, string $zone): array
{
    return array_map(function (string $time) use ($chapter, $zone) {
        test()->travelTo(CarbonImmutable::parse("2026-12-29 {$time}", $zone));
        test()->artisan('koma:publish-scheduled')->assertSuccessful();

        return $chapter->fresh()->isPublished();
    }, ['17:30', '18:01']);
}

test('a chapter scheduled in the uploader goes live at that time on the site', function (string $zone) {
    siteInZone($zone);

    Livewire::actingAs($this->editor)
        ->test(Uploader::class)
        ->set('seriesId', $this->series->id)
        ->set('number', '4')
        ->set('incoming', [UploadedFile::fake()->image('page.jpg', 80, 120)])
        ->set('publishAt', '2026-12-29T18:00')
        ->call('schedule')
        ->assertHasNoErrors();

    expect(outAroundSix(Chapter::query()->sole(), $zone))->toBe([false, true]);
})->with('site zones');

test('a chapter sent for review keeps the time asked for, and goes live then once approved', function (string $zone, bool $api) {
    siteInZone($zone);
    app(Settings::class)->set(ChapterReview::SETTING, true);
    $uploader = User::factory()->create();
    $uploader->assignRole('Uploader');

    if ($api) {
        $this->withToken(ApiToken::issue($uploader, 'Review')['plain_text_token'])->post(route('api.v1.series.chapters.bulk', $this->series), [
            // The same moment, named in another zone.
            'publish_at' => CarbonImmutable::parse('2026-12-29 18:00', $zone)->setTimezone('Australia/Sydney')->toAtomString(),
            'chapters' => [['number' => '4', 'pages' => [UploadedFile::fake()->image('1.png', 40, 60)]]],
        ], ['Accept' => 'application/json'])->assertCreated();
    } else {
        Livewire::actingAs($uploader)->test(Uploader::class)
            ->set('seriesId', $this->series->id)
            ->set('number', '4')
            ->set('incoming', [UploadedFile::fake()->image('page.jpg', 80, 120)])
            ->set('publishAt', '2026-12-29T18:00')
            ->call('submitForReview')
            ->assertHasNoErrors();
    }

    $chapter = Chapter::query()->sole();
    expect($chapter->review_publish_at->format('Y-m-d H:i'))->toBe('2026-12-29 18:00');

    app(ChapterReview::class)->approve($chapter, $this->editor, $chapter->review_publish_at);
    expect(outAroundSix($chapter, $zone))->toBe([false, true]);
})->with('site zones')->with(['upload page' => false, 'API' => true]);

test('the review queue works in the site\'s time', function (string $zone, string $when) {
    siteInZone($zone);
    $uploader = User::factory()->create();
    $uploader->assignRole('Uploader');
    $chapter = $this->series->chapters()->make(['number' => 1, 'status' => 'draft']);
    $chapter->forceFill(['uploaded_by' => $uploader->id])->save();
    app(ChapterReview::class)->submit($chapter, $uploader, CarbonImmutable::parse('2026-12-29 18:00', $zone));

    $queue = Livewire::actingAs($this->editor)->test(ReviewQueue::class)
        ->assertSee('Asked for Dec 29, 2026 · 6:00 pm')
        ->call('decide', $chapter->id, 'approve');
    $queue->set('when', 'other')->set('publishAt', '2026-12-29T11:59')->call('approve')->assertHasErrors('publishAt');
    $queue->set('when', $when)->set('publishAt', '2026-12-29T18:00')->call('approve')->assertHasNoErrors()
        ->assertSee('It will be published on Dec 29, 2026 · 6:00 pm.');

    expect(outAroundSix($chapter, $zone))->toBe([false, true]);
})->with('site zones')->with(['requested', 'other']);

test('a chapter scheduled on the series screen goes live at that time and keeps showing it', function (string $zone) {
    siteInZone($zone);
    $chapter = $this->series->chapters()->create(['number' => 1]);

    Livewire::actingAs($this->editor)
        ->test(Edit::class, ['series' => $this->series])
        ->set("scheduleTimes.{$chapter->id}", '2026-12-29T18:00')
        ->call('scheduleChapter', $chapter->id)
        ->assertHasNoErrors()
        ->assertSet("scheduleTimes.{$chapter->id}", '2026-12-29T18:00');

    Livewire::actingAs($this->editor)
        ->test(Edit::class, ['series' => $this->series->fresh()])
        ->assertSet("scheduleTimes.{$chapter->id}", '2026-12-29T18:00');

    expect(outAroundSix($chapter, $zone))->toBe([false, true]);
})->with('site zones');

test('the upload API takes publish_at as the moment it names', function (string $zone) {
    siteInZone($zone);
    $token = ApiToken::issue($this->editor, 'Zones')['plain_text_token'];

    $this->withToken($token)->post(route('api.v1.series.chapters.bulk', $this->series), [
        'publish_at' => '2026-12-31T18:00:00-05:00',
        'chapters' => [['number' => '1', 'pages' => [UploadedFile::fake()->image('1.png', 40, 60)]]],
    ], ['Accept' => 'application/json'])->assertCreated();

    expect(Chapter::query()->sole()->published_at->utc()->toIso8601String())->toBe('2026-12-31T23:00:00+00:00');
})->with('site zones');

test('an exported series comes back published at the same moment', function (string $zone) {
    siteInZone($zone);
    $chapter = $this->series->chapters()->create(['number' => 1]);
    $chapter->publish();
    $path = storage_path('app/zones-'.uniqid().'.koma.zip');

    try {
        app(SeriesArchiveExporter::class)->export($this->series, $path);
        $copy = app(SeriesArchiveImporter::class)->import($path, ArchiveImportPolicy::CREATE_UNIQUE,
            publishingMode: ArchivePublishingMode::AUTOMATIC)->series;
    } finally {
        @unlink($path);
    }

    expect($copy->chapters()->sole()->published_at->getTimestamp())->toBe($chapter->fresh()->published_at->getTimestamp());
    $this->get(route('reader', [$copy, '1']))->assertOk();
})->with('site zones');

test('an API token expires at the moment it was given', function (string $zone, string $expires) {
    siteInZone($zone);

    $this->artisan('koma:api-token', ['email' => $this->editor->email, '--expires' => $expires])->assertSuccessful();

    expect(ApiToken::query()->sole()->expires_at->getTimestamp())->toBe(CarbonImmutable::parse($expires)->getTimestamp());
})->with('site zones')->with(['2026-12-31T23:59:59Z', '2026-12-31T23:59:59-05:00']);
