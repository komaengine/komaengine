<?php

namespace App\Publishing;

use InvalidArgumentException;

/**
 * The answer {@see ChapterAccess} gives for one viewer, chapter, and context:
 * allowed, or denied with a reason code and who denied it (`core`, or the
 * slug of the plugin whose `chapter.access` callback denied).
 *
 * A `chapter.access` callback receives an allowed decision and returns it
 * unchanged or `$decision->deny('reason_code')`, optionally with the locked
 * page's message. Koma fills in which plugin denied; whatever else a
 * callback returns is treated as a failure.
 */
final class ChapterAccessDecision
{
    public const CORE = 'core';

    /** Core: the chapter is a draft, scheduled, or not yet due. */
    public const UNPUBLISHED = 'unpublished';

    /**
     * A `chapter.access` callback threw or returned something else, or a
     * plugin that guards access failed to start.
     */
    public const PLUGIN_ERROR = 'plugin_error';

    /**
     * For plugins: the viewer must sign in. The locked page then offers a
     * sign-in link that returns to the chapter.
     */
    public const SIGN_IN_REQUIRED = 'sign_in_required';

    private function __construct(
        private bool $allowed,
        private ?string $reason = null,
        private ?string $deniedBy = null,
        private ?string $message = null,
    ) {}

    public static function allow(): self
    {
        return new self(true);
    }

    public static function denial(string $reason, string $by, ?string $message = null): self
    {
        return new self(false, self::reasonCode($reason), $by, self::messageText($message));
    }

    /**
     * Deny with a reason code of lowercase letters, digits, and underscores,
     * for example `sign_in_required`. A message, plain text of up to 300
     * characters, is what the locked page says instead of core's line for the
     * reason; core keeps its own line for `plugin_error`.
     */
    public function deny(string $reason, ?string $message = null): self
    {
        return new self(false, self::reasonCode($reason), null, self::messageText($message));
    }

    public function allowed(): bool
    {
        return $this->allowed;
    }

    public function denied(): bool
    {
        return ! $this->allowed;
    }

    public function reason(): ?string
    {
        return $this->reason;
    }

    public function deniedBy(): ?string
    {
        return $this->deniedBy;
    }

    /** The denying plugin's wording for the locked page, or null for core's. */
    public function message(): ?string
    {
        return $this->message;
    }

    public function deniedByCore(): bool
    {
        return ! $this->allowed && $this->deniedBy === self::CORE;
    }

    private static function reasonCode(string $reason): string
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,63}$/', $reason) !== 1) {
            throw new InvalidArgumentException(
                'A chapter access reason must be 1-64 lowercase letters, digits, or underscores, starting with a letter.',
            );
        }

        return $reason;
    }

    private static function messageText(?string $message): ?string
    {
        if ($message === null) {
            return null;
        }

        $message = trim($message);
        if ($message === '' || mb_strlen($message) > 300) {
            throw new InvalidArgumentException('A chapter access message must be 1-300 characters of plain text.');
        }

        return $message;
    }
}
