<?php

use App\Engine\Plugins\PluginManager;
use App\Engine\Settings\Settings;
use App\Livewire\Admin\Chapters\Pages;
use App\Livewire\Admin\MyUploads;
use App\Models\Chapter;
use App\Models\ChapterHistoryEntry;
use App\Models\Comment;
use App\Models\Page;
use App\Models\Series;
use App\Models\User;
use App\Publishing\ChapterAccess;
use App\Publishing\ChapterDeletionService;
use App\Publishing\ChapterPageService;
use App\Publishing\ChapterReview;
use App\Support\Facades\Hook;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\View;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

/*
 * What the person who uploaded a chapter may do with it before readers see it
 * (docs/team-review.md): the whole grid of people, states, and visibility.
 */

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    // In the past: Livewire deletes temporary uploads older than a day.
    $this->travelTo(CarbonImmutable::parse('2026-07-20 12:00:00 UTC'));
    Storage::fake('media');
    app(Settings::class)->set(ChapterReview::SETTING, true);
    $this->review = app(ChapterReview::class);

    $this->person = function (string $role, string $name): User {
        $user = User::factory()->create(['name' => $name]);
        $user->assignRole($role);

        return $user;
    };
    $this->owner = ($this->person)('Uploader', 'Uma Uploader');
    $this->other = ($this->person)('Uploader', 'Otto Other');
    $this->editor = ($this->person)('Editor', 'Edie Editor');
    $this->member = ($this->person)('Member', 'Mel Member');
    $this->people = ['owner' => $this->owner, 'other' => $this->other, 'editor' => $this->editor, 'member' => $this->member, 'guest' => null];

    $this->series = Series::create(['title' => 'Harbor Lights', 'status' => 'ongoing', 'is_public' => true, 'content_rating' => 'safe'])->fresh();

    // A chapter with three stored pages, uploaded by the owner.
    $this->chapter = function (string $state = 'draft', int $number = 1, ?User $by = null): Chapter {
        $by ??= $this->owner;
        $chapter = $this->series->chapters()->make(['number' => $number, 'status' => Chapter::STATUS_DRAFT]);
        $chapter->forceFill(['uploaded_by' => $by->id])->save();
        foreach ([1, 2, 3] as $order) {
            $path = "pages/{$number}-{$order}.jpg";
            Storage::disk('media')->put($path, "bytes-{$number}-{$order}");
            Page::create(['chapter_id' => $chapter->id, 'sort_order' => $order, 'image_path' => $path]);
        }

        match ($state) {
            'draft' => null,
            'submitted' => $this->review->submit($chapter, $by),
            'returned' => $this->review->returnWithNote($this->review->submit($chapter, $by), $this->editor, "Page 2 is <b>upside down</b>.\nPlease rescan it."),
            'returned, then withdrawn' => $this->review->withdraw($this->review->submit($this->review->returnWithNote($this->review->submit($chapter, $by), $this->editor, 'Rescan it.'), $by), $by),
            'scheduled' => $chapter->scheduleFor(now()->addDay()),
            'published' => $chapter->publish(),
            // An editor took these back, so they are drafts again.
            'unpublished' => [$chapter->publish(), $chapter->unpublish()],
            'unscheduled' => [$chapter->scheduleFor(now()->addDay()), $chapter->unpublish()],
        };

        return $chapter->fresh();
    };

    $this->as = function (?User $user) {
        auth()->logout();
        if ($user) {
            $this->actingAs($user);
        }

        return $this;
    };
    $this->order = fn (Chapter $chapter): array => Page::where('chapter_id', $chapter->id)->orderBy('sort_order')->pluck('id')->all();
    $this->previewUrl = fn (Chapter $chapter): string => route('admin.series.chapters.preview', [$this->series, $chapter]);
    $this->managerUrl = fn (Chapter $chapter): string => route('admin.series.chapters.pages', [$this->series, $chapter]);
});

