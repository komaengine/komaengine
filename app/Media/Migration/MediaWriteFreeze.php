<?php

namespace App\Media\Migration;

use App\Media\MediaStorage;
use Throwable;

/**
 * The media write freeze (O7). While koma:media:migrate copies the last
 * changes, verifies, and switches storage, every media writer and deleter
 * calls assertWritable() first and is refused; readers are never paused.
 *
 * The freeze is part of the migration's state in the settings table, read
 * from the database on every check rather than through the settings cache,
 * so a long-running queue worker or another request never acts on a stale
 * "not frozen".
 */
class MediaWriteFreeze
{
    public const MESSAGE = 'Media changes are paused while media moves to new storage. Try again when the move has finished.';

    /** Seconds a refused API client is told to wait before it tries again. */
    public const RETRY_AFTER = 60;

    /** When media writes were paused (a Unix time), or null when they are not. */
    public function since(): ?int
    {
        return MediaMigrationState::current()?->frozenAt();
    }

    /**
     * For the banner on every admin page while media changes are paused:
     * since when, and where media is moving. Null when they are not, or when
     * the state cannot be read, so the banner never breaks a page.
     *
     * @return array{since: int, target: string}|null
     */
    public function notice(): ?array
    {
        try {
            $state = MediaMigrationState::current();
        } catch (Throwable) {
            return null;
        }

        return $state?->frozenAt() === null ? null
            : ['since' => $state->frozenAt(), 'target' => MediaStorage::summarize((array) $state->get('target'))];
    }

    public function active(): bool
    {
        return $this->since() !== null;
    }

    /** @throws MediaWritesFrozen */
    public function assertWritable(): void
    {
        if ($this->active()) {
            throw new MediaWritesFrozen;
        }
    }
}
