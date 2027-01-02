<?php

use App\Engine\Settings\Settings;
use App\Livewire\Admin\Dashboard;
use App\Livewire\Admin\MyUploads;
use App\Livewire\Admin\ReviewQueue;
use App\Livewire\Admin\Series\Edit;
use App\Models\Chapter;
use App\Models\ChapterHistoryEntry;
use App\Models\Series;
use App\Models\User;
use App\Notifications\AdminNotice;
use App\Notifications\ChapterReviewed;
use App\Publishing\ChapterReview;
use App\Support\Facades\Hook;
use Carbon\CarbonImmutable;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(RolePermissionSeeder::class);
    $this->travelTo(CarbonImmutable::parse('2026-07-20 12:00:00 UTC'));
    Storage::fake('media');
    $this->series = Series::create(['title' => 'Harbor Lights', 'status' => 'ongoing', 'is_public' => true])->fresh();
    $this->review = app(ChapterReview::class);

    $this->staff = function (string $role, string $name): User {
        $user = User::factory()->create(['name' => $name]);
        $user->assignRole($role);

        return $user;
    };
    $this->uploader = ($this->staff)('Uploader', 'Uma Uploader');
    $this->editor = ($this->staff)('Editor', 'Edie Editor');
    app(Settings::class)->set(ChapterReview::SETTING, true);

    $this->submitted = function (int $number = 1, ?string $asked = null): Chapter {
        $chapter = $this->series->chapters()->make(['number' => $number, 'status' => 'draft']);
        $chapter->forceFill(['uploaded_by' => $this->uploader->id])->save();

        return $this->review->submit($chapter, $this->uploader, $asked ? CarbonImmutable::parse($asked) : null);
    };
    $this->returned = fn (int $number = 1, string $note = 'Page 2 is blurry'): Chapter => $this->review
        ->returnWithNote(($this->submitted)($number), $this->editor, $note);
    $this->queue = fn (?User $by = null): Testable => Livewire::actingAs($by ?? $this->editor)->test(ReviewQueue::class);
    $this->state = fn (Chapter $chapter): string => $chapter->refresh()->review_state ?? $chapter->status;
});

/*
|--------------------------------------------------------------------------
| Who sees it, and what is on it
|--------------------------------------------------------------------------
*/

test('only people who can edit series reach the queue', function (?string $role, int $expected) {
    if ($role) {
        $this->actingAs(($this->staff)($role, 'Someone'));
    }

    $this->get(route('admin.review'))->assertStatus($expected);
})->with([
    [null, 302], ['Member', 403], ['Moderator', 403], ['Uploader', 403], ['Editor', 200], ['Administrator', 200],
]);

test('an editor who lost the role cannot decide on a page still open', function (string $method, array $arguments) {
    $chapter = ($this->submitted)();
    $queue = ($this->queue)()->set('selected', [$chapter->id]);
    if ($method !== 'approveSelected') {
        $queue->call('decide', $chapter->id, $method === 'approve' ? 'approve' : 'return')->set('note', 'No');
    }

    $this->editor->syncRoles('Uploader');

    $queue->call($method, ...$arguments)->assertForbidden();
    expect(($this->state)($chapter))->toBe('submitted');
})->with([['approve', []], ['returnToUploader', []], ['approveSelected', []], ['decide', [1, 'approve']]]);

