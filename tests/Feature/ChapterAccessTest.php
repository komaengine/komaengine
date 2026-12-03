<?php

use App\Community\CommentSpamGuard;
use App\Engine\Analytics\CommunityAnalyticsEvent;
use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use App\Livewire\Admin\Extensions;
use App\Models\Chapter;
use App\Models\Comment;
use App\Models\Page;
use App\Models\Series;
use App\Models\User;
use App\Publishing\ChapterAccess;
use App\Publishing\ChapterAccessDecision;
use App\Support\Facades\Hook;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Fixtures\Plugins\ChapterGatePlugin;

// Loaded here so each test can reset its call log; booting the plugin then
// finds the class already defined.
require_once __DIR__.'/../Fixtures/plugins/chapter-gate/chapter-gate.php';

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    Storage::fake('media');

    $this->series = Series::create([
        'title' => 'Gated Pages',
        'slug' => 'gated-pages',
        'content_rating' => 'safe',
        'is_public' => true,
        'views' => 5,
    ]);
    $this->chapter = Chapter::create([
        'series_id' => $this->series->id,
        'number' => 1,
        'status' => Chapter::STATUS_PUBLISHED,
        'published_at' => now()->subMinute(),
        'views' => 2,
    ]);
    $this->pages = collect([1, 2])->map(fn (int $order) => Page::create([
        'chapter_id' => $this->chapter->id,
        'sort_order' => $order,
        'image_path' => "pages/gated-{$order}.jpg",
    ]));
    $this->draft = Chapter::create([
        'series_id' => $this->series->id,
        'number' => 2,
        'status' => Chapter::STATUS_DRAFT,
    ]);
    $this->draftPage = Page::create([
        'chapter_id' => $this->draft->id,
        'sort_order' => 1,
        'image_path' => 'pages/draft.jpg',
    ]);
    foreach (['pages/gated-1.jpg', 'pages/gated-2.jpg', 'pages/draft.jpg'] as $file) {
        Storage::disk('media')->put($file, 'page-bytes');
    }

    $this->member = User::factory()->create();
    $this->member->assignRole('Member');
    $this->editor = User::factory()->create();
    $this->editor->assignRole('Editor');

    ChapterGatePlugin::$calls = [];
});

/** Boots the chapter-gate fixture plugin, answering `chapter.access` in the given mode. */
function enableChapterGate(string $mode): void
{
    config()->set('koma.paths.plugins', base_path('tests/Fixtures/plugins'));
    config()->set('testing.chapter_gate', $mode);
    app(Settings::class)->set('enabled_plugins', ['chapter-gate']);
    app()->forgetInstance(PluginManager::class);
    app(PluginManager::class)->boot();
}

function readerUrl(Chapter $chapter): string
{
    return route('reader', [$chapter->series, $chapter->displayNumber()]);
}

/** @return array<string, string> */
function chapterCommentPayload(string $body): array
{
    $minimum = (int) config('koma.comments.minimum_submit_seconds', 2);

    return [
        'body' => $body,
        'comment_proof' => app(CommentSpamGuard::class)->issueToken(now()->subSeconds($minimum + 1)),
    ];
}

test('without a chapter.access callback core alone decides, as in 1.1.0', function () {
    $access = app(ChapterAccess::class);

    foreach ([ChapterAccess::READER, ChapterAccess::MEDIA, ChapterAccess::COMMENT] as $context) {
        expect($access->decide($this->chapter, null, $context)->allowed())->toBeTrue();

        $draft = $access->decide($this->draft, $this->member, $context);
        expect($draft->deniedByCore())->toBeTrue()
            ->and($draft->reason())->toBe(ChapterAccessDecision::UNPUBLISHED);
    }

    expect($access->decide($this->draft, $this->editor, ChapterAccess::MEDIA)->allowed())->toBeTrue()
        ->and($access->decide($this->draft, $this->editor, ChapterAccess::READER)->deniedByCore())->toBeTrue()
        ->and($access->decide($this->draft, $this->editor, ChapterAccess::COMMENT)->deniedByCore())->toBeTrue()
        ->and(fn () => $access->decide($this->chapter, null, 'feed'))->toThrow(InvalidArgumentException::class);

    $this->get(readerUrl($this->chapter))->assertOk()->assertSee($this->pages[0]->url(), false);
    $this->get($this->pages[0]->url())->assertOk();
    $this->get(readerUrl($this->draft))->assertNotFound();
    $this->actingAs($this->editor)->get($this->draftPage->url())->assertOk();
});