dataset('states', ['draft', 'submitted', 'returned', 'scheduled', 'published', 'unpublished', 'unscheduled']);
dataset('visibility', ['public series' => [true], 'private series' => [false]]);

test('only editors and its uploader open a chapter, and its uploader only while it is a draft', function (string $state, bool $public) {
    $this->series->update(['is_public' => $public]);
    $chapter = ($this->chapter)($state);
    $page = $chapter->pages()->first();
    $isDraft = $chapter->status === Chapter::STATUS_DRAFT;

    $seen = [];
    foreach ($this->people as $name => $user) {
        ($this->as)($user);
        $seen[$name] = [
            'manager' => $this->get(($this->managerUrl)($chapter))->getStatusCode(),
            'preview' => $this->get(($this->previewUrl)($chapter))->getStatusCode(),
            'media' => $this->get($page->url())->getStatusCode(),
        ];
    }

    $readable = $public && $state === 'published' ? 200 : 404;
    expect($seen)->toBe([
        'owner' => ['manager' => $isDraft ? 200 : 403, 'preview' => $isDraft ? 200 : 403, 'media' => $isDraft ? 200 : $readable],
        'other' => ['manager' => 403, 'preview' => 403, 'media' => $readable],
        'editor' => ['manager' => 200, 'preview' => 200, 'media' => 200],
        'member' => ['manager' => 403, 'preview' => 403, 'media' => $readable],
        'guest' => ['manager' => 302, 'preview' => 302, 'media' => $readable],
    ]);
})->with('states')->with('visibility');

test('only editors and its uploader change a chapter, its uploader not while it is in review, and deletes only what never went out', function (string $state, bool $public) {
    $this->series->update(['is_public' => $public]);
    $ownerMay = in_array($state, ['draft', 'returned', 'unpublished', 'unscheduled'], true);
    $tookBack = in_array($state, ['unpublished', 'unscheduled'], true);
    $number = 0;

    foreach ($this->people as $name => $user) {
        $may = $name === 'editor' || ($name === 'owner' && $ownerMay);
        $mayDelete = $may && ($name === 'editor' || ! $tookBack);
        $chapter = ($this->chapter)($state, ++$number);
        $before = ($this->order)($chapter);

        // The page manager's own actions, for whoever gets that far.
        ($this->as)($user);
        $manager = Livewire::test(Pages::class, ['series' => $this->series, 'chapter' => $chapter]);
        if ($user === null || ! $user->can('open', $chapter)) {
            $manager->assertForbidden();
        } else {
            $manager->call('movePage', $before[0], 'later');
            $may ? $manager->assertOk() : $manager->assertForbidden();
        }
        expect(($this->order)($chapter))->toBe($may ? [$before[1], $before[0], $before[2]] : $before, "{$name} reorders a {$state} chapter");

        if ($user === null) {
            continue;
        }

        // And the services, which ask again.
        $refused = 0;
        foreach ([
            fn () => app(ChapterPageService::class)->reorder($chapter, $before, $user),
            fn () => app(ChapterPageService::class)->replace($chapter, Page::find($before[0]), UploadedFile::fake()->image('new.jpg', 80, 120), $user),
            fn () => app(ChapterPageService::class)->delete($chapter, Page::find($before[2]), $user),
            fn () => app(ChapterDeletionService::class)->delete($chapter, $user),
        ] as $change) {
            try {
                $change();
            } catch (AuthorizationException) {
                $refused++;
            }
        }

        expect($refused)->toBe(match (true) {
            $mayDelete => 0, $may => 1, default => 4
        }, "{$name} changes a {$state} chapter")
            ->and(Chapter::whereKey($chapter->id)->exists())->toBe(! $mayDelete);

        if ($may && ! $mayDelete) {
            // One page deleted, one replaced, and the chapter is still there.
            expect(Page::where('chapter_id', $chapter->id)->count())->toBe(2);
            app(ChapterDeletionService::class)->delete($chapter);

            continue;
        }

        // Refused changes leave no file behind, and take none away.
        expect(collect(Storage::disk('media')->allFiles())->filter(fn (string $file) => str_starts_with($file, "pages/{$number}-"))->count())->toBe($may ? 0 : 3)
            ->and(Storage::disk('media')->allFiles("pages/{$this->series->id}"))->toBe([]);
    }
})->with('states')->with('visibility');

