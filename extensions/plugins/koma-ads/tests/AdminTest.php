<?php

use App\Engine\Settings\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use KomaEngine\KomaAds\Ad;
use KomaEngine\KomaAds\Admin\AdEditor;
use KomaEngine\KomaAds\Admin\AdsPage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

/*
 * System → Ads: who may use it, what it saves, and what it shows of the code.
 */

require_once __DIR__.'/Support/helpers.php';

uses(Tests\TestCase::class, RefreshDatabase::class);

beforeEach(function () {
    komaAdsSite();
    $this->admin = komaAdsUser('Administrator');
    // Fills in the editor as someone would.
    $this->filled = fn (array $with = [], array $at = []) => Livewire::actingAs($this->admin)->test(AdEditor::class, $at)->set($with + [
        'name' => 'Banner', 'code' => '<b>x</b>', 'spots' => ['home'],
    ]);
});

test('only administrators reach the pages and see the menu item', function (string $role) {
    $ad = komaAd();
    $urls = [route('admin.plugin.koma-ads.ads'), route('admin.plugin.koma-ads.add'), route('admin.plugin.koma-ads.edit', $ad->id)];

    foreach ($urls as $url) {
        $this->get($url)->assertRedirect(route('login'));
    }

    $this->actingAs(komaAdsUser($role));
    foreach ($urls as $url) {
        $role === 'Administrator' ? $this->get($url)->assertOk() : $this->get($url)->assertForbidden();
    }

    if ($role !== 'Member') {
        $menu = $this->get(route('admin.dashboard'))->assertOk()->getContent();
        expect(str_contains($menu, route('admin.plugin.koma-ads.ads')))->toBe($role === 'Administrator');
    }
})->with(['Administrator', 'Editor', 'Uploader', 'Moderator', 'Member']);

test('every action asks for the permission again', function () {
    $ad = komaAd();
    $list = Livewire::actingAs($this->admin)->test(AdsPage::class);
    $editor = Livewire::actingAs($this->admin)->test(AdEditor::class, ['ad' => (string) $ad->id])->set('name', 'Changed');
    $this->admin->syncRoles('Editor');

    foreach ([
        fn () => (clone $list)->call('turn', $ad->id, false),
        fn () => (clone $list)->call('delete', $ad->id),
        fn () => (clone $list)->set('showToStaff', true),
        fn () => (clone $editor)->call('save'),
        fn () => (clone $editor)->call('showPreview'),
        fn () => Livewire::test(AdsPage::class),
        fn () => Livewire::test(AdEditor::class),
    ] as $act) {
        $act()->assertForbidden();
    }

    expect($ad->fresh()->only('name', 'enabled'))->toBe(['name' => 'Banner', 'enabled' => true])
        ->and(app(Settings::class)->get('plugin.koma-ads.show_to_staff'))->toBeNull();
});

test('an editor who is given the permission can use it, without the link to Settings', function () {
    app(Settings::class)->set('community_ads_enabled', false);
    Role::findByName('Editor')->givePermissionTo('configure_monetization');

    $this->actingAs(komaAdsUser('Editor'))->get(route('admin.plugin.koma-ads.ads'))->assertOk()
        ->assertSee('Advertising is off on this site')
        ->assertDontSee(route('admin.settings', ['tab' => 'monetization']), false);
});

test('an ad is saved with all that was chosen for it', function () {
    $code = "<script>\n  window.x = \"1 && 2\";\n</script>\n";
    ($this->filled)([
        'name' => '  Summer sale ', 'code' => $code, 'spots' => ['reader-between', 'home'], 'afterPage' => '4', 'everyPages' => '6',
        'onMature' => true, 'height' => '250', 'startsOn' => '2027-06-01', 'endsOn' => '2027-06-30', 'enabled' => false,
    ])->call('save')->assertHasNoErrors()->assertRedirect(route('admin.plugin.koma-ads.ads'));

    expect(Ad::query()->sole()->only('name', 'code', 'spots', 'after_page', 'every_pages', 'on_mature', 'height', 'starts_on', 'ends_on', 'enabled'))->toBe([
        'name' => 'Summer sale', 'code' => $code, 'spots' => ['home', 'reader-between'], 'after_page' => 4, 'every_pages' => 6,
        'on_mature' => true, 'height' => 250, 'starts_on' => '2027-06-01', 'ends_on' => '2027-06-30', 'enabled' => false,
    ]);
    $this->get(route('admin.plugin.koma-ads.ads'))->assertSee('"Summer sale" was saved.');
});

