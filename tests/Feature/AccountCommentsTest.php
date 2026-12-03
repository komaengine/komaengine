<?php

use App\Engine\Settings\Settings;
use App\Models\Chapter;
use App\Models\Comment;
use App\Models\Series;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    app(Settings::class)->set('installed_at', now()->toIso8601String());

    $this->series = Series::create(['title' => 'Harbor Lights', 'slug' => 'harbor-lights', 'content_rating' => 'safe', 'is_public' => true]);
    $this->chapter = Chapter::create([
        'series_id' => $this->series->id, 'number' => 3, 'title' => 'Low Tide',
        'status' => Chapter::STATUS_PUBLISHED, 'published_at' => now()->subDay(),
    ]);

    $this->readerA = User::factory()->create(['name' => 'Reader A']);
    $this->readerA->assignRole('Member');
    $this->readerB = User::factory()->create(['name' => 'Reader B']);
    $this->readerB->assignRole('Member');
});

/** A comment by `$user` on `$on`, posted `$minutesAgo` minutes ago. */
function accountComment(User $user, Series|Chapter $on, string $body, int $minutesAgo = 1, string $status = Comment::STATUS_APPROVED): Comment
{
    $comment = $on->comments()->create(['user_id' => $user->id, 'body' => $body, 'status' => $status]);
    $comment->forceFill(['created_at' => now()->subMinutes($minutesAgo)])->save();

    return $comment;
}

test('the account page lists the reader\'s ten newest comments with where, when, status, and a thread link', function () {
    foreach (range(1, 12) as $n) {
        accountComment($this->readerA, $this->series, "Series note {$n}", minutesAgo: 100 - $n);
    }
    accountComment($this->readerA, $this->chapter, 'Chapter note newest', minutesAgo: 0, status: Comment::STATUS_PENDING);

    $response = $this->actingAs($this->readerA)->get('/account')->assertOk();

    $response->assertSeeInOrder(['Your comments', 'View all', 'Chapter note newest', 'Harbor Lights · Chapter 3', 'Pending review', 'Series note 12', 'Harbor Lights', 'Published'])
        ->assertSee('href="'.route('account.comments').'"', false)
        ->assertSee('href="'.route('reader', [$this->series, '3']).'#comments"', false)
        ->assertSee('href="'.route('series.show', $this->series).'#comments"', false)
        ->assertSee('Series note 4')
        ->assertDontSee('Series note 3<', false)
        ->assertDontSee('Series note 1<', false);

    expect(substr_count($response->getContent(), 'class="account-comment"'))->toBe(10);
});

test('a reader never sees another reader\'s comments', function () {
    accountComment($this->readerA, $this->series, 'Written by A');
    accountComment($this->readerB, $this->series, 'Written by B');

    $this->actingAs($this->readerA)->get('/account')->assertSee('Written by A')->assertDontSee('Written by B');
    $this->actingAs($this->readerA)->get('/account/comments')->assertSee('Written by A')->assertDontSee('Written by B');
    $this->actingAs($this->readerB)->get('/account')->assertSee('Written by B')->assertDontSee('Written by A');
});

test('deleted comments are left out and an empty list says so', function () {
    accountComment($this->readerA, $this->series, 'Soon deleted')->delete();

    $this->actingAs($this->readerA)
        ->get('/account')
        ->assertDontSee('Soon deleted')
        ->assertSee('You have not posted any comments yet.');
});

test('comment excerpts are escaped plain text', function () {
    accountComment($this->readerA, $this->series, '<img src=x onerror=alert(1)> hello');

    $this->actingAs($this->readerA)
        ->get('/account')
        ->assertDontSee('<img src=x', false)
        ->assertSee('&lt;img src=x onerror=alert(1)&gt; hello', false);
});

test('rejected and hidden comments show as not approved', function () {
    accountComment($this->readerA, $this->series, 'Rejected one', status: Comment::STATUS_REJECTED);
    accountComment($this->readerA, $this->series, 'Hidden one', status: Comment::STATUS_HIDDEN);

    $response = $this->actingAs($this->readerA)->get('/account');

    expect(substr_count($response->getContent(), 'Not approved'))->toBe(2);
});

