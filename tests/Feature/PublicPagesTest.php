<?php

use App\Branding\SiteBranding;
use App\Community\CommentSpamGuard;
use App\Engine\Settings\Settings;
use App\Engine\Settings\SettingsConfigBridge;
use App\Engine\Themes\ThemeManager;
use App\Livewire\Auth\Login;
use App\Models\Chapter;
use App\Models\Comment;
use App\Models\Series;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    Storage::fake('media');
    $this->member = User::factory()->create(['password' => 'password1234']);
    $this->member->assignRole('Member');
    $this->series = pageSeries('Paper Harbour', 'paper-harbour');
    $this->chapter = pageChapter($this->series, 1);
});

function pageSeries(string $title, string $slug, array $attributes = []): Series
{
    return Series::create(['title' => $title, 'slug' => $slug, 'status' => 'ongoing', 'reading_direction' => 'rtl', 'content_rating' => 'safe', 'is_public' => true] + $attributes);
}

function pageChapter(Series $series, float|int $number, array $attributes = []): Chapter
{
    return $series->chapters()->create(['number' => $number, 'status' => 'published', 'published_at' => now()->subDay()] + $attributes);
}

function useTheme(string $theme): void
{
    app(Settings::class)->set('active_theme', $theme);
    app(ThemeManager::class)->registerViews();
    app('view')->getFinder()->flush();
}

function commentPayload(string $body): array
{
    return ['body' => $body, 'comment_proof' => app(CommentSpamGuard::class)->issueToken(now()->subSeconds(30))];
}

dataset('bundled themes', ['aozora', 'kasai', 'sumi', 'tankobon']);

test('a percent sign or underscore in a search is not a wildcard', function (string $term) {
    pageSeries('100% Perfect Girl', 'perfect-girl')->chapters()->create(['number' => 1, 'status' => 'published', 'published_at' => now()->subDay()]);

    $found = $this->get(route('browse', ['q' => $term]))->assertOk()->viewData('series')->pluck('slug')->all();

    expect($found)->toBe($term === '%' ? ['perfect-girl'] : []);
})->with(['%', '_', '0_ P']);

test('a series is found by the alternate title its page shows', function () {
    $this->series->update(['alternate_titles' => [['title' => '紙の港', 'type' => 'original']]]);

    $this->get(route('series.show', $this->series))->assertSee('紙の港');
    $this->get(route('browse', ['q' => '紙の港']))->assertSee('Paper Harbour');
});

test('acting on a comment on page two returns to page two', function (string $action) {
    config()->set('koma.comments.per_page', 5);
    $other = User::factory()->create();
    $other->assignRole('Member');
    $comment = $this->series->comments()->create(['user_id' => $action === 'report' ? $other->id : $this->member->id, 'body' => 'The oldest thought here.', 'status' => 'approved']);
    $comment->forceFill(['created_at' => now()->subMinutes(5)])->saveQuietly();
    foreach (range(1, 5) as $i) {
        $this->series->comments()->create(['user_id' => $other->id, 'body' => "Newer {$i}", 'status' => 'approved']);
    }

    $this->actingAs($this->member);
    $page = route('series.show', [$this->series, 'comments_page' => 2]);
    $this->get($page)->assertSee('The oldest thought here.');

    $response = $action === 'report'
        ? $this->from($page)->post(route('comments.reports.store', [$this->series, $comment]), ['report_reason' => 'spam'])
        : $this->from($page)->patch(route('comments.update', [$this->series, $comment]), ['body' => 'The oldest thought, edited.']);

    $this->get(strtok($response->headers->get('Location'), '#'))->assertSee('id="comment-'.$comment->id.'"', false);
})->with(['report', 'edit']);

test('ordinary prose with the word data and a colon can be posted', function () {
    $this->actingAs($this->member)
        ->post(route('comments.series.store', $this->series), commentPayload('Here is the data: twelve chapters in three months.'))
        ->assertSessionHasNoErrors();
});

test('a held comment is not announced as posted', function () {
    app(Settings::class)->set('comments_hold_for_moderation', true);
    app(SettingsConfigBridge::class)->apply();

    $this->actingAs($this->member)
        ->post(route('comments.series.store', $this->series), commentPayload('Please look at me.'));

    expect(Comment::query()->sole()->status)->toBe('pending')
        ->and(session('comment_status'))->toBe('Thank you. A moderator will review your comment before others can see it.');
});

test('signing in from the comments comes back to the page', function (string $theme) {
    useTheme($theme);
    $page = route('reader', [$this->series, '1']);
    $link = route('login', ['return_to' => parse_url($page, PHP_URL_PATH)]);
    $this->get($page)->assertSee('href="'.e($link).'"', false);

    Livewire::withQueryParams(['return_to' => parse_url($page, PHP_URL_PATH)])->test(Login::class)
        ->set('email', $this->member->email)
        ->set('password', 'password1234')
        ->call('login')
        ->assertRedirect($page);
})->with('bundled themes');