test('a new ad is on, off mature series, and without dates or a height', function () {
    ($this->filled)()->call('save')->assertHasNoErrors();

    expect(Ad::query()->sole()->only('on_mature', 'enabled', 'after_page', 'every_pages', 'height', 'starts_on', 'ends_on'))->toBe([
        'on_mature' => false, 'enabled' => true, 'after_page' => null, 'every_pages' => null, 'height' => null, 'starts_on' => null, 'ends_on' => null,
    ]);
});

test('an ad is changed in place, and opens as it was saved', function () {
    $ad = komaAd(['spots' => ['home', 'reader-between'], 'after_page' => 2, 'every_pages' => 5, 'height' => 90, 'on_mature' => true, 'starts_on' => '2027-06-01', 'ends_on' => '2027-06-30', 'enabled' => false]);

    ($this->filled)(['name' => 'Renamed', 'code' => '<i>y</i>'] + ['spots' => ['home', 'reader-between']], ['ad' => (string) $ad->id])
        ->assertSet('afterPage', '2')->assertSet('everyPages', '5')->assertSet('height', '90')->assertSet('onMature', true)
        ->assertSet('startsOn', '2027-06-01')->assertSet('endsOn', '2027-06-30')->assertSet('enabled', false)
        ->call('save')->assertHasNoErrors();

    expect(Ad::query()->sole()->only('id', 'name', 'code', 'after_page', 'every_pages', 'height', 'on_mature', 'starts_on', 'ends_on', 'enabled'))->toBe([
        'id' => $ad->id, 'name' => 'Renamed', 'code' => '<i>y</i>', 'after_page' => 2, 'every_pages' => 5, 'height' => 90,
        'on_mature' => true, 'starts_on' => '2027-06-01', 'ends_on' => '2027-06-30', 'enabled' => false,
    ]);
});

test('what cannot work is refused, with what to do instead', function (array $with, string $field, string $message) {
    ($this->filled)($with)->call('save')->assertHasErrors($field)->assertSee($message)->assertNoRedirect();
    expect(Ad::query()->count())->toBe(0);
})->with([
    [['name' => '  '], 'name', 'Give the ad a name'],
    [['name' => str_repeat('a', 101)], 'name', 'Give the ad a name'],
    [['code' => ''], 'code', 'Paste the code your ad network gave you.'],
    [['code' => " \n "], 'code', 'Paste the code your ad network gave you.'],
    [['code' => str_repeat('x', 50001)], 'code', 'up to 50,000 characters'],
    [['code' => '<script>x'], 'code', 'It opens a <script> that it never closes.'],
    [['spots' => []], 'spots', 'Choose at least one place.'],
    [['spots' => ['home', 'sidebar']], 'spots.1', 'Choose only places from the list.'],
    [['spots' => ['reader-between'], 'afterPage' => ''], 'afterPage', 'Enter a page number from 1 to 9999.'],
    [['spots' => ['reader-between'], 'afterPage' => '0'], 'afterPage', 'Enter a page number from 1 to 9999.'],
    [['spots' => ['reader-between'], 'everyPages' => '-1'], 'everyPages', 'Enter a number of pages from 1 to 9999'],
    [['spots' => ['reader-between'], 'everyPages' => '1.5'], 'everyPages', 'Enter a number of pages from 1 to 9999'],
    [['height' => '2001'], 'height', 'Enter a height from 1 to 2000 pixels'],
    [['height' => '250px'], 'height', 'Enter a height from 1 to 2000 pixels'],
    [['startsOn' => '2027-02-30'], 'startsOn', 'Choose a day'],
    [['endsOn' => 'soon'], 'endsOn', 'Choose a day'],
    [['startsOn' => '2027-06-02', 'endsOn' => '2027-06-01'], 'endsOn', 'The last day cannot be before the first.'],
]);

test('the page numbers do not matter for other places', function () {
    ($this->filled)(['afterPage' => '', 'everyPages' => 'x'])->call('save')->assertHasNoErrors();

    expect(Ad::query()->sole()->after_page)->toBeNull();
});

