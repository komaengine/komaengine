# Installing KomaEngine

Pick the guide that matches where your site will run. Each guide goes from an
empty account or server to a working site, one step at a time.

| Where you are installing | Guide |
|---|---|
| Hosting with **Plesk**. You manage the site under **Websites & Domains**, and its files are in a folder called `httpdocs`. | [Plesk](plesk.md) |
| Hosting with **cPanel**. You see tools such as **File Manager** and **MySQL Databases**, and your site's files are in `public_html`. | [cPanel](cpanel.md) |
| A server (VPS) running **Ubuntu**, reached over SSH, with no control panel. | [Ubuntu server](ubuntu-vps.md) |
| Your own server, and you are comfortable with **Docker**. | [Docker Compose](docker.md) |
| Another control panel (DirectAdmin, CyberPanel, a host's own panel) or a setup not listed here. | [Flat-file reference](shared-hosting.md) |
| You are working on KomaEngine's own code. | [Local development](local.md) |

Not sure which panel you have? Sign in to your hosting account and look at the
page title and logo. Plesk and cPanel both show their name on the sign-in page
and in the browser tab.

## What you need

The Plesk, cPanel, and Ubuntu guides install the **release ZIP**: a folder of
ready-to-run PHP files, with everything already built. It is the file named
`komaengine-YYYYMMDD-HHMMSS.zip` on the
[download page](https://komaengine.com/download/); GitHub's **Source code**
downloads lack `vendor/` and the built assets, and cannot be installed. You do
not need Composer, Node, or Git on the server. You need:

- **A domain or subdomain** for the site, for example `manga.example.com`.
- **PHP 8.3, 8.4, or 8.5** with these extensions: GD, ZIP, PDO MySQL,
  mbstring, intl, bcmath, and fileinfo. Most hosts enable all of them; the
  guides show how to check. Keeping media in an S3-compatible bucket
  instead of on the server's disk also needs `curl` and `SimpleXML`
  ([Media storage](../storage.md)).
- **A MySQL or MariaDB database** and a database user. KomaEngine is tested with
  MariaDB 11.8 and MySQL 8.4.
- **Terminal access**: SSH, or the terminal built into the control panel.
  A few setup commands cannot be run any other way, so a host with no terminal
  at all cannot install KomaEngine from the ZIP.
- **Control of the document root**: you must be able to choose which folder the
  domain serves. KomaEngine's `public/` folder has to be that folder (see
  below).
- **A cron job** (scheduled task) that can run every minute, for scheduled
  chapters and archive imports.
- **HTTPS**. Every guide sets up a free Let's Encrypt certificate.

## Why the `public/` folder matters

The ZIP unpacks into one `komaengine` folder:

```text
komaengine/                 the application: private, never reachable from the web
├── .env                    your settings, database password, and secret key
├── app/  config/  vendor/  KomaEngine's code
├── storage/                manga pages, uploads, logs, and cache
└── public/                 the ONLY folder the web server may serve
    ├── index.php
    └── build/
```

The domain must point at `komaengine/public`, not at `komaengine`. Hosts
usually make the domain serve `httpdocs` or `public_html`; if you unpack the
ZIP into that folder unchanged, anyone could download your `.env` file with the
database password and the secret key. Each guide shows how to unpack the ZIP
**next to** the web folder and point the domain at `public/` instead. The
installer checks this and will not continue until the document root is
correct.

## Mail

KomaEngine starts in **log mode**: mail it would send is written to
`storage/logs` instead and never leaves the server. That is enough to run a
site, but readers cannot reset a forgotten password.

To send real mail, open **Settings → Mail** in the admin:

1. Set the **From address** to one your mail host lets you send as, and a
   **From name**.
2. Under **How mail is sent**, choose **SMTP server** and fill in the host,
   port, encryption, username, and password your mail provider gives you
   (or choose sendmail on a server that has it). The password is encrypted
   with the application key before it is stored.
3. Save, then use **Send a test message**, which goes to the administration
   email under **General**. Check that it arrived.

While mail goes through SMTP or sendmail and a From address is set, the
sign-in page shows **Forgot your password?** and readers can reset their
password by email; in log mode the link is hidden and the reset pages answer
404. A changed account email also sends a notice to the old address.

Links in emails are built from `APP_URL`, so it must be the site's real address,
`https://` and any subdirectory included. A wrong `APP_URL` sends people a
link to the wrong place. Docker operators can also set the `MAIL_*`
variables in their environment file instead of using the screen.

## After installing

- **Back up**: the [recovery guide](recovery.md) covers full-site backup,
  verification, and restore.
- **Update**: never unpack a new version over the running site. Follow
  [Update and rollback](shared-hosting.md#update-and-rollback).
- **Behind a proxy or a CDN**, such as Cloudflare or an Nginx in front of Docker:
  [name it](reverse-proxy.md), so that KomaEngine can tell your visitors apart.
- **Work as a team**: have an editor
  [review chapters before they are published](../team-review.md).
- **Mark your pages**: [add your logo or a line of text](../watermark.md) to them.
- **Earn from your site**: sell chapters with
  [Premium Chapters](../premium-chapters.md), or show ads with
  [Koma Ads](../koma-ads.md). Both are free plugins that you install from
  **Plugins → Add new**.
- **Problems**: see [Troubleshooting](troubleshooting.md).
- **Check a download**: the [supply-chain guide](../SUPPLY_CHAIN.md) explains
  how to verify the ZIP's signature before installing.
