<?php

use App\Media\MediaStorage;
use App\Media\Migration\MediaMigrationState;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use KomaEngine\KomaAds\Ad;
use KomaEngine\KomaAds\Admin\AdsPage;
use KomaEngine\KomaAds\Admin\BannerEditor;
use KomaEngine\KomaAds\Admin\CountsPage;
use KomaEngine\KomaAds\Totals;
use Livewire\Livewire;
use Tests\Support\AnimatedPng;

/*
 * System → Ads: adding a sponsor's banner, and what is counted for it.
 */

require_once __DIR__.'/Support/helpers.php';

uses(Tests\TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    komaAdsSite();
    $this->admin = komaAdsUser('Administrator');
    $this->filled = fn (array $with = [], array $at = []) => Livewire::actingAs($this->admin)->test(BannerEditor::class, $at)->set($with + [
        'name' => 'Harbor Books', 'link' => 'https://sponsor.example/', 'alt' => 'New manga every Friday', 'spots' => ['home'],
    ] + ($at === [] ? ['image' => UploadedFile::fake()->image('banner.png', 728, 90)] : []));
    $this->files = fn (): array => Storage::disk('media')->allFiles('plugins/koma-ads');
    $this->pauseMedia = fn () => MediaMigrationState::begin([
        'direction' => 'bucket', 'managed_by' => 'environment', 'source' => ['driver' => 'local'],
        'target' => MediaStorage::describeBucket(['bucket' => 'koma-media', 'region' => 'auto', 'endpoint' => 'https://storage.example.test']),
    ])->set(['phase' => 'delta', 'frozen_at' => time() - 5])->save();
});

test('only administrators reach the pages for banners', function (string $role) {
    $banner = komaBanner();
    $urls = [route('admin.plugin.koma-ads.add-banner'), route('admin.plugin.koma-ads.edit-banner', $banner->id), route('admin.plugin.koma-ads.counts', $banner->id)];

    foreach ($urls as $url) {
        $this->get($url)->assertRedirect(route('login'));
    }

    $this->actingAs(komaAdsUser($role));
    foreach ($urls as $url) {
        $role === 'Administrator' ? $this->get($url)->assertOk() : $this->get($url)->assertForbidden();
    }
})->with(['Administrator', 'Editor', 'Uploader', 'Moderator', 'Member']);

test('every action on a banner asks for the permission again', function () {
    $banner = komaBanner();
    $editor = Livewire::actingAs($this->admin)->test(BannerEditor::class, ['ad' => (string) $banner->id])->set('name', 'Changed');
    $counts = Livewire::actingAs($this->admin)->test(CountsPage::class, ['ad' => (string) $banner->id]);
    $list = Livewire::actingAs($this->admin)->test(AdsPage::class);
    $this->admin->syncRoles('Editor');

    foreach ([
        fn () => (clone $editor)->call('save'),
        fn () => (clone $editor)->set('image', UploadedFile::fake()->image('b.png')),
        fn () => (clone $counts)->call('download'),
        fn () => (clone $list)->call('delete', $banner->id),
        fn () => Livewire::test(BannerEditor::class),
        fn () => Livewire::test(CountsPage::class, ['ad' => (string) $banner->id]),
    ] as $act) {
        $act()->assertForbidden();
    }
    expect($banner->fresh()->name)->toBe('Sponsor')->and(($this->files)())->toBe([$banner->image]);
});