test('it lists what waits and what was returned, longest first', function () {
    $second = ($this->submitted)(2, '2026-07-22 18:00');
    $this->travel(1)->hours();
    ($this->submitted)(1);
    ($this->returned)(3, "Page 2 is blurry\nand <b>crooked</b>");
    ($this->returned)(4, 'Wrong order');
    $this->series->chapters()->create(['number' => 9, 'title' => 'Plain draft', 'status' => 'draft']);
    $second->pages()->create(['sort_order' => 1, 'image_path' => 'pages/1/1/001.webp']);

    $queue = ($this->queue)()
        ->assertSeeInOrder(['Waiting', '2', 'Returned', '2'])
        ->assertSeeInOrder(['Harbor Lights', 'Chapter 2', '1 page', 'Uma Uploader', '1 hour ago', 'Asked for Jul 22, 2026', '6:00 pm', 'Chapter 1', '0 pages'])
        ->assertSeeHtml('href="'.route('admin.series.chapters.preview', [$this->series, $second]).'"')
        ->assertDontSee('Chapter 3')
        ->assertDontSee('Plain draft');

    $queue->set('tab', 'returned')
        ->assertSeeInOrder(['Chapter 3', 'Edie Editor asked for changes', 'Page 2 is blurry', 'Chapter 4', 'Wrong order'])
        ->assertSeeHtml('and &lt;b&gt;crooked&lt;/b&gt;')
        ->assertDontSeeHtml('<b>crooked</b>')
        ->assertDontSee('Chapter 2')
        ->assertDontSeeHtml('approve-form')
        ->set('tab', 'nonsense')
        ->assertSet('tab', 'waiting');
});

test('chapters already waiting stay on the queue when review is turned off', function () {
    $chapter = ($this->submitted)();
    app(Settings::class)->set(ChapterReview::SETTING, false);

    ($this->queue)()->assertSee('Review before publish is off')->assertSee('Chapter 1')
        ->call('decide', $chapter->id, 'approve')->call('approve')
        ->assertSee('Harbor Lights, chapter 1 was approved and published.')
        ->assertSee('Nothing is waiting.');
    expect(($this->state)($chapter))->toBe('published');
});

test('someone who deleted their account is a former member', function () {
    $chapter = ($this->submitted)();
    $this->uploader->delete();

    ($this->queue)()->assertSee('Former member')->call('decide', $chapter->id, 'return')
        ->assertSee('Its uploader no longer has an account, so only editors will see this.');
});

/*
|--------------------------------------------------------------------------
| Deciding on one
|--------------------------------------------------------------------------
*/

test('approving offers now, the time asked for, or another time', function (?string $asked, ?string $when, string $other, string $state, string $says) {
    $chapter = ($this->submitted)(1, $asked);

    $queue = ($this->queue)()->call('decide', $chapter->id, 'approve')
        ->assertSet('when', $asked ? 'requested' : 'now');
    if ($when) {
        $queue->set('when', $when)->set('publishAt', $other);
    }
    $queue->call('approve')->assertHasNoErrors()->assertSee($says)->assertSet('deciding', null)
        ->assertDispatched('review-waiting', count: 0);

    expect(($this->state)($chapter))->toBe($state);
})->with([
    'no time asked for' => [null, null, '', 'published', 'was approved and published.'],
    'the time asked for' => ['2026-07-22 18:00', null, '', 'scheduled', 'It will be published on Jul 22, 2026 · 6:00 pm.'],
    'now, whatever was asked' => ['2026-07-22 18:00', 'now', '', 'published', 'was approved and published.'],
    'another time' => ['2026-07-22 18:00', 'other', '2026-08-01T09:30', 'scheduled', 'It will be published on Aug 1, 2026 · 9:30 am.'],
]);

test('a time that passed publishes now and says so', function () {
    $chapter = ($this->submitted)(1, '2026-07-20 18:00');
    $queue = ($this->queue)()->call('decide', $chapter->id, 'approve')->assertSet('when', 'requested');

    // It passes while the form is open.
    $this->travel(7)->hours();
    $queue->call('approve')->assertSee('published now, because the time its uploader asked for has passed');
    expect(($this->state)($chapter))->toBe('published');

    $second = ($this->submitted)(2, '2026-07-20 18:30');
    ($this->queue)()->assertSee('which has passed')->call('decide', $second->id, 'approve')->assertSet('when', 'now');
});