test('a sign-in link cannot lead to another site', function (string $path) {
    Livewire::withQueryParams(['return_to' => $path])->test(Login::class)
        ->set('email', $this->member->email)
        ->set('password', 'password1234')
        ->call('login')
        ->assertRedirect(url('/'));
})->with(['https://evil.test/', '//evil.test/', '/\\evil.test', 'javascript:alert(1)']);

test('confirming age on a site in a subdirectory returns to the series', function () {
    $this->series->update(['content_rating' => 'mature']);
    $server = ['SCRIPT_NAME' => '/comics/index.php', 'SCRIPT_FILENAME' => '/srv/comics/index.php', 'PHP_SELF' => '/comics/index.php'];

    $this->call('GET', 'http://localhost/comics/series/paper-harbour', server: $server)->assertRedirect();
    $response = $this->call('POST', 'http://localhost/comics/mature-content/confirm', server: $server);

    expect($response->headers->get('Location'))->toBe('http://localhost/comics/series/paper-harbour');
});

test('confirming age after a blocked form post does not end on an error page', function () {
    $this->series->update(['content_rating' => 'mature']);
    $this->actingAs($this->member)
        ->post(route('comments.series.store', $this->series), commentPayload('Hello there'))
        ->assertRedirect(route('mature.confirmation'));

    $response = $this->post(route('mature.confirm'));
    $this->get($response->headers->get('Location'))->assertOk();
});

test('the reader shows the site icon', function (string $theme) {
    app(SiteBranding::class)->storeIcon(UploadedFile::fake()->image('icon.png', 300, 300));
    useTheme($theme);

    $this->get(route('series.show', $this->series))->assertSee('rel="icon"', false);
    $this->get(route('reader', [$this->series, '1']))->assertOk()->assertSee('rel="icon"', false);
})->with('bundled themes');

test('the series page renders author artist and year without raw template code', function (string $theme) {
    $this->series->update(['author' => 'Aki', 'artist' => 'Ren', 'year' => 2019]);
    useTheme($theme);

    $html = $this->get(route('series.show', $this->series))->assertOk()->getContent();
    expect($html)->toContain('art by Ren')->toContain('2019')->not->toContain('@if')->not->toContain('@endif');
})->with('bundled themes');

test('the series page shows chapter languages and the alternate title', function (string $theme) {
    $this->series->update(['alternate_titles' => [['title' => '紙の港', 'type' => 'original']]]);
    $this->chapter->update(['language' => 'pt-BR']);
    useTheme($theme);

    $html = $this->get(route('series.show', $this->series))->assertOk()->getContent();
    expect(['language' => str_contains($html, 'pt-BR'), 'alternate' => str_contains($html, '紙の港')])
        ->toBe(['language' => true, 'alternate' => true]);
})->with('bundled themes');

test('chapter zero and decimal chapters link and navigate', function (string $theme) {
    useTheme($theme);
    pageChapter($this->series, 0);
    pageChapter($this->series, 1.5);
    pageChapter($this->series, 1.25);

    $this->get(route('reader', [$this->series, '0']))->assertOk()->assertViewHas('prev', null)->assertViewHas('next', fn ($n) => $n->displayNumber() === '1');
    $this->get(route('reader', [$this->series, '1.25']))->assertOk()->assertViewHas('next', fn ($n) => $n->displayNumber() === '1.5');
    $this->actingAs($this->member)->post(route('comments.chapter.store', [$this->series, '1.50']), commentPayload('Half a chapter.'))
        ->assertRedirect(route('reader', [$this->series, '1.5']).'#comments');
})->with('bundled themes');

test('array and odd query strings do not break browse', function (string $query) {
    $this->get('/browse?'.$query)->assertOk();
})->with(['q[]=a', 'genre[]=a', 'status[]=a', 'page=abc', 'page=-1', 'q=%22%3E%3Cb%3E', 'q=%E9%80%B2%E6%92%83']);

test('theme files load on a site in a subdirectory', function (string $theme) {
    useTheme($theme);
    $server = ['SCRIPT_NAME' => '/comics/index.php', 'SCRIPT_FILENAME' => '/srv/comics/index.php', 'PHP_SELF' => '/comics/index.php'];

    $this->call('GET', 'http://localhost/comics/browse', server: $server)->assertOk()
        ->assertSee('/comics/theme-assets/theme.css', false);
})->with('bundled themes');

test('a page of a mature series loads for an editor without the age question, and for nobody else', function (?string $role) {
    $this->series->update(['content_rating' => 'mature']);
    Storage::disk('media')->put('pages/one.jpg', UploadedFile::fake()->image('one.jpg', 80, 120)->getContent());
    $page = $this->chapter->pages()->create(['sort_order' => 1, 'image_path' => 'pages/one.jpg']);

    if ($role !== null) {
        $viewer = User::factory()->create();
        $viewer->assignRole($role);
        $this->actingAs($viewer);
    }

    $image = $this->get($page->url(cdn: false));
    $role === 'Editor' ? $image->assertOk() : $image->assertRedirect(route('mature.confirmation'));
    $this->get(route('reader', [$this->series, '1']))->assertRedirect(route('mature.confirmation'));
})->with(['Editor', 'Uploader', 'Member', null]);