test('a banner is saved with its image, link, and text, and shows on the site', function () {
    ($this->filled)([
        'link' => ' https://sponsor.example/books?a=1&b=2#top ', 'alt' => ' 毎週の漫画 ', 'spots' => ['reader-between', 'home'],
        'afterPage' => '2', 'everyPages' => '', 'startsOn' => '2020-01-01', 'onMature' => true,
        'image' => UploadedFile::fake()->image('Sponsor file (1).jpg', 3880, 480),
    ])->call('save')->assertHasNoErrors()->assertRedirect(route('admin.plugin.koma-ads.ads'));

    $banner = Ad::query()->sole();
    expect($banner->only('name', 'code', 'link', 'alt', 'spots', 'after_page', 'every_pages', 'on_mature', 'height', 'starts_on', 'enabled', 'image_width', 'image_height'))->toBe([
        'name' => 'Harbor Books', 'code' => null, 'link' => 'https://sponsor.example/books?a=1&b=2#top', 'alt' => '毎週の漫画', 'spots' => ['home', 'reader-between'],
        'after_page' => 2, 'every_pages' => null, 'on_mature' => true, 'height' => null, 'starts_on' => '2020-01-01', 'enabled' => true,
        // Made smaller, in proportion.
        'image_width' => 1940, 'image_height' => 240,
    ])->and(($this->files)())->toBe([$banner->image])
        ->and($banner->image)->toBe('plugins/koma-ads/'.substr(hash('sha256', Storage::disk('media')->get($banner->image)), 0, 32).'.webp');

    $this->get(route('admin.plugin.koma-ads.ads'))->assertSee('"Harbor Books" was saved.')->assertSee('Views: 0, clicks: 0');
    auth()->logout();
    expect(komaAdsPage(route('home')))->toContain($banner->imageUrl());
});

test('nothing the file carried beside the picture is stored', function () {
    $canvas = imagecreatetruecolor(60, 20);
    ob_start();
    imagejpeg($canvas);
    $jpeg = ob_get_clean();
    $note = 'Exif'."\0\0".'secret place';
    $file = UploadedFile::fake()->createWithContent('b.jpg', substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($note) + 2).$note.substr($jpeg, 2));
    ($this->filled)(['image' => $file])->call('save')->assertHasNoErrors();

    expect(Storage::disk('media')->get(Ad::query()->sole()->image))->not->toContain('secret place');
});

test('what cannot work as a banner is refused, with what to do instead', function (array $with, string $field, string $message) {
    ($this->filled)($with)->call('save')->assertHasErrors($field)->assertSee($message);

    expect(Ad::query()->count())->toBe(0)->and(($this->files)())->toBe([]);
})->with([
    'no name' => [['name' => ' '], 'name', 'Give the banner a name'],
    'no image' => [['image' => null], 'image', 'Choose the image of the banner.'],
    'no text' => [['alt' => '  '], 'alt', 'what the banner shows'],
    'long text' => [['alt' => str_repeat('a', 201)], 'alt', 'up to 200 characters'],
    'no place' => [['spots' => []], 'spots', 'Choose at least one place.'],
    'days the wrong way round' => [['startsOn' => '2027-06-02', 'endsOn' => '2027-06-01'], 'endsOn', 'The last day cannot be before the first.'],
    ...array_map(fn (string $link): array => [['link' => $link], 'link', 'starting with https:// or http://'], [
        'no link' => '', 'a script' => 'javascript:alert(1)', 'a script that looks like a link' => 'javascript://sponsor.example/%0Aalert(1)',
        'data' => 'data:text/html,<script>alert(1)</script>', 'another scheme' => 'ftp://sponsor.example/', 'no scheme' => 'sponsor.example',
        'only slashes' => '//sponsor.example', 'a path' => '/admin', 'two lines' => "https://sponsor.example/\r\nSet-Cookie: a=b", 'spaces' => 'https://sponsor example/',
        'too long' => 'https://sponsor.example/'.str_repeat('a', 2000),
    ]),
]);

test('a file that cannot be a banner is refused as soon as it is chosen', function (Closure $file) {
    ($this->filled)(['image' => $file()])->assertHasErrors('image')->assertSee('Choose a JPEG, PNG, or WebP image of up to 8 MB.')->assertSet('image', null);
})->with([
    'a GIF' => [fn () => UploadedFile::fake()->image('b.gif')],
    'a drawing' => [fn () => UploadedFile::fake()->createWithContent('b.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>')],
    'too large' => [fn () => UploadedFile::fake()->image('b.png')->size(8193)],
]);

