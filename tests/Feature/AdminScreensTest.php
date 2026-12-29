<?php

use App\Archives\SeriesArchiveExporter;
use App\Engine\Settings\Settings;
use App\Install\RobotsFile;
use App\Livewire\ActionMessages;
use App\Livewire\Admin\Genres;
use App\Livewire\Admin\Series\Edit;
use App\Livewire\Admin\Settings as SettingsScreen;
use App\Livewire\Admin\Tags;
use App\Livewire\Admin\Uploader;
use App\Models\Chapter;
use App\Models\Genre;
use App\Models\Series;
use App\Models\Tag;
use App\Models\User;
use App\Support\Facades\Hook;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    Storage::fake('media');
    $this->admin = User::factory()->create();
    $this->admin->assignRole('Administrator');
    $this->series = Series::create([
        'title' => 'Paper Harbour', 'slug' => 'paper-harbour', 'status' => 'ongoing',
        'reading_direction' => 'rtl', 'content_rating' => 'safe', 'is_public' => true,
    ]);
});

test('what an action did is sent to the page it stays on', function () {
    Livewire::actingAs($this->admin)->test(Genres::class)
        ->set('name', 'Mystery')
        ->call('add')
        ->assertDispatched(ActionMessages::EVENT, error: false);
});

test('Settings and redirects show their own message', function () {
    Livewire::actingAs($this->admin)->test(SettingsScreen::class, ['tab' => 'general'])
        ->call('save')
        ->assertHasNoErrors()
        ->assertSee('General settings saved.')
        ->assertNotDispatched(ActionMessages::EVENT);

    Livewire::actingAs($this->admin)->test(Uploader::class)
        ->set('seriesId', $this->series->id)
        ->set('number', '1')
        ->set('incoming', [UploadedFile::fake()->image('1.jpg', 80, 120)])
        ->call('publish')
        ->assertRedirect(route('admin.series.edit', $this->series))
        ->assertNotDispatched(ActionMessages::EVENT);
});

test('each admin page has its own title', function () {
    $this->actingAs($this->admin)->get(route('admin.genres'))->assertSee('<title>Genres', false);
    $this->get(route('admin.dashboard'))->assertSee('<title>Dashboard', false);
});

test('a role that only uploads stays on the uploader after a save', function () {
    $uploader = User::factory()->create();
    $uploader->assignRole('Uploader');

    Livewire::actingAs($uploader)->test(Uploader::class)
        ->set('seriesId', $this->series->id)
        ->set('number', '1')
        ->set('incoming', [UploadedFile::fake()->image('1.jpg', 80, 120)])
        ->call('saveDraft')
        ->assertRedirect(route('admin.upload', ['series' => $this->series->id]));
});

test('names are saved without the spaces around them', function () {
    Livewire::actingAs($this->admin)->test(Genres::class)->set('name', '  Slice of Life ')->call('add')->assertHasNoErrors();
    Livewire::actingAs($this->admin)->test(Tags::class)->set('name', ' found family  ')->call('add')->assertHasNoErrors();

    expect(Genre::query()->where('name', 'Slice of Life')->exists())->toBeTrue()
        ->and(Tag::query()->where('name', 'found family')->exists())->toBeTrue();
});

test('a file that cannot be a cover is refused at once', function () {
    Livewire::actingAs($this->admin)->test(Edit::class, ['series' => $this->series])
        ->set('cover', UploadedFile::fake()->create('photo.heic', 10, 'image/heic'))
        ->assertHasErrors('cover')
        ->assertSet('cover', null)
        ->set('cover', UploadedFile::fake()->image('cover.png', 400, 600))
        ->assertHasNoErrors('cover');
});

test('a series the form saves can be exported', function (string $property, mixed $value) {
    Livewire::actingAs($this->admin)
        ->test(Edit::class, ['series' => $this->series])
        ->set($property, $value)
        ->call('save')
        ->assertHasNoErrors();
    $path = storage_path('app/form-'.uniqid().'.koma.zip');

    try {
        app(SeriesArchiveExporter::class)->export($this->series->fresh(), $path);

        expect(is_file($path))->toBeTrue();
    } finally {
        @unlink($path);
    }
})->with([
    'the same alternate title twice' => ['alternateTitles', array_fill(0, 2, ['language' => 'ja', 'title' => 'Same', 'type' => 'alternate'])],
    'the same source reference twice' => ['sourceReferences', array_fill(0, 2, ['provider' => 'example', 'external_id' => '1', 'url' => null])],
]);