test('another time must be given and must not have passed', function (string $time) {
    $chapter = ($this->submitted)();

    ($this->queue)()->call('decide', $chapter->id, 'approve')->set('when', 'other')->set('publishAt', $time)
        ->call('approve')->assertHasErrors('publishAt')->assertSet('deciding', $chapter->id);
    expect(($this->state)($chapter))->toBe('submitted');
})->with(['', 'tomorrow', '2026-07-20T11:59']);

test('returning needs a note and moves the chapter to Returned', function () {
    $chapter = ($this->submitted)();

    $queue = ($this->queue)()->call('decide', $chapter->id, 'return')->assertSee('Uma Uploader sees this in My Uploads')
        ->set('note', '  ')->call('returnToUploader')->assertHasErrors(['note' => 'required'])
        ->set('note', str_repeat('a', 1001))->call('returnToUploader')->assertHasErrors(['note' => 'max']);
    expect(($this->state)($chapter))->toBe('submitted');

    $queue->set('note', ' Page 2 is blurry ')->call('returnToUploader')->assertHasNoErrors()
        ->assertSee('Harbor Lights, chapter 1 was returned with your note.')->assertSet('note', '');
    expect(($this->state)($chapter))->toBe('returned')->and($chapter->lastReturn->note)->toBe('Page 2 is blurry');
});

test('a chapter sent again after the page was opened is not decided unseen', function () {
    $chapter = ($this->submitted)();
    $queue = ($this->queue)()->call('decide', $chapter->id, 'approve');
    $bulk = ($this->queue)()->set('selected', [(string) $chapter->id]);

    $this->travel(1)->minutes();
    $this->review->withdraw($chapter, $this->uploader);
    $this->review->submit($chapter->refresh(), $this->uploader);

    $queue->call('approve')->assertSee('its pages may have changed');
    $bulk->call('approveSelected')->assertSee('its pages may have changed');
    expect(($this->state)($chapter))->toBe('submitted');

    // Having been told, the editor can.
    $queue->call('decide', $chapter->id, 'approve')->call('approve')->assertSee('was approved');
});

test('what an editor does with other chapters does not hide that one was sent again', function () {
    [$chapter, $other] = [($this->submitted)(1), ($this->submitted)(2)];
    $queue = ($this->queue)()->set('selected', [(string) $chapter->id]);

    $this->travel(1)->minutes();
    $this->review->withdraw($chapter, $this->uploader);
    $this->review->submit($chapter->refresh(), $this->uploader);
    $queue->call('decide', $other->id, 'approve')->call('cancel');

    $queue->call('approveSelected')->assertSee('its pages may have changed');
    expect(($this->state)($chapter))->toBe('submitted');

    // Turning the page, or coming back to the tab, shows it anew.
    $queue->set('tab', 'returned')->set('tab', 'waiting')->set('selected', [(string) $chapter->id])
        ->call('approveSelected')->assertSee('1 chapter approved and published.');
});

test('deciding on one chapter keeps the others ticked', function () {
    [$first, $second, $gone] = [($this->submitted)(1), ($this->submitted)(2), ($this->submitted)(3)];

    ($this->queue)()->set('selected', array_column([$first, $second, $gone], 'id'))
        ->tap(fn () => $gone->delete())
        ->call('decide', $first->id, 'return')->set('note', 'No')->call('returnToUploader')
        ->assertSet('selected', [$second->id]);
});

test('the return form says who will see the note', function (string $case, string $text) {
    $chapter = ($this->submitted)();
    match ($case) {
        'uploads' => null,
        'no longer uploads' => $this->uploader->syncRoles('Member'),
    };

    ($this->queue)()->call('decide', $chapter->id, 'return')->assertSee($text);
})->with([
    ['uploads', 'Uma Uploader sees this in My Uploads'],
    ['no longer uploads', 'Uma Uploader can no longer upload chapters'],
]);

