<?php

namespace App\Http\Controllers;

use App\Media\MediaCdn;
use App\Media\MediaDelivery;
use App\Media\PublicMedia;
use App\Models\Chapter;
use App\Models\Page;
use App\Models\Series;
use App\Publishing\ChapterAccess;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class MediaController extends Controller
{
    public function series(Series $series, string $variant, MediaDelivery $media, MediaCdn $cdn, PublicMedia $public): Response
    {
        $path = match ($variant) {
            'cover' => $series->cover_path,
            'thumbnail' => $series->cover_thumbnail_path ?: $series->cover_path,
            default => null,
        };

        // A CDN may keep a cover only when its series is public to everyone.
        return $cdn->enabled() && $public->series($series)
            ? $media->sharedFile($path)
            : $media->protectedFile($path);
    }

    public function page(
        Request $request,
        Series $series,
        Chapter $chapter,
        Page $page,
        MediaDelivery $media,
        ChapterAccess $access,
        MediaCdn $cdn,
        PublicMedia $public,
    ): Response {
        // Any denial is a 404 with no bytes, so a locked page looks exactly
        // like a missing one.
        $decision = $access->decide($chapter, $request->user(), ChapterAccess::MEDIA);
        abort_if($decision->denied(), 404);

        // A CDN may keep a page only when a signed-out visitor may load it
        // too (rule E). For a signed-out viewer that is the decision above.
        if ($cdn->enabled()) {
            $chapter->setRelation('series', $series);

            if ($public->chapter($chapter, $request->user() === null ? $decision : null)) {
                return $media->sharedFile($page->image_path);
            }
        }

        return $media->protectedFile($page->image_path);
    }
}