test('someone who may no longer upload loses their drafts', function () {
    $this->series->update(['is_public' => false]);
    $chapter = ($this->chapter)('returned');
    $page = $chapter->pages()->first();
    $this->owner->syncRoles(['Moderator']);
    $this->actingAs($this->owner->fresh());

    $this->get(($this->managerUrl)($chapter))->assertForbidden();
    $this->get(($this->previewUrl)($chapter))->assertForbidden();
    $this->get($page->url())->assertNotFound();
    $this->get(route('admin.uploads'))->assertForbidden();
    expect(fn () => app(ChapterDeletionService::class)->delete($chapter, $this->owner->fresh()))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->review->submit($chapter, $this->owner->fresh()))->toThrow(AuthorizationException::class);
});

test('a chapter without a recorded uploader is nobody\'s draft', function () {
    $chapter = ($this->chapter)();
    $chapter->forceFill(['uploaded_by' => null])->save();

    $this->actingAs($this->owner)->get(($this->previewUrl)($chapter))->assertForbidden();
    $this->get($chapter->pages()->first()->url())->assertNotFound();
    expect($chapter->isDraftOf(null))->toBeFalse();
});

test('an own draft opens nothing else in a private series', function () {
    Storage::disk('media')->put('covers/harbor.jpg', 'cover');
    $this->series->update(['is_public' => false, 'cover_path' => 'covers/harbor.jpg']);
    $own = ($this->chapter)('draft', 1);
    $theirs = ($this->chapter)('draft', 2, $this->other);
    $published = ($this->chapter)('published', 3);
    $foreignPage = $theirs->pages()->first();
    $this->actingAs($this->owner);

    $this->get(route('series.show', $this->series))->assertNotFound();
    $this->get(route('media.series', [$this->series, 'cover']))->assertNotFound();
    $this->get(route('reader', [$this->series, 1]))->assertNotFound();
    $this->get(route('reader', [$this->series, 3]))->assertNotFound();
    $this->get(route('browse', ['q' => 'Harbor']))->assertOk()->assertDontSee('Harbor Lights');
    $this->get($published->pages()->first()->url())->assertNotFound();
    // Another chapter's page, addressed through their own draft.
    $this->get(route('media.page', [$this->series, $own, $foreignPage]))->assertNotFound();
    $this->post(route('comments.chapter.store', [$this->series, $own->number]), ['body' => 'Hello'])->assertNotFound();

    $this->get($own->pages()->first()->url())->assertOk()
        ->assertHeader('Cache-Control', 'max-age=0, no-store, private');
});

test('a plugin restricts readers, not a draft\'s uploader, and one that fails closes everything', function () {
    $draft = ($this->chapter)('draft', 1);
    $published = ($this->chapter)('published', 2);
    $asked = [];
    Hook::addFilter('chapter.access', function ($decision, Chapter $chapter, ?User $viewer) use (&$asked) {
        $asked[] = [$chapter->displayNumber(), $viewer?->name];

        return $decision->deny('members_only');
    });

    $this->actingAs($this->owner);
    $this->get($draft->pages()->first()->url())->assertOk();
    $this->get(($this->previewUrl)($draft))->assertOk();
    expect($asked)->toBe([]);

    // Published, it is a chapter like any other to them.
    $this->get($published->pages()->first()->url())->assertNotFound();
    expect($asked)->toBe([['2', 'Uma Uploader']]);

    // An editor is still asked about, as before, and is told why nothing shows.
    ($this->as)($this->editor)->get(($this->previewUrl)($draft))->assertForbidden()->assertSee('A plugin has closed this chapter');

    config()->set('koma.paths.plugins', base_path('tests/Fixtures/plugins'));
    config()->set('testing.gatekeeper_fails', 'register');
    app(Settings::class)->set('enabled_plugins', ['gatekeeper']);
    app()->forgetInstance(PluginManager::class);
    app()->forgetInstance(ChapterAccess::class);
    app(PluginManager::class)->boot();
    expect(app(PluginManager::class)->failedGuards())->toHaveKey('gatekeeper');

    ($this->as)($this->owner)->get($draft->pages()->first()->url())->assertNotFound();
    $this->get(($this->previewUrl)($draft))->assertForbidden();
});

