# KomaEngine

KomaEngine is a self-hosted publishing platform for manga and webcomics. It
gives creators, publishers, studios, archives, and authorized translation teams
a reader-friendly public site and an admin for publishing series and chapters,
on their own server and under their own control.

KomaEngine Community Edition is free and open source under the
[MIT License](LICENSE). Website: [komaengine.com](https://komaengine.com).

## What it does

- A public catalog and reader with right-to-left, left-to-right, and vertical
  reading, four built-in themes, and comments with moderation.
- Reader accounts with an account page for profile, password, and their own
  comments, which plugins can add sections to.
- An admin for series, chapters, pages, genres and tags, users and roles,
  settings, and API tokens.
- Chapter publishing from the browser or a token-authenticated bulk API, with
  scheduled releases.
- Publishing as a team, if you want it: an editor
  [reviews each chapter](docs/team-review.md) before readers see it. Uploaders can
  work on their own drafts either way.
- Local image processing. Manga media is kept in protected storage and served
  through routes that respect visibility and mature-content settings.
- Your [watermark](docs/watermark.md) on chapter pages, if you turn it on: a logo or
  a line of text. Every original is kept, so you can change or remove it later.
- Media on the server's disk, the default, or in a private S3-compatible
  bucket in your own provider account, chosen in the installer, in
  **Settings**, or in the server environment. KomaEngine still serves every
  image itself, moves an existing site's media either way with every copy
  verified, backs up and restores bucket media like local media, and can
  link the images anyone may see on an optional CDN. Bucket storage was
  tested against an S3-compatible test server, not a real provider; see
  [Media storage](docs/storage.md).
- Portable series archives (Koma Archive v2, with v1 still importable) for
  moving series between sites, with queued, retryable imports.
- Theme and plugin extension points, including optional support links and ad
  spots that a plugin can fill on public pages and in the reader, plus a bundled
  Members-only chapters plugin, off until you enable it, that keeps chosen
  chapters for signed-in readers. KomaEngine itself stores no ad code.
- A web installer protected by a setup token generated on the server, and an
  operational health check, `koma:doctor`.
- Full-site backup, independent verification, and guarded restore for SQLite,
  MySQL, and MariaDB.
- One-click updates on hosting that supports them: an administrator starts
  the update on **Updates**, and KomaEngine checks the signed release, switches to it
  under maintenance, and rolls back by itself if the new version fails its
  checks. It updates only on that click, or, if you turn on automatic patch
  updates, to a patch release (such as 1.3.0 to 1.3.1) at night. Docker
  installs, and hosts that cannot, update by hand; see
  [Can this site update itself?](docs/install/shared-hosting.md#can-this-site-update-itself).
- Paid chapters, if you want them: **Premium Chapters**, a free first-party
  plugin installed from **Plugins → Add new**, sells your own chapters as
  one-time unlocks and a site-wide subscription through your own Stripe
  account. KomaEngine takes no cut and never sees the payments. Subscribers see no
  ads, unless you turn that off; see [Premium Chapters](docs/premium-chapters.md).
- Ads, if you want them: **Koma Ads**, another free first-party plugin, puts your
  own ad network's code, or a sponsor's banner, on your pages and in the reader;
  see [Koma Ads](docs/koma-ads.md).

## Who it is for

KomaEngine is for authorized publishing. Each operator is responsible for
confirming that they may publish their works and for supplying their own public
contact and policy information under **Settings → Privacy & Legal**. KomaEngine
does not determine publication rights or an operator's legal obligations.

## Install

Start at [Installing KomaEngine](docs/install/README.md), which helps you pick
a guide and lists what you need. The Plesk, cPanel, Ubuntu, and flat-file
guides install the release ZIP, `komaengine-YYYYMMDD-HHMMSS.zip`, from the
[download page](https://komaengine.com/download/); GitHub's **Source code**
downloads cannot be installed.

| Path | Use it when |
|---|---|
| [Plesk](docs/install/plesk.md) | Your hosting uses Plesk. Upload the release ZIP. |
| [cPanel](docs/install/cpanel.md) | Your hosting uses cPanel. Upload the release ZIP. |
| [Ubuntu server](docs/install/ubuntu-vps.md) | You have a VPS with Ubuntu and SSH, and no control panel. |
| [Docker Compose](docs/install/docker.md) | You run your own server. Includes MariaDB, a queue worker, and the scheduler. |
| [Flat-file reference](docs/install/shared-hosting.md) | Another control panel, or you want the detail behind each step. |
| [Local development](docs/install/local.md) | You are working on KomaEngine itself on your own machine. |

Requirements: PHP 8.3, 8.4, or 8.5 with GD, ZIP, PDO, mbstring, intl, bcmath,
and fileinfo; SQLite, MySQL, or MariaDB; and local disk or an S3-compatible
bucket for media ([Media storage](docs/storage.md)). Only a bucket also needs
PHP's `curl` and `SimpleXML`. If something
goes wrong, start with [Troubleshooting](docs/install/troubleshooting.md). Back
up your site as described in the [recovery guide](docs/install/recovery.md).

## Verify a download

Every release ZIP and container image is built from an exact Git commit and
signed, with a software bill of materials and build provenance. The
[supply-chain guide](docs/SUPPLY_CHAIN.md) explains how to check a download
before you install it.

## Extend it

- [Theme development](docs/theme-development.md)
- [Plugin development](docs/plugin-development.md)
- [Bulk chapter API](docs/bulk-upload-api.md)
- [Koma Archive v2](docs/koma-archive-v2.md) and the
  [v1 compatibility contract](docs/koma-archive-v1.md)
- [Full-site backup format](docs/koma-site-backup-v1.md)
- [Image processing](docs/image-processing.md)
- [Operations and recovery policy](docs/OPERATIONS_RECOVERY_POLICY.md)

## Privacy

The core does not collect, store, send, or display analytics data, and the
server makes no outbound requests unless an administrator asks for one:
update checks, once turned on, fetch komaengine.com's public release files
once a day; **Check now** on Updates fetches the signed release manifest (and
the signed directory when plugins or themes from it are installed); starting
an update fetches the manifest again and downloads the release ZIP; and **Add new**
under Plugins or Themes fetches the signed directory. None of these send
anything about the site. `KOMA_UPDATE_CHECK=false` keeps update checks,
**Check now**, and one-click updates off, `KOMA_SELF_UPDATE=false` turns off
one-click updates alone, and `KOMA_EXTENSION_INSTALLS=false` turns off the
directory. A site that keeps media in a bucket also connects to that
bucket's endpoint, with the key an administrator configured, and to nothing
else for media. Visitors'
browsers do make outside requests: the admin, installer, and built-in
themes load their fonts from Google Fonts, and on a site with a CDN set
they load the images anyone may see from that CDN. The core provides no
payment, paywall, advertising, object-storage, or CDN service. Plugins that add remote scripts, advertising, analytics, or other
providers own those integrations and their data, retention, consent, and
third-party terms.

## Koma Cloud

Koma Cloud, managed hosting for operators who would rather not run their own
server, is planned and not available yet. There is no paid edition and there
are no paid add-on modules: KomaEngine is the MIT Community Edition, and it
stays fully usable without a license service, telemetry, or a managed service.

## Releases

What each release contains, and what it knowingly leaves out, is in the
[changelog](CHANGELOG.md). Security fixes are made for the latest release.

## Contributing and security

Contributions are welcome; read [CONTRIBUTING.md](CONTRIBUTING.md) first, and
please follow the [code of conduct](CODE_OF_CONDUCT.md). To report a
vulnerability, do not open an issue: follow the [security policy](SECURITY.md).
