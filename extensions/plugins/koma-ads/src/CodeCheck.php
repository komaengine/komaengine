<?php

namespace KomaEngine\KomaAds;

use Dom\HTMLDocument;

/**
 * Finds pasted code that would break the page around it: code that ends in the
 * middle of a tag, a comment, or an element, or that closes more than it
 * opened. It says nothing about what the code does.
 */
final class CodeCheck
{
    /** What is wrong, in a sentence, or null. */
    public static function problem(string $code): ?string
    {
        // Before 8.4, PHP has no parser that reads a page as browsers do, so
        // only code that breaks off in a comment or a script is found.
        if (! class_exists(HTMLDocument::class)) {
            return self::unfinished($code);
        }

        $problem = self::parsed($code);

        // Where both find something, this says it more clearly.
        return $problem === null ? null : self::unfinished($code) ?? $problem;
    }

    /** Whether the code writes into the page while that loads. */
    public static function writes(string $code): bool
    {
        return preg_match('/document\s*\.\s*write(?:ln)?\b/', $code) === 1;
    }

    /** Puts the code in a page, as the site does, and looks at where it ends. */
    private static function parsed(string $code): ?string
    {
        // Browsers that run scripts read <noscript> as text, as every one does
        // with <noembed>. This parser runs none.
        $code = preg_replace('/(<\/?)noscript(?=[\s\/>])/i', '$1noembed', $code);
        $page = HTMLDocument::createFromString(
            '<!DOCTYPE html><main><section><article><aside id="spot"><div id="ad">'.$code.'<wbr id="end"></div><wbr id="after">',
            LIBXML_NOERROR,
            'UTF-8',
        );
        $end = $page->getElementById('end');
        $after = $page->getElementById('after');

        // A tag that is cut off takes the marker's id along with it.
        if ($end?->localName !== 'wbr') {
            return 'It has a tag that is cut off or never closed.';
        }

        // The elements around the end of the code, from the inside out.
        $open = [];
        for ($element = $end->parentElement; $element !== null && $element->id !== 'ad'; $element = $element->parentElement) {
            $open[] = $element->localName;
        }

        return match (true) {
            $element === null => 'It closes a tag that it never opened.',
            $after?->parentElement->id === 'spot' => null,
            $open === [] => 'It opens a tag that it never closes.',
            default => 'It opens a <'.end($open).'> that it never closes.',
        };
    }

    private static function unfinished(string $code): ?string
    {
        preg_match_all(
            '/<(?:!--|(script|style|iframe|noscript|textarea|title)(?=[\s\/>])).*?(?:(?(1)<\/\1(?=[\s\/>])|--!?>)|(\z))/is',
            $code,
            $found,
            PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL,
        );
        $last = end($found);

        return match (true) {
            $last === false || $last[2] === null => null,
            $last[1] === null => 'It opens a comment (<!--) that it never closes.',
            default => 'It opens a <'.strtolower($last[1]).'> that it never closes.',
        };
    }
}
