<?php

namespace App\Notifications;

use App\Models\Chapter;
use App\Models\User;
use App\Publishing\ChapterReview;
use App\Support\Koma;
use App\Support\MailText;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Tells an uploader what an editor decided about their chapter. It carries
 * the words, not the chapter, which may have changed or gone when a queue
 * sends it.
 */
class ChapterReviewed extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  string  $outcome  `returned`, or the approved chapter's status
     * @param  string|null  $note  what to fix, for a returned chapter
     * @param  string|null  $publishesAt  when a scheduled chapter goes out
     */
    public function __construct(
        public string $chapter,
        public string $editor,
        public string $outcome,
        public ?string $note = null,
        public ?string $publishesAt = null,
    ) {}

    public static function about(Chapter $chapter, string $decision, User $editor): self
    {
        $returned = $decision === ChapterReview::RETURNED;

        return new self(
            chapter: $chapter->fullName(),
            editor: $editor->name,
            outcome: $returned ? ChapterReview::RETURNED : $chapter->status,
            note: $returned ? $chapter->lastReturn?->note : null,
            publishesAt: ! $returned && $chapter->isScheduled()
                ? Koma::formatDateTime($chapter->published_at).' ('.config('app.timezone').' time)'
                : null,
        );
    }

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $returned = $this->outcome === ChapterReview::RETURNED;
        $message = (new MailMessage)
            ->subject('['.Koma::siteTitle().'] '.($returned ? 'Changes requested' : 'Approved').': '.$this->chapter)
            ->greeting(MailText::plain('Hello '.$notifiable->name.','))
            ->line(MailText::plain($returned
                ? $this->editor.' asked for changes to '.$this->chapter.' before it is published:'
                : $this->editor.' approved '.$this->chapter.'. '.match ($this->outcome) {
                    Chapter::STATUS_PUBLISHED => 'It is published.',
                    Chapter::STATUS_SCHEDULED => 'It will be published on '.$this->publishesAt.'.',
                    default => 'An editor still has to publish it.',
                }));

        if ($returned) {
            foreach (preg_split('/\R+/u', trim((string) $this->note)) ?: [] as $line) {
                $message->line(MailText::plain($line));
            }
            $message->line('Make the changes in My Uploads, then choose Resubmit there.');
        }

        return $message
            ->action('Open My Uploads', MailText::url('admin.uploads'))
            ->line('You are receiving this because you uploaded the chapter.');
    }
}
