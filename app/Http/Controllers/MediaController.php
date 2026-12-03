<?php

namespace App\Http\Controllers;

use App\Media\MediaDelivery;
use App\Models\Chapter;
use App\Models\Page;
use App\Models\Series;
use App\Publishing\ChapterAccess;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class MediaController extends Controller
{
    public function series(Series $series, string $variant, MediaDelivery $media): BinaryFileResponse
    {
        $path = match ($variant) {
            'cover' => $series->cover_path,
            'thumbnail' => $series->cover_thumbnail_path ?: $series->cover_path,
            default => null,
        };

        return $media->protectedFile($path);
    }

    public function page(
        Request $request,
        Series $series,
        Chapter $chapter,
        Page $page,
        MediaDelivery $media,
        ChapterAccess $access,
    ): BinaryFileResponse {
        // Any denial is a 404 with no bytes, so a locked page looks exactly
        // like a missing one.
        abort_if($access->decide($chapter, $request->user(), ChapterAccess::MEDIA)->denied(), 404);

        return $media->protectedFile($page->image_path);
    }
}
