<?php

namespace App\Engine\Notifications;

use App\Engine\Settings\Settings;
use App\Models\Chapter;
use App\Models\User;
use App\Notifications\ChapterReviewed;
use Throwable;

/**
 * Mail to the person who uploaded a chapter. It is off until switched on
 * under Settings → Mail, and is sent only when mail reaches inboxes. A
 * failure is reported, never rethrown: the editor's decision stands.
 */
class UploaderNotifier
{
    public function __construct(
        protected Settings $settings,
        protected MailDelivery $mail,
    ) {}

    public function chapterReviewed(Chapter $chapter, string $decision, User $editor): void
    {
        if (! (bool) $this->settings->get('notify_uploader_reviewed', false) || ! $this->mail->reachesInboxes()) {
            return;
        }

        try {
            $uploader = $chapter->uploader;

            // Someone who can no longer upload cannot open the chapter either.
            if ($uploader && $chapter->isUploadOf($uploader) && ! $uploader->is($editor)) {
                $uploader->notify(ChapterReviewed::about($chapter, $decision, $editor));
            }
        } catch (Throwable $exception) {
            report($exception);
        }
    }
}