test('the preview is the theme\'s reader and counts nothing', function (string $theme) {
    app(Settings::class)->setMany(['active_theme' => $theme, 'community_ads_enabled' => true]);
    $fired = [];
    foreach (['reader.view', 'analytics.event'] as $hook) {
        Hook::addAction($hook, function () use (&$fired, $hook) {
            $fired[] = $hook;
        });
    }
    Hook::addFilter('monetization.slot', function () use (&$fired) {
        $fired[] = 'monetization.slot';

        return new HtmlString('<p>An advertisement</p>');
    });
    $draft = ($this->chapter)('draft', 1);
    $published = ($this->chapter)('published', 2);

    $response = $this->actingAs($this->owner)->get(($this->previewUrl)($draft))->assertOk()
        ->assertHeader('X-Robots-Tag', 'noindex')
        ->assertSee('data-testid="chapter-preview-bar"', false)
        ->assertSee('Hidden from readers.')
        ->assertSee('/theme-assets/theme.css?theme='.$theme, false)
        ->assertDontSee('id="comments"', false)
        ->assertDontSee('#comments', false)
        ->assertDontSee('An advertisement')
        // Their way back is the page manager, not a series page they may not open.
        ->assertSee('href="'.($this->managerUrl)($draft).'" aria-label="Back to pages"', false)
        ->assertDontSee('href="'.route('series.show', $this->series).'"', false);

    expect(explode(', ', $response->headers->get('Cache-Control')))->toEqualCanonicalizing(['private', 'no-store']);
    foreach ($draft->pages as $page) {
        $response->assertSee($page->url(), false);
    }

    ($this->as)($this->editor)->get(($this->previewUrl)($published))->assertOk()
        ->assertSee('Not counted as a view.');

    expect($fired)->toBe([])
        ->and([$draft->fresh()->views, $published->fresh()->views, $this->series->fresh()->views])->toBe([0, 0, 0]);

    // The reader itself has no bar, still counts, and still has its discussion and ads.
    $this->get(route('reader', [$this->series, 2]))->assertOk()
        ->assertDontSee('koma-preview-bar')
        ->assertSee('id="comments"', false)
        ->assertSee('href="'.route('series.show', $this->series).'" aria-label="Back to Harbor Lights"', false);
    expect(array_values(array_unique($fired)))->toBe(['reader.view', 'analytics.event', 'monetization.slot'])
        ->and($published->fresh()->views)->toBe(1);
})->with(['aozora', 'kasai', 'sumi', 'tankobon']);

test('a theme that knows nothing of previews still shows the bar and no ads', function () {
    app(Settings::class)->set('community_ads_enabled', true);
    Hook::addFilter('monetization.slot', fn () => new HtmlString('<p>An advertisement</p>'));
    $views = sys_get_temp_dir().'/koma-reader-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($views);
    File::put($views.'/reader.blade.php', '<html><BODY class="mine" data-a="1"><x-community-slot zone="reader" /><p>{{ $comments->total() }} comments</p></BODY></html>');
    View::prependNamespace('theme', $views);

    try {
        $this->actingAs($this->owner)->get(($this->previewUrl)(($this->chapter)()))->assertOk()
            ->assertSee('0 comments')
            ->assertDontSee('An advertisement')
            ->assertSeeInOrder(['<BODY class="mine" data-a="1">', 'data-testid="chapter-preview-bar"', '0 comments'], false);
    } finally {
        File::deleteDirectory($views);
    }
});