test('a plugin denial locks the reader before any page URL, counter, hook, or analytics event', function () {
    enableChapterGate('guests');
    $fired = [];
    Hook::addAction('reader.view', function () use (&$fired): void {
        $fired[] = 'reader.view';
    });
    Hook::addAction('analytics.event', function (CommunityAnalyticsEvent $event) use (&$fired): void {
        $fired[] = 'analytics.event';
    });

    $response = $this->get(readerUrl($this->chapter))
        ->assertForbidden()
        ->assertHeader('X-Robots-Tag', 'noindex')
        ->assertDontSee('/pages/', false)
        ->assertDontSee('readerConfig', false);

    foreach ($this->pages as $page) {
        $response->assertDontSee($page->url(), false);
        $this->get($page->url())->assertNotFound()->assertDontSee('page-bytes');
    }

    expect($fired)->toBe([])
        ->and($this->chapter->fresh()->views)->toBe(2)
        ->and($this->series->fresh()->views)->toBe(5)
        ->and(collect(ChapterGatePlugin::$calls)->pluck('context')->unique()->sort()->values()->all())
        ->toBe([ChapterAccess::MEDIA, ChapterAccess::READER]);

    $decision = app(ChapterAccess::class)->decide($this->chapter, null, ChapterAccess::READER);
    expect($decision->denied())->toBeTrue()
        ->and($decision->deniedByCore())->toBeFalse()
        ->and($decision->deniedBy())->toBe('chapter-gate')
        ->and($decision->reason())->toBe('sign_in_required');
});

test('a denial for one viewer does not affect another', function () {
    enableChapterGate('guests');

    $this->get(readerUrl($this->chapter))->assertForbidden();
    $this->actingAs($this->member)
        ->get(readerUrl($this->chapter))
        ->assertOk()
        ->assertSee($this->pages[1]->url(), false);
    $this->actingAs($this->member)->get($this->pages[1]->url())->assertOk();

    auth()->logout();
    $this->get($this->pages[1]->url())->assertNotFound();
    $this->get(readerUrl($this->chapter))->assertForbidden();

    expect($this->chapter->fresh()->views)->toBe(3);
});

test('comments on a denied chapter cannot be posted, edited, deleted, or reported', function () {
    $own = $this->chapter->comments()->create([
        'user_id' => $this->member->id,
        'body' => 'Written before the lock',
        'status' => Comment::STATUS_APPROVED,
    ]);
    $other = $this->chapter->comments()->create([
        'user_id' => $this->editor->id,
        'body' => 'Someone else',
        'status' => Comment::STATUS_APPROVED,
    ]);
    enableChapterGate('everyone');

    $this->actingAs($this->member)
        ->post(route('comments.chapter.store', [$this->series, $this->chapter->number]), chapterCommentPayload('Locked post'))
        ->assertNotFound();
    $this->actingAs($this->member)
        ->patch(route('comments.update', [$this->series, $own]), ['body' => 'Locked edit'])
        ->assertNotFound();
    $this->actingAs($this->member)
        ->delete(route('comments.destroy', [$this->series, $own]))
        ->assertNotFound();
    $this->actingAs($this->member)
        ->post(route('comments.reports.store', [$this->series, $other]), ['report_reason' => 'spam'])
        ->assertNotFound();

    expect($this->chapter->comments()->count())->toBe(2)
        ->and($own->fresh()->body)->toBe('Written before the lock')
        ->and($own->fresh()->trashed())->toBeFalse()
        ->and($other->reports()->count())->toBe(0)
        ->and(collect(ChapterGatePlugin::$calls)->pluck('context')->unique()->values()->all())
        ->toBe([ChapterAccess::COMMENT]);
});

test('a plugin cannot open a chapter core denies, and is not asked', function () {
    enableChapterGate('allow');

    $this->get(readerUrl($this->draft))->assertNotFound();
    $this->actingAs($this->member)->get($this->draftPage->url())->assertNotFound();
    $this->actingAs($this->member)
        ->post(route('comments.chapter.store', [$this->series, $this->draft->number]), chapterCommentPayload('Draft leak'))
        ->assertNotFound();

    expect(ChapterGatePlugin::$calls)->toBe([])
        ->and($this->draft->comments()->count())->toBe(0);

    $this->actingAs($this->editor)->get($this->draftPage->url())->assertOk();
    expect(ChapterGatePlugin::$calls)->toHaveCount(1);
});