test('spaces around a number or a day do not matter', function () {
    ($this->filled)(['spots' => ['reader-between'], 'afterPage' => ' 2 ', 'everyPages' => ' ', 'height' => '  ', 'startsOn' => '  ', 'endsOn' => ' 2027-06-01'])->call('save')->assertHasNoErrors();

    expect(Ad::query()->sole()->only('after_page', 'every_pages', 'height', 'starts_on', 'ends_on'))->toBe([
        'after_page' => 2, 'every_pages' => null, 'height' => null, 'starts_on' => null, 'ends_on' => '2027-06-01',
    ]);
});

test('a preview leaves what is still wrong with the other fields', function () {
    ($this->filled)(['name' => '', 'spots' => [], 'code' => ''])->call('save')->assertHasErrors(['name', 'code', 'spots'])
        ->set('code', '<b>x</b>')->call('showPreview')->assertHasErrors(['name', 'spots'])->assertHasNoErrors('code');
});

test('the same day may be first and last', function () {
    ($this->filled)(['startsOn' => '2027-06-01', 'endsOn' => '2027-06-01'])->call('save')->assertHasNoErrors();
});

test('the admin shows code and names only as text', function () {
    $code = '<script>window.owned = 1</script><img src=x onerror="owned()"></textarea><b>x</b>';
    $ad = komaAd(['name' => '<script>name()</script>', 'code' => $code]);
    $this->actingAs($this->admin);

    foreach ([route('admin.plugin.koma-ads.ads'), route('admin.plugin.koma-ads.edit', $ad->id)] as $url) {
        expect($this->get($url)->assertOk()->getContent())
            ->not->toContain('<script>window.owned')->not->toContain('<img src=x')->not->toContain('</textarea><b>')->not->toContain('<script>name()');
    }

    $list = Livewire::test(AdsPage::class)->call('turn', $ad->id, false);
    expect($list->html())->not->toContain('<script>name()')->toContain('&lt;script&gt;name()');
});

test('the preview runs only when asked, in a frame that cannot reach the site', function () {
    $ad = komaAd(['code' => '<script>window.owned = "1"</script>', 'height' => 250]);
    $editor = ($this->filled)(['code' => $ad->code], ['ad' => (string) $ad->id]);
    expect($editor->html())->not->toContain('<iframe');

    $html = $editor->call('showPreview')->assertHasNoErrors()->html();
    preg_match_all('/<iframe[^>]*>/', $html, $frames);
    expect($frames[0])->toHaveCount(1);
    preg_match('/ sandbox="([^"]*)"/', $frames[0][0], $sandbox);
    preg_match('/ srcdoc="([^"]*)"/', $frames[0][0], $page);

    // With allow-same-origin the code could act as the administrator.
    expect($sandbox[1])->toBe('allow-scripts')
        ->and(html_entity_decode($page[1], ENT_QUOTES))->toStartWith('<!doctype html>')->toEndWith($ad->code)
        ->and($html)->not->toContain('<script>window.owned');

    // A new frame each time, and none for code that is refused.
    preg_match('/koma-ad-preview-\d+/', $html, $first);
    expect($editor->call('showPreview')->html())->not->toContain($first[0].'"');
    expect($editor->set('code', '<!--')->call('showPreview')->assertHasErrors('code')->html())->not->toContain('<iframe');
    expect($ad->fresh()->code)->toBe('<script>window.owned = "1"</script>');
});

test('the preview and the ad being changed cannot be set from the browser', function (string $property, mixed $value) {
    ($this->filled)()->set($property, $value);
})->with([['preview', '<script>1</script>'], ['adId', 1]])->throws(CannotUpdateLockedPropertyException::class);

test('the list says where each ad shows and what state it is in', function () {
    $this->travelTo(new DateTimeImmutable('2027-03-10T12:00:00Z'));
    komaAd(['name' => 'A', 'spots' => ['home', 'reader-between'], 'after_page' => 3, 'every_pages' => 5]);
    komaAd(['name' => 'B', 'ends_on' => '2027-03-10']);
    komaAd(['name' => 'C', 'starts_on' => '2027-03-11', 'ends_on' => '2027-03-12', 'on_mature' => true]);
    komaAd(['name' => 'D', 'ends_on' => '2027-03-09']);
    komaAd(['name' => 'E', 'enabled' => false, 'ends_on' => '2027-03-09']);

    $text = preg_replace('/\s+/', ' ', strip_tags(Livewire::actingAs($this->admin)->test(AdsPage::class)->html()));
    expect($text)->toContain('A Running Home page · Reader, between pages (after page 3, then every 5) Turn off')
        ->toContain('B Running until Mar 10, 2027')
        ->toContain('C Starts on Mar 11, 2027, ends on Mar 12, 2027')->toContain('· Also on mature series')
        ->toContain('D Ended on Mar 9, 2027')
        ->toContain('E Off');
});