test('a file that only looks like a banner is refused when it is saved', function (string $contents, string $message) {
    ($this->filled)(['image' => UploadedFile::fake()->createWithContent('b.png', $contents)])->call('save')
        ->assertHasErrors('image')->assertSee($message);

    expect(Ad::query()->count())->toBe(0)->and(($this->files)())->toBe([]);
})->with([
    'it moves' => [AnimatedPng::bytes(), 'Animated images are not supported.'],
    'it is a page' => ['<html><script>alert(1)</script>', 'Only decoded JPEG, PNG, and WebP images are supported.'],
    'it is cut off' => [substr(AnimatedPng::bytes(), 0, 40), 'corrupt'],
]);

test('a banner is changed in place, and a new image takes the place of the old one', function () {
    $banner = komaBanner();
    $at = ['ad' => (string) $banner->id];
    Livewire::actingAs($this->admin)->test(BannerEditor::class, $at)
        ->assertSet('link', $banner->link)->assertSet('alt', 'Harbor Books')->assertSee($banner->imageUrl(), false)
        ->set('alt', 'Changed')->call('save')->assertHasNoErrors();
    expect($banner->fresh()->only('image', 'image_width', 'alt'))->toBe(['image' => $banner->image, 'image_width' => 728, 'alt' => 'Changed'])
        ->and(($this->files)())->toBe([$banner->image]);

    Totals::add($banner, 'views');
    ($this->filled)(['image' => UploadedFile::fake()->image('new.png', 300, 250)], $at)->call('save')->assertHasNoErrors();
    $changed = $banner->fresh();
    expect($changed->only('image_width', 'image_height'))->toBe(['image_width' => 300, 'image_height' => 250])
        ->and($changed->image)->not->toBe($banner->image)
        ->and(($this->files)())->toBe([$changed->image])
        ->and(array_values(komaBannerCounts($banner)))->toBe([[1, 0]]);
});

test('choosing the same image again keeps it', function () {
    $file = fn () => UploadedFile::fake()->image('b.png', 50, 20);
    ($this->filled)(['image' => $file()])->call('save');
    $banner = Ad::query()->sole();
    ($this->filled)(['image' => $file()], ['ad' => (string) $banner->id])->call('save')->assertHasNoErrors();

    expect(($this->files)())->toBe([$banner->fresh()->image]);
});

test('one change to the images at a time, so that none takes the file another is about to use', function () {
    Illuminate\Support\Sleep::fake(syncWithCarbon: true);
    $banner = komaBanner();
    $editor = ($this->filled)(['image' => UploadedFile::fake()->image('new.png', 300, 250)], ['ad' => (string) $banner->id]);
    $list = Livewire::test(AdsPage::class);
    $other = Illuminate\Support\Facades\Cache::lock('koma-ads-images', 60);
    expect($other->get())->toBeTrue();

    $editor->call('save')->assertHasErrors('image')->assertSee('Another banner is being saved or deleted.');
    $list->call('delete', $banner->id)->assertSee('Another banner is being saved or deleted.');
    expect($banner->fresh()->image)->toBe($banner->image)->and(($this->files)())->toBe([$banner->image]);

    $other->release();
    $editor->call('save')->assertHasNoErrors();
    $list->call('delete', $banner->id)->assertSee('was deleted.');
    expect(($this->files)())->toBe([]);
});