test('a later callback cannot reopen a chapter an earlier callback denied', function () {
    $asked = [];
    Hook::addFilter('chapter.access', function (ChapterAccessDecision $decision) use (&$asked) {
        $asked[] = 'first';

        return $decision->deny('members_only');
    }, 5);
    Hook::addFilter('chapter.access', function () use (&$asked) {
        $asked[] = 'second';

        return ChapterAccessDecision::allow();
    }, 20);

    $decision = app(ChapterAccess::class)->decide($this->chapter, $this->member, ChapterAccess::READER);

    expect($decision->denied())->toBeTrue()
        ->and($decision->reason())->toBe('members_only')
        ->and($decision->deniedBy())->toBe('unknown')
        ->and($asked)->toBe(['first']);
});

test('a throwing callback fails closed, is reported, and is shown on the Plugins screen', function () {
    Exceptions::fake();
    enableChapterGate('throw');

    $this->get(readerUrl($this->chapter))->assertForbidden()->assertDontSee('/pages/', false);
    $this->get($this->pages[0]->url())->assertNotFound();

    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'Intentional chapter access failure.');

    $plugins = app(PluginManager::class);
    expect($plugins->isEnabled('chapter-gate'))->toBeTrue()
        ->and($plugins->failures()['chapter-gate']['stage'])->toBe('chapter access')
        ->and($plugins->failures()['chapter-gate']['message'])->toBe('Intentional chapter access failure.')
        ->and(app(ChapterAccess::class)->decide($this->chapter, $this->member, ChapterAccess::MEDIA)->reason())
        ->toBe(ChapterAccessDecision::PLUGIN_ERROR);

    $admin = User::factory()->create();
    $admin->assignRole('Administrator');
    Livewire::actingAs($admin)
        ->test(Extensions::class, ['tab' => 'plugins'])
        ->assertSee('Failed during chapter access')
        ->assertSee('Intentional chapter access failure.')
        ->assertDontSee('Disabled after chapter access failure');
});

test('a callback that returns something other than a decision fails closed', function () {
    Exceptions::fake();
    enableChapterGate('garbage');

    $this->actingAs($this->member)->get(readerUrl($this->chapter))->assertForbidden();

    expect(app(PluginManager::class)->failures()['chapter-gate']['message'])
        ->toContain('returned bool instead of a ChapterAccessDecision');
});

test('a reason code must be a lowercase identifier', function (string $reason) {
    expect(fn () => ChapterAccessDecision::allow()->deny($reason))->toThrow(InvalidArgumentException::class);
})->with(['', 'Members only', 'sign-in', '1st', str_repeat('a', 65)]);

test('a denial keeps the denying plugin\'s message, trimmed, and core\'s denials carry none', function () {
    config()->set('testing.chapter_gate_message', "  Patrons read this chapter first.\n");
    enableChapterGate('everyone');
    $later = [];
    Hook::addFilter('chapter.access', function (ChapterAccessDecision $decision) use (&$later) {
        $later[] = $decision;

        return $decision->deny('other_reason', 'Another plugin\'s words.');
    }, 50);

    foreach ([ChapterAccess::READER, ChapterAccess::MEDIA, ChapterAccess::COMMENT] as $context) {
        $decision = app(ChapterAccess::class)->decide($this->chapter, $this->member, $context);

        expect($decision->reason())->toBe('members_only')
            ->and($decision->deniedBy())->toBe('chapter-gate')
            ->and($decision->message())->toBe('Patrons read this chapter first.');
    }

    expect($later)->toBe([])
        ->and(app(ChapterAccess::class)->decide($this->draft, $this->member, ChapterAccess::READER)->message())->toBeNull()
        ->and(ChapterAccessDecision::allow()->message())->toBeNull()
        ->and(ChapterAccessDecision::allow()->deny('members_only')->message())->toBeNull()
        ->and(ChapterAccessDecision::allow()->deny('members_only', str_repeat('あ', 300))->message())->toBe(str_repeat('あ', 300));
});

test('a locked page message must be 1-300 characters', function (string $message) {
    expect(fn () => ChapterAccessDecision::allow()->deny('members_only', $message))->toThrow(InvalidArgumentException::class);
})->with(['empty' => '', 'blank' => " \n ", 'too long' => str_repeat('a', 301)]);

test('a callback that words its denial badly fails closed', function () {
    Exceptions::fake();
    config()->set('testing.chapter_gate_message', str_repeat('a', 301));
    enableChapterGate('everyone');

    $decision = app(ChapterAccess::class)->decide($this->chapter, $this->member, ChapterAccess::READER);

    expect($decision->reason())->toBe(ChapterAccessDecision::PLUGIN_ERROR)
        ->and($decision->message())->toBeNull()
        ->and(app(PluginManager::class)->failures()['chapter-gate']['message'])
        ->toBe('A chapter access message must be 1-300 characters of plain text.');
    Exceptions::assertReported(InvalidArgumentException::class);
});
