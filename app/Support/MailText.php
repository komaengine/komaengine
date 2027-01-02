<?php

namespace App\Support;

use Illuminate\Support\HtmlString;

/** Text and links for emails. */
final class MailText
{
    /**
     * One line of an email that shows exactly these characters. Laravel reads
     * lines as Markdown, so `[text](address)` in a comment or a chapter title
     * would otherwise arrive as a link from this site.
     */
    public static function plain(string $text): HtmlString
    {
        $line = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);

        return new HtmlString(preg_replace_callback(
            '/[!-\/:-@\[-`{-~]/',
            fn (array $match): string => '&#'.ord($match[0]).';',
            $line,
        ));
    }

    /**
     * A page of this site. It is built from `APP_URL`, never from the
     * request's host, so a forged `Host` header cannot put another site's
     * address in an email.
     *
     * @param  array<string, mixed>  $parameters
     */
    public static function url(string $route, array $parameters = []): string
    {
        $path = route($route, $parameters, false);

        // `route(…, false)` keeps the request's base path, which `APP_URL`
        // already carries on a site installed in a subdirectory.
        $base = rtrim((string) config('app.url'), '/');
        $basePath = (string) parse_url($base, PHP_URL_PATH);
        if ($basePath !== '' && str_starts_with($path, $basePath.'/')) {
            $path = substr($path, strlen($basePath));
        }

        return $base.$path;
    }
}