test('a mature series asks for age confirmation before the preview, as its page images do', function () {
    $this->series->update(['content_rating' => 'mature']);
    $draft = ($this->chapter)();
    $this->actingAs($this->owner);

    $this->get(($this->previewUrl)($draft))->assertRedirect(route('mature.confirmation'));
    $this->post(route('mature.confirm'))->assertRedirect(parse_url(($this->previewUrl)($draft), PHP_URL_PATH));
    $this->get(($this->previewUrl)($draft))->assertOk();
    $this->get($draft->pages()->first()->url())->assertOk();
});

test('the page manager gives an uploader no way into the series editor', function () {
    $draft = ($this->chapter)('returned');
    $editorLink = 'href="'.route('admin.series.edit', $this->series).'"';

    $this->actingAs($this->owner)->get(($this->managerUrl)($draft))->assertOk()
        ->assertDontSee($editorLink, false)
        ->assertSee('Back to My Uploads')
        ->assertSee(($this->previewUrl)($draft))
        ->assertSee('Edie Editor asked for changes')
        ->assertSee('Page 2 is <b>upside down</b>.')
        ->assertSee('Replace selected image');

    ($this->as)($this->editor)->get(($this->managerUrl)($draft))->assertOk()
        ->assertSee($editorLink, false)
        ->assertDontSee('Back to My Uploads');
});

test('while it is in review an uploader sees its pages and can take it back', function () {
    $chapter = ($this->chapter)('submitted');
    $first = ($this->order)($chapter)[0];
    $manager = Livewire::actingAs($this->owner)->test(Pages::class, ['series' => $this->series, 'chapter' => $chapter])
        ->assertSee('This chapter is waiting for review')
        ->assertDontSee('Replace selected image')
        ->assertDontSee('Delete page')
        ->call('withdraw')
        ->assertHasNoErrors()
        ->assertDontSee('This chapter is waiting for review')
        ->assertSee('Replace selected image')
        ->call('movePage', $first, 'later')
        ->assertOk();

    expect($chapter->fresh()->review_state)->toBeNull()
        ->and(($this->order)($chapter)[1])->toBe($first);

    // Taken from under them: an editor publishes it while the page is open.
    $chapter = ($this->chapter)('submitted', 2);
    $manager = Livewire::actingAs($this->owner)->test(Pages::class, ['series' => $this->series, 'chapter' => $chapter]);
    $this->review->approve($chapter, $this->editor, null);
    $manager->call('withdraw')->assertForbidden();
    expect($chapter->fresh()->isPublished())->toBeTrue();
});

test('a change that arrives after a chapter was sent or published is refused', function (string $since) {
    $chapter = ($this->chapter)();
    $before = ($this->order)($chapter);
    // Both passed their first check while it was still a draft.
    $manager = Livewire::actingAs($this->owner)->test(Pages::class, ['series' => $this->series, 'chapter' => $chapter]);
    $list = Livewire::actingAs($this->owner)->test(MyUploads::class);

    $since === 'sent' ? $this->review->submit($chapter, $this->owner) : $chapter->fresh()->publish();

    $manager->call('deletePage', $before[0])->assertForbidden();
    $list->call('deleteDraft', $chapter->id)->assertOk()->assertSee('was not deleted');
    // The service is given the chapter as it was, and looks again.
    expect(fn () => app(ChapterPageService::class)->reorder($chapter, array_reverse($before), $this->owner))->toThrow(AuthorizationException::class)
        ->and(($this->order)($chapter))->toBe($before);
})->with(['sent', 'published']);