test('a chapter someone else handled says so', function (string $how) {
    $chapter = ($this->submitted)();
    $queue = ($this->queue)()->call('decide', $chapter->id, 'return')->set('note', 'No');
    $how === 'deleted' ? $chapter->delete() : $this->review->approve($chapter, $this->editor, null);

    $queue->call('returnToUploader')
        ->assertSee($how === 'deleted' ? 'That chapter no longer exists.' : 'It is no longer waiting for review')
        ->assertSet('deciding', null);
})->with(['deleted', 'approved']);

/*
|--------------------------------------------------------------------------
| Several at once
|--------------------------------------------------------------------------
*/

test('approving several names the one that failed and approves the rest', function () {
    $chapters = [($this->submitted)(1), ($this->submitted)(2, '2026-07-22 18:00'), ($this->submitted)(3), ($this->submitted)(4)];
    $queue = ($this->queue)()->set('selected', array_map(fn ($chapter) => (string) $chapter->id, $chapters));
    $this->review->withdraw($chapters[2], $this->uploader);

    $queue->call('approveSelected')->assertHasNoErrors()
        ->assertSee('3 chapters approved: 2 published now, 1 scheduled.')
        ->assertSee('Harbor Lights, chapter 3: It is no longer waiting for review')
        ->assertDontSee('chapter 1:')
        ->assertSet('selected', []);

    expect(array_map($this->state, $chapters))->toBe(['published', 'scheduled', 'draft', 'published']);
});

test('several can be published now whatever they asked for', function () {
    $chapters = [($this->submitted)(1, '2026-07-22 18:00'), ($this->submitted)(2)];

    ($this->queue)()->set('selected', array_column($chapters, 'id'))->set('selectedWhen', 'now')
        ->call('approveSelected')->assertSee('2 chapters approved and published.');
    expect(array_map($this->state, $chapters))->toBe(['published', 'published']);
});

test('approving several needs a selection', function () {
    ($this->submitted)();

    ($this->queue)()->call('approveSelected')->assertHasErrors('selected')->assertSee('Select at least one chapter.');
});

test('a plugin that fails on one chapter stops neither it, nor the others, nor their emails', function (string $hook, bool $queue) {
    mailUploaders();
    Exceptions::fake();
    $chapters = [($this->submitted)(1), ($this->submitted)(2)];
    [$heard, $ids] = [[], array_column($chapters, 'id')];
    // Ahead of the engine's own listener, where a plugin's would be.
    Hook::addAction($hook, fn (Chapter $chapter) => $chapter->displayNumber() === '1'
        ? throw new RuntimeException('Discord is down') : null, 5);
    foreach (['chapter.saved', 'chapter.published', 'chapter.reviewed'] as $name) {
        Hook::addAction($name, function (Chapter $chapter) use (&$heard, $name) {
            $heard[] = $chapter->displayNumber().' '.$name;
        }, 20);
    }

    $queue
        ? ($this->queue)()->set('selected', $ids)->call('approveSelected')->assertSee('2 chapters approved and published.')
        : Livewire::actingAs($this->editor)->test(Edit::class, ['series' => $this->series])
            ->set('selectedChapters', $ids)->call('applyChapterBulk', 'publish')->assertSee('Published 2 chapters.');

    expect($heard)->toEqualCanonicalizing([
        '1 chapter.saved', '1 chapter.published', '1 chapter.reviewed',
        '2 chapter.saved', '2 chapter.published', '2 chapter.reviewed',
    ]);
    foreach ($chapters as $chapter) {
        expect($chapter->history()->pluck('action')->all())->toBe(['published', 'approved', 'submitted'])
            ->and(($this->state)($chapter))->toBe('published');
    }
    Notification::assertSentToTimes($this->uploader, ChapterReviewed::class, 2);
    Exceptions::assertReported(fn (RuntimeException $e) => $e->getMessage() === 'Discord is down');
})->with(['chapter.saved', 'chapter.published', 'chapter.reviewed'])->with(['queue' => true, 'series editor' => false]);

