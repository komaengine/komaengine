<?php

namespace App\Media\Watermark;

enum MarkOutcome
{
    case Marked;

    case Removed;

    /** It already was as asked. */
    case Unchanged;

    /** Someone changed or deleted the page meanwhile, so it was left alone. */
    case Superseded;

    /** It cannot be done; the page is as it was. */
    case Skipped;

    /** Its files could not be read or stored, though they may be later. Only LibraryMarker says so. */
    case Failed;
}
