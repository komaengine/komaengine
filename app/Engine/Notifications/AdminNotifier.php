<?php

namespace App\Engine\Notifications;

use App\Engine\Settings\Settings;
use App\Models\Chapter;
use App\Models\Comment;
use App\Models\CommentReport;
use App\Models\SeriesArchiveImport;
use App\Models\User;
use App\Notifications\AdminNotice;
use App\Support\Koma;
use App\Support\MailText;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * Turns engine events into mail addressed to the `admin_email` setting.
 *
 * Every notice is opt-in: the operator picks which events are worth an email
 * under Settings → Mail, and nothing is sent until they do. A missing or blank
 * administration email silently disables the lot — there is nowhere to send.
 *
 * Delivery failures are reported, never rethrown. Posting a comment must not
 * fail because an SMTP host is down.
 */
class AdminNotifier
{
    public function __construct(protected Settings $settings) {}

    public function commentHeldForModeration(Comment $comment): void
    {
        if (! $comment->isPending()) {
            return;
        }

        $this->send('notify_comment_pending', fn () => new AdminNotice(
            subject: 'A comment is waiting for review',
            lines: [
                ($comment->user?->name ?? 'A member').' commented on '.$this->target($comment).'.',
                '“'.$this->excerpt($comment->body).'”',
                'It stays hidden from readers until a moderator approves it.',
            ],
            actionLabel: 'Open the moderation queue',
            actionUrl: $this->route('admin.comments'),
        ));
    }

    public function commentReported(CommentReport $report, Comment $comment): void
    {
        $this->send('notify_comment_reported', fn () => new AdminNotice(
            subject: 'A comment was reported',
            lines: [
                'Reason given: '.(CommentReport::REASONS[$report->reason] ?? $report->reason).'.',
                'Comment #'.$comment->getKey().' by '.($comment->user?->name ?? 'a former member').':',
                '“'.$this->excerpt($comment->body).'”',
            ],
            actionLabel: 'Review the report',
            actionUrl: $this->route('admin.comments'),
        ));
    }

    public function chapterSubmitted(Chapter $chapter): void
    {
        $this->send('notify_chapter_submitted', function () use ($chapter): AdminNotice {
            $pages = $chapter->pages()->count();

            return new AdminNotice(
                subject: 'A chapter is waiting for review',
                lines: array_values(array_filter([
                    ($chapter->uploader?->name ?? 'An uploader').' submitted '.$chapter->fullName()
                        .' ('.($pages === 1 ? '1 page' : $pages.' pages').').',
                    $chapter->review_publish_at
                        ? 'They asked for it to be published on '.Koma::formatDateTime($chapter->review_publish_at).' ('.config('app.timezone').' time).'
                        : null,
                    'It stays hidden from readers until an editor approves it.',
                ])),
                actionLabel: 'Open the review queue',
                actionUrl: $this->route('admin.review'),
            );
        });
    }

    public function userRegistered(User $user): void
    {
        $this->send('notify_new_user', fn () => new AdminNotice(
            subject: 'New registration: '.$user->name,
            lines: [
                $user->name.' ('.$user->email.') created an account.',
                'Role assigned: '.($user->getRoleNames()->first() ?? 'none').'.',
            ],
            actionLabel: 'Manage users',
            actionUrl: $this->route('admin.users'),
        ));
    }

    public function archiveImportFinished(SeriesArchiveImport $import): void
    {
        $failed = $import->status === SeriesArchiveImport::STATUS_FAILED;

        $this->send('notify_archive_import', fn () => new AdminNotice(
            subject: $failed ? 'An archive import failed' : 'An archive import finished',
            lines: array_values(array_filter([
                blank($import->source_name)
                    ? 'A queued archive import '.($failed ? 'failed.' : 'completed.')
                    : '“'.$import->source_name.'” '.($failed ? 'failed to import.' : 'was imported.'),
                $import->message,
                $failed ? $import->error : null,
            ])),
            actionLabel: 'Open the importer',
            actionUrl: $this->route('admin.archives.import'),
        ));
    }

    /**
     * An update finished. An automatic one is sent whenever the
     * administration email is set, since nobody asked for it on screen.
     */
    public function coreUpdated(string $from, string $to, bool $automatic = false): void
    {
        $this->send('notify_core_update', fn () => new AdminNotice(
            subject: 'Updated to '.$to.($automatic ? ' automatically' : ''),
            lines: [
                $automatic
                    ? "KomaEngine installed the patch release {$to} on its own, as automatic patch updates are on, and the site is out of maintenance. It ran {$from} before."
                    : "KomaEngine updated itself from {$from} to {$to}, and the site is out of maintenance.",
                'The previous version is kept beside the site, with a copy of the database from just before the update.',
            ],
            actionLabel: 'Open Updates',
            actionUrl: $this->route('admin.updates'),
        ), $automatic);
    }

    public function coreUpdateRolledBack(string $from, string $to, string $reason, bool $automatic = false): void
    {
        $this->send('notify_core_update', fn () => new AdminNotice(
            subject: ($automatic ? 'The automatic update to ' : 'The update to ').$to.' failed and was rolled back',
            lines: [
                "The update to {$to} failed and was rolled back: {$reason}",
                "The site runs {$from} again and is out of maintenance.",
                ...($automatic ? ["{$to} is not tried again automatically. Update now on the Updates page tries it once more."] : []),
            ],
            actionLabel: 'Open Updates',
            actionUrl: $this->route('admin.updates'),
        ), $automatic);
    }

    /** An automatic update stopped before it changed the site. */
    public function automaticUpdateFailed(string $from, string $to, string $reason): void
    {
        $this->send('notify_core_update', fn () => new AdminNotice(
            subject: 'The automatic update to '.$to.' did not go ahead',
            lines: [
                "The automatic update from {$from} to {$to} stopped before switching to it: {$reason}",
                "{$to} is not tried again automatically. Update now on the Updates page tries it once more.",
            ],
            actionLabel: 'Open Updates',
            actionUrl: $this->route('admin.updates'),
        ), true);
    }

    /** Is anything at all deliverable right now? */
    public function recipient(): ?string
    {
        $address = trim((string) $this->settings->get('admin_email', ''));

        return $address === '' ? null : $address;
    }

    /**
     * @param  callable(): AdminNotice  $notice
     * @param  bool  $always  send even with the toggle off
     */
    protected function send(string $toggle, callable $notice, bool $always = false): void
    {
        if (! $always && ! (bool) $this->settings->get($toggle, false)) {
            return;
        }

        $recipient = $this->recipient();

        if ($recipient === null) {
            return;
        }

        try {
            Notification::route('mail', $recipient)->notify($notice());
        } catch (Throwable $exception) {
            report($exception);
        }
    }

    protected function target(Comment $comment): string
    {
        $commentable = $comment->commentable;

        return match (true) {
            $commentable instanceof Chapter => trim(
                ($commentable->series?->title ?? 'a series').' chapter '.$commentable->displayNumber()
            ),
            $commentable instanceof \App\Models\Series => $commentable->title,
            default => 'the site',
        };
    }

    protected function excerpt(string $body): string
    {
        return Str::limit(trim(preg_replace('/\s+/u', ' ', $body) ?? $body), 240);
    }

    /** A page of this site, or null where there are no routes (console, tests). */
    protected function route(string $name): ?string
    {
        try {
            return MailText::url($name);
        } catch (Throwable) {
            return null;
        }
    }
}