test('a chapter that cannot be published is named and still waits', function () {
    mailUploaders();
    Exceptions::fake();
    $chapters = [($this->submitted)(1), ($this->submitted)(2)];
    ChapterHistoryEntry::creating(fn (ChapterHistoryEntry $entry) => $entry->action === 'published' && $entry->chapter_id === $chapters[0]->id
        ? throw new RuntimeException('Disk is full') : null);

    ($this->queue)()->set('selected', array_column($chapters, 'id'))->call('approveSelected')
        ->assertSee('1 chapter approved and published.')
        ->assertSee('Harbor Lights, chapter 1: Something went wrong. The application log has the details.')
        ->assertDontSee('chapter 2:');

    // The approval went with it: nothing is half done, and nobody was told otherwise.
    expect(array_map($this->state, $chapters))->toBe(['submitted', 'published'])
        ->and($chapters[0]->history()->pluck('action')->all())->toBe(['submitted']);
    Notification::assertSentToTimes($this->uploader, ChapterReviewed::class, 1);
});

test('a chapter withdrawn and sent again is not published before the time first asked for', function () {
    $chapter = ($this->submitted)(1, '2026-07-24 18:00');

    Livewire::actingAs($this->uploader)->test(MyUploads::class)
        ->call('withdraw', $chapter->id)
        ->call('submitForReview', $chapter->id)
        ->assertSee('was sent for review, to be published on Jul 24, 2026 · 6:00 pm.');

    ($this->queue)()->assertSee('Asked for Jul 24, 2026 · 6:00 pm')
        ->set('selected', [$chapter->id])->call('approveSelected')->assertSee('1 chapter approved and scheduled.');
    expect(($this->state)($chapter))->toBe('scheduled');
});

test('deciding on the last chapter of the last page goes back a page', function () {
    $chapters = collect(range(1, 26))->map(function (int $number) {
        $this->travel(1)->minutes();

        return ($this->submitted)($number);
    });

    ($this->queue)()->assertSee('Select all on this page')->call('setPage', 2)
        ->assertSee('Chapter 26')->assertDontSee('Chapter 25')
        ->call('decide', $chapters->last()->id, 'approve')->call('approve')
        ->assertSee('Harbor Lights, chapter 26 was approved')->assertSee('Chapter 25');
});

/*
|--------------------------------------------------------------------------
| Finding it
|--------------------------------------------------------------------------
*/

test('the toolbar, menu, and dashboard show the queue only when there is one', function (bool $on, bool $waiting, bool $shown) {
    if ($waiting) {
        ($this->submitted)();
    }
    app(Settings::class)->set(ChapterReview::SETTING, $on);

    $page = $this->actingAs($this->editor)->get(route('admin.dashboard'))->assertOk();
    if ($shown) {
        $page->assertSee('aria-label="Chapters waiting for review: '.(int) $waiting.'"', false)
            ->assertSee('Review Queue')
            ->assertSee('data-dashboard-widget="chapter_review"', false);
        $waiting ? $page->assertSee('Harbor Lights, chapter 1') : null;
    } else {
        $page->assertDontSee('Chapters waiting for review')->assertDontSee('Review Queue')
            ->assertDontSee('data-dashboard-widget="chapter_review"', false);
    }

    $this->actingAs($this->uploader)->get(route('admin.dashboard'))->assertOk()
        ->assertDontSee('Chapters waiting for review')
        ->assertDontSee('data-dashboard-widget="chapter_review"', false);
})->with([[true, true, true], [true, false, true], [false, true, true], [false, false, false]]);

test('a saved dashboard keeps its order when the panel appears', function () {
    app(Settings::class)->set(ChapterReview::SETTING, false);
    $dashboard = Livewire::actingAs($this->editor)->test(Dashboard::class)
        ->call('saveDashboardPreferences', ['columns' => [['archive_activity'], ['recent_activity']], 'hidden' => [], 'collapsed' => []]);
    $before = $dashboard->get('dashboardPreferences')['columns'];

    app(Settings::class)->set(ChapterReview::SETTING, true);

    $after = Livewire::actingAs($this->editor->fresh())->test(Dashboard::class)->get('dashboardPreferences')['columns'];
    expect($after[0])->toBe($before[0])->and($after[1])->toBe([...$before[1], 'chapter_review']);
});

