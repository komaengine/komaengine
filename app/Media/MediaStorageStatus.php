<?php

namespace App\Media;

/**
 * The outcome of checking the media storage: ready or not, a fixed failure
 * code with the step it failed at, the variables that need fixing, and
 * warning codes. It holds no credential, endpoint, or provider message, so
 * it may be cached, logged, and shown to an administrator.
 */
final readonly class MediaStorageStatus
{
    /**
     * @param  array<string, string>  $invalid  variable name => what is wrong with it
     * @param  list<string>  $warnings
     */
    public function __construct(
        public bool $ready,
        public ?string $code = null,
        public ?string $step = null,
        public array $invalid = [],
        public array $warnings = [],
        public ?int $checkedAt = null,
    ) {}

    public static function failed(string $code, ?string $step = null): self
    {
        return new self(false, $code, $step, checkedAt: time());
    }

    /** What is wrong and how to fix it, or null when ready. */
    public function problem(): ?string
    {
        if ($this->ready) {
            return null;
        }

        if ($this->invalid !== []) {
            $parts = [];

            foreach ($this->invalid as $variable => $reason) {
                $parts[] = "{$variable} {$reason}";
            }

            return implode('; ', $parts).'. See docs/storage.md.';
        }

        return MediaStorage::problemText($this->code, $this->step);
    }

    /** @return list<string> */
    public function warningMessages(): array
    {
        return array_values(array_map(
            fn (string $code) => MediaStorage::WARNINGS[$code] ?? $code,
            $this->warnings,
        ));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'ready' => $this->ready,
            'code' => $this->code,
            'step' => $this->step,
            'invalid' => $this->invalid,
            'warnings' => $this->warnings,
            'checked_at' => $this->checkedAt,
        ];
    }

    /** @param  array<string, mixed>  $values */
    public static function fromArray(array $values): self
    {
        return new self(
            (bool) ($values['ready'] ?? false),
            is_string($values['code'] ?? null) ? $values['code'] : null,
            is_string($values['step'] ?? null) ? $values['step'] : null,
            is_array($values['invalid'] ?? null) ? $values['invalid'] : [],
            is_array($values['warnings'] ?? null) ? array_values($values['warnings']) : [],
            is_int($values['checked_at'] ?? null) ? $values['checked_at'] : null,
        );
    }
}