test('the days shown do not move with the site\'s clock', function (string $zone) {
    config(['app.timezone' => $zone]);
    $this->travelTo(new DateTimeImmutable('2027-03-10T12:00:00Z'));
    komaAd(['starts_on' => '2027-03-20', 'ends_on' => '2027-03-21']);

    Livewire::actingAs($this->admin)->test(AdsPage::class)->assertSee('Starts on Mar 20, 2027, ends on Mar 21, 2027');
})->with(['UTC', 'Pacific/Kiritimati', 'America/Los_Angeles']);

test('ads are turned on and off and deleted from the list', function () {
    $ad = komaAd();
    $list = Livewire::actingAs($this->admin)->test(AdsPage::class);

    $list->call('turn', $ad->id, false)->assertSee('"Banner" is off.')->assertSee('Turn on');
    expect($ad->fresh()->enabled)->toBeFalse();
    $list->call('turn', $ad->id, true)->assertSee('"Banner" is on.');
    expect($ad->fresh()->enabled)->toBeTrue();
    $list->call('delete', $ad->id)->assertSee('"Banner" was deleted.')->assertSee('No ads yet.');
    expect(Ad::query()->count())->toBe(0);

    // From another tab that still lists it.
    $list->call('turn', $ad->id, true)->assertSee('That ad has already been deleted.');
    $list->call('delete', $ad->id)->assertSee('That ad has already been deleted.');
});

test('an ad deleted while it is being changed is not brought back', function () {
    $ad = komaAd();
    $editor = ($this->filled)([], ['ad' => (string) $ad->id]);
    $ad->delete();

    $editor->call('save')->assertRedirect(route('admin.plugin.koma-ads.ads'));
    expect(Ad::query()->count())->toBe(0);
    $this->get(route('admin.plugin.koma-ads.ads'))->assertSee('That ad was deleted while you were changing it, so nothing was saved.');
    $this->get(route('admin.plugin.koma-ads.edit', $ad->id))->assertNotFound();
    $this->get('/admin/plugins/koma-ads/ads/x')->assertNotFound();
});

test('the pages say so when advertising is off, and link to the switch', function () {
    $this->actingAs($this->admin);
    $urls = [route('admin.plugin.koma-ads.ads'), route('admin.plugin.koma-ads.add')];

    foreach ($urls as $url) {
        $this->get($url)->assertDontSee('Advertising is off on this site')
            ->assertSee("It runs in your readers' browsers.", false)->assertSee('You may need to ask readers first.');
    }

    app(Settings::class)->set('community_ads_enabled', false);
    foreach ($urls as $url) {
        $this->get($url)->assertSee('Advertising is off on this site, so no ad shows.')
            ->assertSee(route('admin.settings', ['tab' => 'monetization']), false);
    }
});

test('whether the team sees ads is kept', function () {
    $list = Livewire::actingAs($this->admin)->test(AdsPage::class)->assertSet('showToStaff', false);

    $list->set('showToStaff', true)->assertSee('Your team sees ads too.');
    Livewire::test(AdsPage::class)->assertSet('showToStaff', true)->set('showToStaff', false)->assertSee('Your team no longer sees ads.');
    Livewire::test(AdsPage::class)->assertSet('showToStaff', false);
});

test('code that writes to the page is pointed out where that does nothing', function () {
    komaAd(['name' => 'Early', 'spots' => ['home', 'reader-after'], 'code' => '<script>document.write("x")</script>']);
    $list = fn () => Livewire::actingAs($this->admin)->test(AdsPage::class);
    $list()->assertDontSee('which does nothing above or between');

    Ad::query()->update(['spots' => json_encode(['home', 'reader-before'])]);
    $list()->assertSee('which does nothing above or between');
});

test('no code is kept among the settings, which load with every request', function () {
    ($this->filled)(['code' => '<b>only-in-its-table</b>'])->call('save')->assertHasNoErrors();

    expect(DB::table('settings')->where('value', 'like', '%only-in-its-table%')->exists())->toBeFalse()
        ->and(DB::table('plugin_koma_ads_ads')->where('code', 'like', '%only-in-its-table%')->count())->toBe(1);
});
