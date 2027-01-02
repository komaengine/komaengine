<?php

use App\Engine\Notifications\AdminNotifier;
use App\Engine\Settings\Settings;
use App\Models\Chapter;
use App\Models\Comment;
use App\Models\CommentReport;
use App\Models\Series;
use App\Models\SeriesArchiveImport;
use App\Models\User;
use App\Notifications\AdminNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;

uses(RefreshDatabase::class);

/*
 * Anyone can choose the Host header of the request that causes a notice, so
 * the links in it come from APP_URL.
 */

dataset('notices', [
    'a comment that waits' => ['notify_comment_pending', 'admin.comments', fn (AdminNotifier $notifier, Comment $comment) => $notifier->commentHeldForModeration($comment)],
    'a reported comment' => ['notify_comment_reported', 'admin.comments', fn (AdminNotifier $notifier, Comment $comment) => $notifier->commentReported(new CommentReport(['reason' => 'spam']), $comment)],
    'a chapter that waits' => ['notify_chapter_submitted', 'admin.review', fn (AdminNotifier $notifier, Comment $comment) => $notifier->chapterSubmitted($comment->commentable)],
    'a registration' => ['notify_new_user', 'admin.users', fn (AdminNotifier $notifier, Comment $comment) => $notifier->userRegistered($comment->user)],
    'an import' => ['notify_archive_import', 'admin.archives.import', fn (AdminNotifier $notifier) => $notifier->archiveImportFinished((new SeriesArchiveImport)->forceFill(['status' => 'completed', 'source_name' => 'a.zip']))],
    'an update' => ['notify_core_update', 'admin.updates', fn (AdminNotifier $notifier) => $notifier->coreUpdated('1.5.0', '1.5.1')],
    'an update that was undone' => ['notify_core_update', 'admin.updates', fn (AdminNotifier $notifier) => $notifier->coreUpdateRolledBack('1.5.0', '1.5.1', 'It broke.')],
    'an update that did not start' => ['notify_core_update', 'admin.updates', fn (AdminNotifier $notifier) => $notifier->automaticUpdateFailed('1.5.0', '1.5.1', 'It broke.')],
]);

test('every notice to the administrator links to this site, whatever host the request named', function (string $toggle, string $route, Closure $send) {
    Notification::fake();
    app(Settings::class)->setMany([$toggle => true, 'admin_email' => 'ops@koma.test']);
    config(['app.url' => 'https://manga.example/library']);
    $series = Series::create(['title' => 'Harbor Lights', 'status' => 'ongoing', 'is_public' => true]);
    $comment = (new Comment)->forceFill([
        'user_id' => User::factory()->create()->id, 'commentable_type' => Chapter::class,
        'commentable_id' => $series->chapters()->create(['number' => 1, 'status' => 'draft'])->id, 'body' => 'Hello', 'status' => 'pending',
    ]);
    $comment->save();

    Route::get('/send-a-notice', fn () => $send(app(AdminNotifier::class), $comment));
    $this->get('https://evil.example/send-a-notice')->assertOk();

    Notification::assertSentOnDemandTimes(AdminNotice::class, 1);
    Notification::assertSentOnDemand(AdminNotice::class, fn (AdminNotice $notice): bool => $notice->actionUrl === 'https://manga.example/library'.route($route, absolute: false)
        && ! str_contains((string) $notice->toMail((object) [])->render(), 'evil.example'));
})->with('notices');

test('no notice is missing from that list', function () {
    $own = array_filter(
        (new ReflectionClass(AdminNotifier::class))->getMethods(ReflectionMethod::IS_PUBLIC),
        fn (ReflectionMethod $method): bool => ! in_array($method->name, ['__construct', 'recipient'], true),
    );

    expect($own)->toHaveCount(8);
});