test('my uploads offers each draft what can be done with it', function () {
    $offered = function (string $state, ?User $by = null): array {
        static $number = 0;
        $by ??= $this->owner;
        $chapter = ($this->chapter)($state, ++$number, $by);
        $html = Livewire::actingAs($by)->test(MyUploads::class)->html();

        return array_values(array_filter(
            ['Open', 'Preview', 'Publish', 'Withdraw', 'Submit', 'Resubmit', 'Delete', 'Read'],
            fn (string $action) => str_contains($html, "aria-label=\"{$action} Harbor Lights, chapter {$chapter->displayNumber()}\""),
        ));
    };

    expect($offered('draft'))->toBe(['Open', 'Preview', 'Submit', 'Delete'])
        ->and($offered('submitted'))->toBe(['Open', 'Preview', 'Withdraw'])
        ->and($offered('returned'))->toBe(['Open', 'Preview', 'Resubmit', 'Delete'])
        ->and($offered('scheduled'))->toBe([])
        ->and($offered('published'))->toBe(['Read'])
        // Only an editor deletes what an editor took back.
        ->and($offered('unpublished'))->toBe(['Open', 'Preview', 'Submit'])
        ->and($offered('unscheduled'))->toBe(['Open', 'Preview', 'Submit'])
        // Someone who publishes for themselves is not sent to an editor.
        ->and($offered('draft', $this->editor))->toBe(['Open', 'Preview', 'Publish', 'Delete'])
        ->and($offered('unpublished', $this->editor))->toBe(['Open', 'Preview', 'Publish', 'Delete']);

    app(Settings::class)->set(ChapterReview::SETTING, false);
    expect($offered('draft'))->toBe(['Open', 'Preview', 'Publish', 'Delete'])
        ->and($offered('submitted'))->toBe(['Open', 'Preview', 'Withdraw'])
        ->and($offered('returned'))->toBe(['Open', 'Preview', 'Resubmit', 'Delete'])
        // Publishing it would undo what the editor did, so they ask.
        ->and($offered('returned, then withdrawn'))->toBe(['Open', 'Preview', 'Submit', 'Delete'])
        ->and($offered('unpublished'))->toBe(['Open', 'Preview', 'Submit'])
        ->and($offered('unscheduled'))->toBe(['Open', 'Preview', 'Submit']);
});

test('an uploader publishes a saved draft when nobody reviews their chapters', function () {
    app(Settings::class)->set(ChapterReview::SETTING, false);
    $chapter = ($this->chapter)();
    $heard = [];
    foreach (['chapter.saved', 'chapter.published'] as $hook) {
        Hook::addAction($hook, function (Chapter $chapter) use (&$heard, $hook): void {
            $heard[] = [$hook, $chapter->status];
        });
    }

    Livewire::actingAs($this->owner)->test(MyUploads::class)
        ->call('publish', $chapter->id)
        ->assertSet('noticeIsError', false)
        ->assertSee('Chapter 1 was published.')
        ->assertSee('Read Harbor Lights, chapter 1"', false);

    $entry = $chapter->refresh()->history()->first();
    expect($chapter->isPublished())->toBeTrue()
        ->and($chapter->published_at->equalTo(now()))->toBeTrue()
        ->and([$entry->action, $entry->user_id])->toBe([ChapterHistoryEntry::PUBLISHED, $this->owner->id])
        ->and($heard)->toBe([['chapter.saved', 'published'], ['chapter.published', 'published']]);
    ($this->as)(null)->get($chapter->pages()->first()->url())->assertOk();
});

test('publishing from my uploads goes around neither an editor nor the review', function (bool $on, string $state, string $whose) {
    app(Settings::class)->set(ChapterReview::SETTING, $on);
    $chapter = ($this->chapter)($state, 1, $whose === 'theirs' ? $this->other : $this->owner);
    $before = $chapter->getAttributes();
    $entries = $chapter->history()->count();

    Livewire::actingAs($this->owner)->test(MyUploads::class)
        ->call('publish', $chapter->id)->assertOk()->assertSet('noticeIsError', true);
    expect(fn () => $this->review->publishDraft($chapter, $this->owner))->toThrow(ValidationException::class)
        ->and($chapter->fresh()->getAttributes())->toBe($before)
        ->and($chapter->history()->count())->toBe($entries);
})->with([
    'review on' => [true, 'draft', 'own'],
    'waiting' => [false, 'submitted', 'own'],
    'returned' => [false, 'returned', 'own'],
    'returned, sent again, and withdrawn' => [false, 'returned, then withdrawn', 'own'],
    'scheduled' => [false, 'scheduled', 'own'],
    'already out' => [false, 'published', 'own'],
    'unpublished by an editor' => [false, 'unpublished', 'own'],
    'taken off the schedule' => [false, 'unscheduled', 'own'],
    'someone else\'s' => [false, 'draft', 'theirs'],
]);