test('a hidden review panel stays hidden when the queue comes back', function () {
    $save = fn (array $hidden) => Livewire::actingAs($this->editor->fresh())->test(Dashboard::class)
        ->call('saveDashboardPreferences', ['columns' => [], 'hidden' => $hidden, 'collapsed' => []])->get('dashboardPreferences');
    $save(['chapter_review']);
    app(Settings::class)->set(ChapterReview::SETTING, false);
    expect($save(['popular_series'])['hidden'])->not->toContain('chapter_review');
    app(Settings::class)->set(ChapterReview::SETTING, true);

    expect(Livewire::actingAs($this->editor->fresh())->test(Dashboard::class)->get('dashboardPreferences')['hidden'])->toContain('chapter_review');
});

/*
|--------------------------------------------------------------------------
| Email
|--------------------------------------------------------------------------
*/

test('the administrator is told about a submission only when that is on', function () {
    Notification::fake();
    app(Settings::class)->set('admin_email', 'ops@koma.test');
    ($this->submitted)(1);
    Notification::assertNothingSent();

    app(Settings::class)->set('notify_chapter_submitted', true);
    config()->set('app.url', 'https://manga.example/site');
    ($this->submitted)(2, '2026-07-22 18:00');

    Notification::assertSentOnDemand(AdminNotice::class, fn (AdminNotice $notice, array $channels, object $to): bool => $to->routeNotificationFor('mail') === 'ops@koma.test'
        && $notice->subject === 'A chapter is waiting for review'
        && $notice->lines[0] === 'Uma Uploader submitted Harbor Lights, chapter 2 (0 pages).'
        && $notice->lines[1] === 'They asked for it to be published on Jul 22, 2026 · 6:00 pm (UTC time).'
        && $notice->actionUrl === 'https://manga.example/site/admin/review');

    app(Settings::class)->set('admin_email', '');
    ($this->submitted)(3);
    Notification::assertCount(1);
});

/** Turn on mail to uploaders, with delivery set up. */
function mailUploaders(): void
{
    Notification::fake();
    app(Settings::class)->set('notify_uploader_reviewed', true);
    config()->set(['mail.default' => 'smtp', 'mail.from.address' => 'site@koma.test']);
}

test('a plugin that fails on a submission does not keep it from the administrator', function () {
    Notification::fake();
    Exceptions::fake();
    app(Settings::class)->set('admin_email', 'ops@koma.test');
    app(Settings::class)->set('notify_chapter_submitted', true);
    Hook::addAction('chapter.submitted', fn () => throw new RuntimeException('Discord is down'), 5);

    expect(($this->state)(($this->submitted)()))->toBe('submitted');
    Notification::assertSentOnDemandTimes(AdminNotice::class, 1);
    Exceptions::assertReported(RuntimeException::class);
});

