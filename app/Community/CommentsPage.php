<?php

namespace App\Community;

use Illuminate\Http\Request;

/** The page of a discussion a form was sent from, so its answer goes back there. */
final class CommentsPage
{
    public const PARAMETER = 'comments_page';

    /** @return array<string, int> The query to add to the discussion's address; empty for the first page. */
    public static function from(Request $request): array
    {
        parse_str((string) parse_url((string) $request->headers->get('referer'), PHP_URL_QUERY), $query);
        $page = filter_var($query[self::PARAMETER] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 2]]);

        return $page === false ? [] : [self::PARAMETER => $page];
    }
}
