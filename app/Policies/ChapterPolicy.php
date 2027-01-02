<?php

namespace App\Policies;

use App\Models\Chapter;
use App\Models\User;
use Illuminate\Auth\Access\Response;

/** Who may work on a chapter in the admin. Reading one is ChapterAccess. */
class ChapterPolicy
{
    /** See its pages in the page manager and the preview. */
    public function open(User $user, Chapter $chapter): bool
    {
        return $user->can('edit_series') || $chapter->isDraftOf($user);
    }

    /**
     * Reorder, replace, or delete its pages. Its uploader waits while an
     * editor has it, so what is approved is what was sent.
     */
    public function change(User $user, Chapter $chapter): Response
    {
        if ($user->can('edit_series')) {
            return Response::allow();
        }

        if (! $chapter->isDraftOf($user)) {
            return Response::deny();
        }

        return $chapter->review_state === Chapter::REVIEW_SUBMITTED
            ? Response::deny('This chapter is waiting for review. Withdraw it to change it.')
            : Response::allow();
    }

    /** Delete it, with its comments and whatever readers bought. */
    public function delete(User $user, Chapter $chapter): Response
    {
        $change = $this->change($user, $chapter);

        if ($change->denied() || $user->can('edit_series') || ! $chapter->wasReleased()) {
            return $change;
        }

        return Response::deny('An editor unpublished this chapter, so only an editor can delete it.');
    }
}