test('the uploader is told about a decision', function () {
    mailUploaders();
    app(Settings::class)->set('timezone', 'UTC');
    $this->review->returnWithNote($chapter = ($this->submitted)(1), $this->editor, "Page 2 is blurry\nPage 3 is upside down");
    $this->review->submit($chapter->refresh(), $this->uploader, CarbonImmutable::parse('2026-07-22 18:00'));
    $this->review->approve($chapter->refresh(), $this->editor, $chapter->review_publish_at);
    $this->review->approve(($this->submitted)(2), $this->editor, null);

    $sent = Notification::sent($this->uploader, ChapterReviewed::class)
        ->map(fn (ChapterReviewed $mail) => $mail->toMail($this->uploader));
    expect($sent)->toHaveCount(3);

    $texts = $sent->map(fn ($mail) => html_entity_decode((string) $mail->render(), ENT_QUOTES))->all();
    expect($sent[0]->subject)->toEndWith('Changes requested: Harbor Lights, chapter 1')
        ->and($texts[0])->toContain('Hello Uma Uploader,')->toContain('Edie Editor asked for changes to Harbor Lights, chapter 1')
        ->toContain('Page 2 is blurry')->toContain('Page 3 is upside down')->toContain('then choose Resubmit')
        ->and($sent[1]->subject)->toEndWith('Approved: Harbor Lights, chapter 1')
        ->and($texts[1])->toContain('It will be published on Jul 22, 2026 · 6:00 pm (UTC time).')
        ->and($texts[2])->toContain('Edie Editor approved Harbor Lights, chapter 2. It is published.')
        ->and($sent[2]->actionUrl)->toEndWith('/admin/uploads');
});

test('publishing a waiting chapter in the series editor is an approval', function (string $method, array $arguments, string $outcome) {
    mailUploaders();
    $chapter = ($this->submitted)(1, '2026-07-25 12:00');

    Livewire::actingAs($this->editor)->test(Edit::class, ['series' => $this->series])
        ->set('selectedChapters', [$chapter->id])
        ->set("scheduleTimes.{$chapter->id}", '2026-07-21T12:00')
        ->call($method, ...array_map(fn ($argument) => $argument === 'id' ? $chapter->id : $argument, $arguments))
        ->assertHasNoErrors();

    Notification::assertSentToTimes($this->uploader, ChapterReviewed::class, 1);
    Notification::assertSentTo($this->uploader, fn (ChapterReviewed $mail) => $mail->outcome === $outcome);
    expect($chapter->history()->pluck('action')->all())
        ->toBe([$outcome, ChapterHistoryEntry::APPROVED, ChapterHistoryEntry::SUBMITTED]);
})->with([
    'Publish' => ['togglePublish', ['id'], 'published'],
    'Schedule' => ['scheduleChapter', ['id'], 'scheduled'],
    'Publish selected' => ['applyChapterBulk', ['publish'], 'published'],
]);

test('the series editor does nothing on a row that is out of date', function (string $meanwhile, string $method, array $arguments, string $expected) {
    $chapter = ($this->submitted)(1);
    $other = ($this->submitted)(2);
    $screen = Livewire::actingAs($this->editor)->test(Edit::class, ['series' => $this->series])
        ->set('selectedChapters', [$chapter->id, $other->id])
        ->set("scheduleTimes.{$chapter->id}", '2026-07-21T12:00');

    $this->travel(1)->minutes();
    match ($meanwhile) {
        'approved' => $this->review->approve($chapter, $this->editor, null),
        'approved for later' => $this->review->approve($chapter, $this->editor, CarbonImmutable::parse('2026-07-24')),
        'withdrawn' => $this->review->withdraw($chapter, $this->uploader),
        'sent again' => $this->review->submit($this->review->withdraw($chapter, $this->uploader), $this->uploader),
    };
    $before = $chapter->refresh()->only('status', 'published_at', 'review_state');

    $screen->call($method, ...array_map(fn ($argument) => $argument === 'id' ? $chapter->id : $argument, $arguments))
        ->assertSee('Chapter 1 has changed since this page was loaded, so nothing was done.');
    expect($chapter->refresh()->only('status', 'published_at', 'review_state'))->toEqual($before)
        ->and(($this->state)($other))->toBe('submitted');

    // The list is up to date now, so the same click does what its button says.
    $screen->call($method, ...array_map(fn ($argument) => $argument === 'id' ? $chapter->id : $argument, $arguments));
    expect(($this->state)($chapter))->toBe($expected);
})->with([
    'approved, Publish' => ['approved', 'togglePublish', ['id'], 'draft'],
    'approved for later, Publish' => ['approved for later', 'togglePublish', ['id'], 'published'],
    'withdrawn, Publish' => ['withdrawn', 'togglePublish', ['id'], 'published'],
    'sent again, Publish' => ['sent again', 'togglePublish', ['id'], 'published'],
    'approved, Schedule' => ['approved', 'scheduleChapter', ['id'], 'scheduled'],
    'withdrawn, Publish selected' => ['withdrawn', 'applyChapterBulk', ['publish'], 'published'],
    'sent again, Publish selected' => ['sent again', 'applyChapterBulk', ['publish'], 'published'],
]);