test('the form refuses names an archive cannot hold', function (string $property, string $text) {
    Livewire::actingAs($this->admin)
        ->test(Edit::class, ['series' => $this->series])
        ->set($property, $text)
        ->call('save')
        ->assertHasErrors($property);
})->with([
    '501 characters' => ['charactersText', implode("\n", array_map(fn ($n) => "Character {$n}", range(1, 501)))],
    'a very long line' => ['franchisesText', str_repeat('long ', 60)],
]);

test('the uploader refuses a chapter number the reader or an archive cannot hold', function (string $number) {
    Livewire::actingAs($this->admin)->test(Uploader::class)
        ->set('seriesId', $this->series->id)
        ->set('number', $number)
        ->set('incoming', [UploadedFile::fake()->image('page.jpg', 80, 120)])
        ->call('publish')
        ->assertHasErrors('number');
})->with(['20240115', '10.125']);

test('one plugin error does not hold back the other chapters that are due', function () {
    foreach ([1, 2, 3] as $number) {
        $this->series->chapters()->create(['number' => $number])->scheduleFor(now()->addMinutes(10));
    }
    Hook::addAction('chapter.published', function (Chapter $chapter) {
        throw_if($chapter->displayNumber() === '1', RuntimeException::class, 'The announcement service is down.');
    });
    $this->travel(11)->minutes();

    $this->artisan('koma:publish-scheduled')
        ->expectsOutputToContain('A plugin failed for 1 more.')
        ->assertSuccessful();

    expect(Chapter::published()->count())->toBe(3);
});

test('a hidden mail field cannot hold up the save', function () {
    Livewire::actingAs($this->admin)->test(SettingsScreen::class, ['tab' => 'mail'])
        ->set('values.mail_mailer', 'smtp')
        ->set('values.mail_port', 70000)
        ->call('save')
        ->assertHasErrors('values.mail_port')
        ->set('values.mail_mailer', 'log')
        ->call('save')
        ->assertHasNoErrors()
        ->assertSet('values.mail_port', config('mail.mailers.smtp.port'));

    expect(app(Settings::class)->get('mail_mailer'))->toBe('log');
});

test('saving settings asks queue workers to start again', function () {
    Cache::forget('illuminate:queue:restart');

    Livewire::actingAs($this->admin)->test(SettingsScreen::class, ['tab' => 'reading'])->call('save')->assertHasNoErrors();

    expect(Cache::get('illuminate:queue:restart'))->not->toBeNull();
});

test('robots.txt from the installer follows the setting', function () {
    $path = storage_path('framework/testing/robots-'.uniqid().'.txt');
    $this->app->bind(RobotsFile::class, fn () => new class($path) extends RobotsFile
    {
        public function __construct(private string $file) {}

        protected function path(): string
        {
            return $this->file;
        }
    });
    $save = fn (bool $discourage) => Livewire::actingAs($this->admin)
        ->test(SettingsScreen::class, ['tab' => 'reading'])
        ->set('values.discourage_search_engines', $discourage)
        ->call('save');

    try {
        // A site without the file answers /robots.txt itself.
        $save(true)->assertHasNoErrors();
        expect(File::exists($path))->toBeFalse();

        app(RobotsFile::class)->write(true);
        $save(false)->assertHasNoErrors();
        expect(File::get($path))->toBe("User-agent: *\nDisallow:\n");
        $save(true)->assertHasNoErrors();
        expect(File::get($path))->toBe("User-agent: *\nDisallow: /\n");

        // A file the owner wrote is theirs.
        File::put($path, "User-agent: *\nDisallow: /admin\n");
        $save(false)->assertHasNoErrors();
        expect(File::get($path))->toBe("User-agent: *\nDisallow: /admin\n");
    } finally {
        File::delete($path);
    }
});

test('Livewire takes as many page uploads a minute as the uploader sends', function () {
    expect(config('livewire.temporary_file_upload.middleware'))->toBe('throttle:1200,1');
});

test('koma:doctor names a CDN address that cannot be used', function () {
    config()->set('filesystems.media_cdn_url', 'http://cdn.example.com');

    $this->artisan('koma:doctor', ['--mode' => 'bootstrap'])->expectsOutputToContain("Media stays on this site's own address");
});
