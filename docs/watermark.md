# Adding a watermark to pages

KomaEngine can draw your logo or a line of text on each new page, and on the pages
already on your site. It is off until an administrator turns it on under
**Settings → Media & Storage → Watermark**. It needs KomaEngine 1.5 or later.

Readers get the marked copy. The original stays on your site beside it, unchanged,
and no reader can open it.

## Setting it up

1. Choose **A logo** or **A line of text**.
2. For a logo, upload a PNG, JPEG, or WebP of up to 4 MB. One with a transparent
   background works best. It is scaled to fit 1,200 × 1,200 pixels and is separate
   from the site logo. It is stored as soon as you pick it. If the watermark
   already uses a logo, new pages get the new one from then on.
3. For text, type up to 60 characters. It is drawn in white with a dark edge, so
   it shows on white paper and on black panels.
4. Set the position, size, and opacity. The preview shows the result on the second
   page of your newest published chapter, or on a sample page if it cannot be shown.
   Nothing is stored for the preview.
5. Save the settings.

| Setting | Choices | Default |
|---|---|---|
| Position | A corner, bottom center, or center | Bottom right |
| Size | 5% to 50% of the page's width | 20% |
| Opacity | 10% to 100% | 60% |

A tall logo is made smaller than its size setting where it would cover more than
half of the page's height, and a text of a few letters is drawn narrower, so that
it is not too tall.

## Which pages are marked

| Pages | Marked |
|---|---|
| New chapters from the upload page or the upload API | Yes |
| A page that replaces another | Yes |
| Chapters from an imported archive | Yes |
| Pages already on your site when you turn it on or change it | Not until you [add it to them](#pages-already-on-your-site) |
| Covers, the site logo, and the site icon | No |

Turning the watermark off stops it for new pages. It does not remove it from pages
that carry it. The Watermark panel says how many pages carry the current mark, an
earlier one, or none.

## Pages already on your site

Under **Pages already on this site** in the Watermark panel:

- **Add to … pages** puts the saved watermark on every page that has none or an
  earlier one.
- **Remove from … pages** shows the originals again and deletes the marked copies. If
  the watermark is still on, new pages keep getting it.

Both first say how many pages it is and whether a queue worker is there. Adding also
says about how much storage it takes and how much is free. Readers can keep reading
while it runs.

The queue worker does the work, a minute at a time. You can leave the page and come
back.

- **Pause** stops after the page at hand, and **Resume** goes on from there. If the
  worker or the server stops, the panel says so after three minutes, and Resume does
  the same.
- **Cancel** leaves a mix: the pages done so far are changed, and the others are not.
- If you save a changed watermark meanwhile, it starts again with the new one. If you
  turn the watermark off, it ends.
- Pages that cannot be marked, such as animated images, are listed and stay as they
  were. If the storage itself fails, it stops and says so.
- It stops before a local disk has less than 256 MB free. On shared hosting, PHP may
  report the space of the whole server and not of your account, so check your quota.

It does not start during a media move, an archive import, an update, or a full-site
backup. A move, an update, or a backup does not start until it is finished or paused.
An archive import may start meanwhile. With one queue worker, the two take turns.

**After you restore an older database**, some pages may name marked copies that have
been replaced since, and readers do not see those pages. Remove the watermark from all
pages, then add it again. The originals are still there.

### From the command line

A site without a queue worker, or with `QUEUE_CONNECTION=sync`, does the same on the
server:

```bash
php artisan koma:watermark apply
php artisan koma:watermark remove
php artisan koma:watermark status
```

Ctrl+C pauses it, and the same command goes on from there. It also takes over a run
that was started in Settings. `--json` prints the result as JSON.

Run it as the user that the website runs as. It refuses to run as root, because the
web server could not read the files. With Docker:

```bash
docker compose --env-file ../koma.docker.env exec app \
  gosu www-data php artisan koma:watermark apply
```

## What it costs

- **Storage.** A marked page takes about twice the storage, because its original is
  kept. Backups grow the same way. **Media stored** in the Storage panel counts
  both files.
- **Upload time.** Processing an upload takes about twice as long.
- **Long uploads.** A web request adds marks for up to 45 seconds, or three quarters
  of PHP's `max_execution_time` if that is shorter. Saving the pages counts too, so on
  a slow server a chapter with large pages can reach that. Pages after that are saved
  without a mark, and the queue worker adds it a little later. Without a worker they
  stay unmarked until you run `php artisan koma:watermark apply`. Imports run in the
  background and have 40 minutes.
- **Memory.** A page that needs more memory than PHP's `memory_limit` allows is
  saved without a mark. The largest imported pages need `256M`.

## With a CDN

When a page gets a watermark or loses it, KomaEngine links the new image at once, under
a new address. A copy that your CDN already holds stays at its old address for up to an
hour, and anyone who has that address can open it until then. To remove such copies
sooner, purge `/media/` at your CDN. See
[What can stay cached](storage.md#what-can-stay-cached).

## Exports, backups, and moves

An exported series contains the originals, so it can be marked again, or not, where
it is imported. Full-site backups and moves to another storage include the
originals, the marked copies, and the logo.

## What the server needs

- PHP's GD extension with WebP, which the marked copies are saved as.
- FreeType in GD for text. Without it, only a logo is offered.
- PHP's EXIF extension for imported JPEG pages that carry camera data. Without it, those
  pages stay unmarked.

**System → Health** shows whether the watermark is on and whether the server can
draw it.

If your site runs on several web servers, they must share one `storage/` folder while
the watermark is added to existing pages. Otherwise two of them can work on the same
page. Your originals are safe either way.

The text uses Noto Sans Bold, which covers Latin, Greek, and Cyrillic letters. The
settings refuse characters it does not have, such as Japanese ones. Use a logo for
those.