test('a series the reader can no longer see shows no title or link', function () {
    $private = Series::create(['title' => 'Secret Draft Series', 'slug' => 'secret-draft', 'content_rating' => 'safe', 'is_public' => false]);
    $privateChapter = Chapter::create(['series_id' => $private->id, 'number' => 1, 'status' => Chapter::STATUS_PUBLISHED, 'published_at' => now()->subDay()]);
    accountComment($this->readerA, $private, 'On the series');
    accountComment($this->readerA, $privateChapter, 'On its chapter');

    $this->actingAs($this->readerA)
        ->get('/account/comments')
        ->assertSee('On the series')
        ->assertSee('On its chapter')
        ->assertDontSee('Secret Draft Series')
        ->assertDontSee('secret-draft')
        ->assertSee('A page that is no longer available');

    // Staff who edit series may still see it, as on the series page itself.
    $editor = User::factory()->create();
    $editor->assignRole('Administrator');
    accountComment($editor, $private, 'Editor note');

    $this->actingAs($editor)
        ->get('/account/comments')
        ->assertSee('Secret Draft Series')
        ->assertSee('href="'.route('series.show', $private).'#comments"', false);
});

test('a comment on an unavailable chapter links to its series', function () {
    $draft = Chapter::create(['series_id' => $this->series->id, 'number' => 4, 'status' => Chapter::STATUS_DRAFT]);
    accountComment($this->readerA, $draft, 'On a pulled chapter');

    $this->actingAs($this->readerA)
        ->get('/account')
        ->assertSee('On a pulled chapter')
        ->assertSee('href="'.route('series.show', $this->series).'"', false)
        ->assertDontSee(route('reader', [$this->series, '4']), false)
        ->assertDontSee('Chapter 4');
});

test('a comment whose chapter was removed shows no link', function () {
    $gone = Chapter::create(['series_id' => $this->series->id, 'number' => 9, 'status' => Chapter::STATUS_PUBLISHED, 'published_at' => now()->subDay()]);
    accountComment($this->readerA, $gone, 'Chapter later removed');
    DB::table('chapters')->where('id', $gone->id)->delete();

    $this->actingAs($this->readerA)
        ->get('/account')
        ->assertOk()
        ->assertSee('Chapter later removed')
        ->assertSee('A page that is no longer available');
});

test('the full list pages through every comment, twenty to a page', function () {
    foreach (range(1, 23) as $n) {
        accountComment($this->readerA, $this->series, sprintf('Paged note %02d', $n), minutesAgo: 100 - $n);
    }

    $first = $this->actingAs($this->readerA)->get('/account/comments')->assertOk();
    expect(substr_count($first->getContent(), 'class="account-comment"'))->toBe(20);
    $first->assertSee('23 comments')
        ->assertSee('Paged note 23')
        ->assertDontSee('Paged note 03')
        ->assertSee('/account/comments?page=2', false)
        ->assertSee('<meta name="robots" content="noindex">', false);

    $second = $this->actingAs($this->readerA)->get('/account/comments?page=2')->assertOk();
    expect(substr_count($second->getContent(), 'class="account-comment"'))->toBe(3);
    $second->assertSee('Paged note 01')->assertDontSee('Paged note 04');
});

test('the comment lists load their threads eagerly, so queries do not grow with comments', function () {
    $queriesFor = function (string $url): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->readerA)->get($url)->assertOk();
        // Each settings read probes for the settings table, as on every
        // page; count only the queries that load data.
        $count = collect(DB::getQueryLog())->reject(fn (array $query) => str_contains($query['query'], 'sqlite_master'))->count();
        DB::disableQueryLog();

        return $count;
    };

    accountComment($this->readerA, $this->series, 'Only one');
    accountComment($this->readerA, $this->chapter, 'And one more');
    // Warm the settings, role, and permission caches first.
    $queriesFor('/account');
    $queriesFor('/account/comments');
    $few = [$queriesFor('/account'), $queriesFor('/account/comments')];

    foreach (range(1, 8) as $n) {
        $series = Series::create(['title' => "Series {$n}", 'slug' => "series-{$n}", 'content_rating' => 'safe', 'is_public' => true]);
        $chapter = Chapter::create(['series_id' => $series->id, 'number' => 1, 'status' => Chapter::STATUS_PUBLISHED, 'published_at' => now()->subDay()]);
        accountComment($this->readerA, $series, "On series {$n}");
        accountComment($this->readerA, $chapter, "On chapter {$n}");
    }
    $many = [$queriesFor('/account'), $queriesFor('/account/comments')];

    expect($many)->toBe($few);
});
