<?php

namespace App\Install;

use Illuminate\Support\Facades\File;

/**
 * public/robots.txt as the installer writes it on a ZIP install. The web server
 * answers with this file before KomaEngine's own /robots.txt is asked, so it has
 * to follow Settings → Discourage search engines.
 */
class RobotsFile
{
    private const KEEP_OUT = "User-agent: *\nDisallow: /\n";

    private const WELCOME = "User-agent: *\nDisallow:\n";

    public function exists(): bool
    {
        return File::exists($this->path());
    }

    public function writable(): bool
    {
        return File::isWritable($this->path());
    }

    public function write(bool $discourage): void
    {
        File::put($this->path(), $this->text($discourage));
    }

    /**
     * Bring the installer's file in line with the setting. A file someone else
     * wrote stays as it is. False when it had to change and could not.
     */
    public function follow(bool $discourage): bool
    {
        if (! $this->exists()) {
            return true;
        }

        $current = File::get($this->path());

        if ($current === $this->text($discourage) || ! in_array($current, [self::KEEP_OUT, self::WELCOME], true)) {
            return true;
        }

        if (! $this->writable()) {
            return false;
        }

        $this->write($discourage);

        return true;
    }

    protected function path(): string
    {
        return public_path('robots.txt');
    }

    private function text(bool $discourage): string
    {
        return $discourage ? self::KEEP_OUT : self::WELCOME;
    }
}