test('an image that somebody else has just put in its place goes too', function (Closure $change) {
    $banner = komaBanner();
    $theirs = 'plugins/koma-ads/'.str_repeat('c', 32).'.webp';
    $change->call($this, $banner, function () use ($banner, $theirs): void {
        Storage::disk('media')->put($theirs, 'x');
        Storage::disk('media')->delete($banner->image);
        DB::table('plugin_koma_ads_ads')->where('id', $banner->id)->update(['image' => $theirs]);
    });

    expect(($this->files)())->toBe(array_filter([$banner->fresh()?->image]))->not->toContain($theirs);
})->with([
    'saved' => [function (Ad $banner, Closure $meanwhile) {
        $editor = ($this->filled)(['image' => UploadedFile::fake()->image('new.png', 300, 250)], ['ad' => (string) $banner->id]);
        $first = true;
        Ad::retrieved(function () use (&$first, $meanwhile): void {
            if ($first) {
                $first = false;
                $meanwhile();
            }
        });
        $editor->call('save')->assertHasNoErrors();
    }],
    'deleted' => [function (Ad $banner, Closure $meanwhile) {
        $meanwhile();
        $banner->discard();
    }],
]);

test('each editor opens only its own kind of ad', function () {
    [$banner, $code] = [komaBanner(['spots' => ['reader-between']]), komaAd()];
    $this->actingAs($this->admin);

    $this->get(route('admin.plugin.koma-ads.edit', $banner->id))->assertNotFound();
    $this->get(route('admin.plugin.koma-ads.edit-banner', $code->id))->assertNotFound();
    $this->get(route('admin.plugin.koma-ads.counts', $code->id))->assertNotFound();
    $list = $this->get(route('admin.plugin.koma-ads.ads'))->assertOk()->getContent();
    expect($list)->toContain(route('admin.plugin.koma-ads.edit-banner', $banner->id))->toContain(route('admin.plugin.koma-ads.edit', $code->id))
        ->not->toContain(route('admin.plugin.koma-ads.edit', $banner->id))->not->toContain(route('admin.plugin.koma-ads.counts', $code->id));
});

test('deleting a banner deletes its file and its counts, and nothing of the others', function () {
    [$one, $same, $other] = [komaBanner(), komaBanner(['name' => 'Same image']), komaBanner(['name' => 'Other'], '#7c2d12')];
    expect($same->image)->toBe($one->image)->and($other->image)->not->toBe($one->image);
    foreach ([$one, $same, $other] as $banner) {
        Totals::add($banner, 'views');
    }
    $list = Livewire::actingAs($this->admin)->test(AdsPage::class);

    $list->call('delete', $one->id)->assertSee('"Sponsor" was deleted.');
    expect(($this->files)())->toEqualCanonicalizing([$same->image, $other->image])
        ->and(DB::table(Totals::TABLE)->pluck('ad_id')->all())->toBe([$same->id, $other->id]);

    $list->call('delete', $same->id)->call('delete', $same->id)->assertSee('That ad has already been deleted.');
    expect(($this->files)())->toBe([$other->image])->and(DB::table(Totals::TABLE)->pluck('ad_id')->all())->toBe([$other->id]);
});

test('while media moves to new storage, no image is added, replaced, or deleted', function () {
    $banner = komaBanner();
    ($this->pauseMedia)();
    $files = ($this->files)();
    $at = ['ad' => (string) $banner->id];

    ($this->filled)()->call('save')->assertHasErrors('image')->assertSee('Media changes are paused');
    ($this->filled)(['image' => UploadedFile::fake()->image('new.png')], $at)->call('save')->assertHasErrors('image');
    Livewire::actingAs($this->admin)->test(AdsPage::class)->call('delete', $banner->id)->assertSee('Media changes are paused');
    expect(Ad::query()->sole()->only('name', 'image'))->toBe(['name' => 'Sponsor', 'image' => $banner->image])
        ->and(($this->files)())->toBe($files);

    // What needs no file still works.
    ($this->filled)([], $at)->call('save')->assertHasNoErrors();
    $code = komaAd();
    Livewire::test(AdsPage::class)->call('delete', $code->id)->assertSee('was deleted.');
    expect(Ad::query()->sole()->name)->toBe('Harbor Books');
});

