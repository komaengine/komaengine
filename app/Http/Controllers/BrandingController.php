<?php

namespace App\Http\Controllers;

use App\Branding\SiteBranding;
use App\Media\MediaDelivery;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * Serves the site logo and icon. File names carry a content hash, so a
 * response never changes and may be cached for a year.
 */
class BrandingController extends Controller
{
    protected const MIME_TYPES = [
        'webp' => 'image/webp',
        'png' => 'image/png',
        'jpg' => 'image/jpeg',
    ];

    public function __invoke(string $file, MediaDelivery $media): BinaryFileResponse
    {
        return $media->immutableFile(
            SiteBranding::DIRECTORY.'/'.$file,
            self::MIME_TYPES[pathinfo($file, PATHINFO_EXTENSION)],
        );
    }
}