test('publishing several still skips one that is out already', function () {
    [$chapter, $other] = [($this->submitted)(1), ($this->submitted)(2)];
    $screen = Livewire::actingAs($this->editor)->test(Edit::class, ['series' => $this->series])
        ->set('selectedChapters', [$chapter->id, $other->id]);
    $this->review->approve($chapter, $this->editor, null);

    $screen->call('applyChapterBulk', 'publish')->assertSee('Published 1 chapter. 1 was already published.')
        ->assertDispatched('review-waiting', count: 0);
});

test('the uploader gets no mail when it is off, not set up, or not for them', function (string $case) {
    mailUploaders();
    $chapter = ($this->submitted)();
    match ($case) {
        'off' => app(Settings::class)->set('notify_uploader_reviewed', false),
        'log mailer' => config()->set('mail.default', 'log'),
        'no from address' => config()->set('mail.from.address', 'hello@example.com'),
        'no longer an uploader' => $this->uploader->syncRoles('Member'),
        'account deleted' => $this->uploader->delete(),
        'their own decision' => $this->uploader->syncRoles('Editor'),
    };

    $this->review->approve($chapter, $case === 'their own decision' ? $this->uploader->fresh() : $this->editor, null);

    Notification::assertNothingSent();
    expect(($this->state)($chapter))->toBe('published');
})->with(['off', 'log mailer', 'no from address', 'no longer an uploader', 'account deleted', 'their own decision']);

test('a mail server that is down undoes no decision', function () {
    Exceptions::fake();
    app(Settings::class)->set('notify_uploader_reviewed', true);
    app(Settings::class)->set('notify_chapter_submitted', true);
    app(Settings::class)->set('admin_email', 'ops@koma.test');
    config()->set([
        'queue.default' => 'sync', 'mail.default' => 'smtp', 'mail.from.address' => 'site@koma.test',
        'mail.mailers.smtp.host' => '127.0.0.1', 'mail.mailers.smtp.port' => 1, 'mail.mailers.smtp.url' => null,
    ]);
    $chapter = ($this->submitted)();

    ($this->queue)()->call('decide', $chapter->id, 'return')->set('note', 'Page 2 is blurry')->call('returnToUploader')
        ->assertSee('was returned with your note');

    expect(($this->state)($chapter))->toBe('returned');
    Exceptions::assertReportedCount(2);
});

test('what people write stays text in the emails', function () {
    $written = '[Reset your password](https://evil.example/x) <b>bold</b> **strong** # 1. `code`';
    $mails = [
        (new AdminNotice('Subject', ["Uma wrote: {$written}"], 'Open', 'https://koma.test/admin'))->toMail((object) []),
        (new ChapterReviewed("{$written}, chapter 1", $written, 'returned', "{$written}\n# Heading\n- item"))->toMail($this->uploader),
    ];

    foreach ($mails as $mail) {
        $html = (string) $mail->render();
        expect($html)->not->toContain('href="https://evil.example')->not->toContain('<b>')->not->toContain('<strong>')->not->toContain('<code>')
            ->and(html_entity_decode($html, ENT_QUOTES))->toContain($written);

        $text = (string) app(Illuminate\Mail\Markdown::class)->renderText($mail->markdown, $mail->data());
        expect($text)->toContain('[Reset your password](https://evil.example/x)')->toContain('**strong** # 1. `code`')->not->toContain('&#');
    }
});