test('a disk that cannot take the image is said so, and nothing is saved', function () {
    $editor = ($this->filled)();
    $disk = Mockery::mock(Storage::disk('media'))->makePartial();
    $disk->shouldReceive('put')->andReturn(false);
    Storage::set('media', $disk);

    $editor->call('save')->assertHasErrors('image')->assertSee('The image could not be stored, so nothing was saved.');
    expect(Ad::query()->count())->toBe(0);
});

test('a banner that cannot be saved leaves no file behind', function () {
    $banner = komaBanner();
    Ad::saving(fn () => throw new RuntimeException('The database is gone.'));

    try {
        expect(fn () => ($this->filled)(['image' => UploadedFile::fake()->image('new.png')], ['ad' => (string) $banner->id])->call('save'))
            ->toThrow(RuntimeException::class);
    } finally {
        Ad::flushEventListeners();
    }
    expect(($this->files)())->toBe([$banner->image]);
});

test('the counts page has the totals and each day, the latest first', function () {
    $banner = komaBanner(['name' => 'Harbor Books']);
    $page = fn () => Livewire::actingAs($this->admin)->test(CountsPage::class, ['ad' => (string) $banner->id]);
    $page()->assertSee('No views or clicks yet.')->assertSee('These counts are approximate.')->assertSee('leave out readers who block scripts');

    DB::table(Totals::TABLE)->insert([
        ['ad_id' => $banner->id, 'day' => '2027-06-01', 'views' => 1200, 'clicks' => 3],
        ['ad_id' => $banner->id, 'day' => '2027-06-03', 'views' => 34, 'clicks' => 0],
        ['ad_id' => komaBanner(['name' => 'Other'])->id, 'day' => '2027-06-02', 'views' => 9999, 'clicks' => 9],
    ]);
    $page()->assertSeeInOrder(['Views', '1,234', 'Clicks', '3', 'Jun 3, 2027', '34', 'Jun 1, 2027', '1,200'])->assertDontSee('9,999');
    Livewire::test(AdsPage::class)->assertSee('Views: 1,234, clicks: 3')->assertSee('Views: 9,999, clicks: 9');
});

test('the counts download as CSV, and a name is never a formula', function (string $name, string $cell, string $file) {
    $banner = komaBanner(['name' => $name]);
    DB::table(Totals::TABLE)->insert([
        ['ad_id' => $banner->id, 'day' => '2027-06-01', 'views' => 1200, 'clicks' => 3],
        ['ad_id' => $banner->id, 'day' => '2027-06-02', 'views' => 5, 'clicks' => 0],
    ]);
    $page = Livewire::actingAs($this->admin)->test(CountsPage::class, ['ad' => (string) $banner->id])->call('download')
        ->assertFileDownloaded(str_replace('{id}', (string) $banner->id, $file));

    expect(base64_decode($page->effects['download']['content']))
        ->toBe("\u{FEFF}Banner,Day,Views,Clicks\n$cell,2027-06-02,5,0\n$cell,2027-06-01,1200,3\n");
})->with([
    ['Harbor', 'Harbor', 'harbor-counts.csv'],
    ['Books "A", June', '"Books ""A"", June"', 'books-a-june-counts.csv'],
    ['=1+1', "'=1+1", '11-counts.csv'],
    ['=HYPERLINK("https://evil.example","x")', '"\'=HYPERLINK(""https://evil.example"",""x"")"', 'hyperlinkhttpsevilexamplex-counts.csv'],
    ['+1', "'+1", '1-counts.csv'],
    ['-1', "'-1", '1-counts.csv'],
    ['@SUM(1)', "'@SUM(1)", 'at-sum1-counts.csv'],
    ['＝1', "'＝1", '1-counts.csv'],
    ['漫画\\"', '"漫画\\"""', 'banner-{id}-counts.csv'],
]);