test('a plugin that fails does not give a chapter back to its uploader', function (string $state) {
    Hook::addAction('chapter.saved', fn () => throw new RuntimeException('Broken plugin.'));
    $chapter = $this->series->chapters()->make(['number' => 1, 'status' => Chapter::STATUS_DRAFT]);
    $chapter->forceFill(['uploaded_by' => $this->owner->id])->saveQuietly();
    $quietly = function (Closure $change): void {
        try {
            $change();
        } catch (RuntimeException) {
        }
    };

    $quietly(fn () => $state === 'published' ? $chapter->publish() : $chapter->scheduleFor(now()->addDay()));
    expect($chapter->fresh()->status)->toBe($state);
    $quietly(fn () => $chapter->unpublish());

    expect($chapter->refresh()->status)->toBe(Chapter::STATUS_DRAFT)
        ->and($chapter->history()->pluck('action')->all())->toBe([ChapterHistoryEntry::UNPUBLISHED, $state])
        ->and($this->owner->can('delete', $chapter))->toBeFalse()
        ->and($this->editor->can('delete', $chapter))->toBeTrue();
})->with(['published', 'scheduled']);

test('a chapter an editor unpublished keeps its comments until an editor deletes it', function () {
    app(Settings::class)->set(ChapterReview::SETTING, false);
    $chapter = ($this->chapter)('unpublished');
    $comment = $chapter->comments()->make(['body' => 'Loved this one']);
    $comment->forceFill(['user_id' => $this->member->id, 'status' => 'approved'])->save();

    $list = Livewire::actingAs($this->owner)->test(MyUploads::class);
    $list->call('deleteDraft', $chapter->id)->assertOk()->assertSee('was not deleted');
    expect($chapter->comments()->count())->toBe(1);

    // Its uploader corrects it and asks an editor, even where review is off.
    $list->call('submitForReview', $chapter->id)->assertSet('noticeIsError', false);
    expect($chapter->fresh()->review_state)->toBe(Chapter::REVIEW_SUBMITTED);
    $this->review->approve($chapter, $this->editor, null);
    expect($chapter->refresh()->isPublished())->toBeTrue();

    // Someone who may delete it is told what goes with it.
    $chapter->unpublish();
    $chapter->forceFill(['uploaded_by' => $this->editor->id])->save();
    Livewire::actingAs($this->editor)->test(MyUploads::class)
        ->assertSeeHtml('its 3 pages? Its comments are deleted too, and readers who bought it lose it. This cannot be undone.')
        ->call('deleteDraft', $chapter->id)->assertSee('was deleted.');
    expect(Comment::withTrashed()->count())->toBe(0);
});

test('a returned chapter shows its note, is fixed, and goes back with the time it asked for', function () {
    $this->series->update(['is_public' => false]);
    $friday = CarbonImmutable::parse('2026-07-24 18:00:00 UTC');
    $chapter = ($this->chapter)();
    $this->review->submit($chapter, $this->owner, $friday);
    $this->review->returnWithNote($chapter, $this->editor, 'First note.');
    $this->review->submit($chapter, $this->owner, $friday);
    $this->review->returnWithNote($chapter, $this->editor, 'Page 2 is <b>upside down</b>.');

    Livewire::actingAs($this->owner)->test(MyUploads::class)
        ->assertSee('Edie Editor asked for changes')
        ->assertSeeHtml('Page 2 is &lt;b&gt;upside down&lt;/b&gt;.')
        ->assertDontSee('First note.');

    $second = ($this->order)($chapter)[1];
    Livewire::actingAs($this->owner)->test(Pages::class, ['series' => $this->series, 'chapter' => $chapter->fresh()])
        ->set("replacementFiles.{$second}", UploadedFile::fake()->image('002.jpg', 80, 120))
        ->call('replacePage', $second)
        ->assertHasNoErrors();
    expect(Page::find($second)->image_path)->not->toBe('pages/1-2.jpg');

    Livewire::actingAs($this->owner)->test(MyUploads::class)
        ->call('submitForReview', $chapter->id)
        ->assertSee('Chapter 1 was sent for review, to be published on ')
        ->assertDontSee('asked for changes');

    expect($chapter->refresh()->review_state)->toBe(Chapter::REVIEW_SUBMITTED)
        ->and($chapter->review_publish_at->equalTo($friday))->toBeTrue()
        ->and($chapter->history()->pluck('action')->take(2)->all())->toBe([ChapterHistoryEntry::SUBMITTED, ChapterHistoryEntry::PAGES_CHANGED]);

    // Once that time has passed there is nothing left to ask for.
    $this->review->returnWithNote($chapter, $this->editor, 'Again.');
    $this->travelTo($friday->addHour());
    Livewire::actingAs($this->owner)->test(MyUploads::class)->call('submitForReview', $chapter->id);
    expect($chapter->refresh()->review_state)->toBe(Chapter::REVIEW_SUBMITTED)
        ->and($chapter->review_publish_at)->toBeNull();
});

test('my uploads acts on the signed-in person\'s own drafts only', function () {
    $theirs = ($this->chapter)('submitted', 1, $this->other);
    $scheduled = ($this->chapter)('scheduled', 2);
    $published = ($this->chapter)('published', 3);
    $draft = ($this->chapter)('draft', 4);
    $list = Livewire::actingAs($this->owner)->test(MyUploads::class);

    foreach ([$theirs, $scheduled, $published] as $chapter) {
        $before = $chapter->fresh()->getAttributes();
        foreach (['publish', 'submitForReview', 'withdraw', 'deleteDraft'] as $action) {
            $list->call($action, $chapter->id)->assertOk()->assertSet('noticeIsError', true);
        }
        expect($chapter->fresh()?->getAttributes())->toBe($before);
    }

    $list->call('withdraw', $draft->id)->assertSet('noticeIsError', true);
    $list->call('submitForReview', $draft->id)->assertSet('noticeIsError', false);
    $list->call('withdraw', $draft->id)->assertSee('Chapter 4 is a draft again.');
    $list->call('deleteDraft', $draft->id)->assertSee('Chapter 4 was deleted.')->assertSet('noticeIsError', false);
    expect(Chapter::whereKey($draft->id)->exists())->toBeFalse()
        ->and(Storage::disk('media')->exists('pages/4-1.jpg'))->toBeFalse();

    // An administrator may do anything, but not from here.
    $admin = ($this->person)('Administrator', 'Ada Admin');
    $live = ($this->chapter)('published', 5, $admin);
    Livewire::actingAs($admin)->test(MyUploads::class)->call('deleteDraft', $live->id)->assertSee('was not deleted');
    expect($live->fresh()->isPublished())->toBeTrue();
});

test('deleting the last draft on a page goes back one page', function () {
    foreach (range(1, 26) as $number) {
        $chapter = $this->series->chapters()->make(['number' => $number, 'status' => 'draft']);
        $chapter->forceFill(['uploaded_by' => $this->owner->id])->save();
    }
    $oldest = $this->owner->uploadedChapters()->oldest('id')->first();

    Livewire::actingAs($this->owner)->test(MyUploads::class)
        ->call('gotoPage', 2)
        ->assertSee('Delete Harbor Lights, chapter 1"', false)
        ->call('deleteDraft', $oldest->id)
        ->assertSet('paginators.page', 1)
        ->assertSee('chapter 26"', false);
});
