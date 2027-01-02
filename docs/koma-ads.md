# Koma Ads

Koma Ads is a free, first-party KomaEngine plugin for showing ads on your site.
You paste the code your ad network gave you, or add a banner for a sponsor of your
own, choose where it shows, and it is on your pages. KomaEngine is not an ad
network: the account, the ads, and the money are between you and your network or
your sponsor.

It needs KomaEngine 1.5 or later and PHP 8.3 or later. It is MIT-licensed like the
rest of KomaEngine, and it is not in the release ZIP or the Docker image: you
install it only if you want it.

1. [Before you paste code](#before-you-paste-code)
2. [Install and turn on](#install-and-turn-on)
3. [Add an ad](#add-an-ad)
4. [Add a sponsor's banner](#add-a-sponsors-banner)
5. [Views and clicks](#views-and-clicks)
6. [Where ads never show](#where-ads-never-show)
7. [ads.txt](#adstxt)
8. [When an ad does not show](#when-an-ad-does-not-show)
9. [Who can add ads](#who-can-add-ads)
10. [Backups and removal](#backups-and-removal)

## Before you paste code

- **The code runs in your readers' browsers.** It comes from your ad network, not
  from KomaEngine, and KomaEngine cannot check what it does. It can track readers,
  change what your pages show, and send readers elsewhere. Paste only code from a
  network you trust.
- **You may need your readers' consent.** In the European Union, the United Kingdom,
  and many other places, readers must agree before ads or tracking load.
  KomaEngine does not add a consent notice. Most ad networks offer one for their own
  ads, so ask yours.
- **Say so in your privacy policy.** Set its address under **Settings → Privacy &
  Legal**.
- **Check your network's rules.** Many do not allow mature work, copied work, or the
  same ad several times on one page.

Koma Ads itself stores nothing about your readers: no cookies, no addresses, and
no accounts. Of your own banners it keeps only how many views and clicks each had in
a day. Your network may store more.

## Install and turn on

1. In the admin, open **Plugins → Add new**, find **Koma Ads**, and click
   **Install**. Then click **Enable** on the Plugins screen. **Ads** appears in the
   menu.
2. Open **Settings → Monetization** and turn on **Enable Community advertising**.
   While it is off no ad shows, and the Ads page says so.

## Add an ad

Open **Ads → Add an ad**.

| Setting | What it does |
|---|---|
| **Name** | For you only. Readers never see it. |
| **Code** | What your network gave you: all of it, unchanged, up to 50,000 characters. Code that would break your pages, such as a script that is cut off, is not saved, and the page says what is wrong. A server with PHP 8.4 or later finds more of these than one with 8.3. |
| **Where it shows** | One place or several. See the list below. |
| **Between pages** | After which page of a chapter it shows first, and how often after that. Leave the second number empty to show it once. |
| **First day**, **Last day** | Both are included, in your site's time zone (**Settings → General**). Leave them empty to show the ad until you turn it off. |
| **Reserved height** | Keeps that much room free, so that the page does not jump when the ad loads. |
| **Show on mature series** | Off by default. While it is off, the ad stays off mature series and their chapters. It also stays off the home and browse pages for anyone who can see mature series there. |
| **This ad is on** | Turns the ad off without deleting it. You can also do that from the list. |

| Place | Where that is |
|---|---|
| Below the header, in the footer | On the home, browse, and series pages |
| Home page | After the latest updates, or at the end of the page, depending on your theme |
| Browse page | Below the results |
| Series pages | Between the chapters and the comments |
| Reader, above the first page | In vertical reading only |
| Reader, between pages | In vertical reading only, and never after the last page |
| Reader, below the chapter | Above the comments, in every reading mode |

When several ads share a place, which one a reader sees is up to chance at every
visit. Between the pages of a chapter, no ad comes again until the others that may
show there have had their turn.

**The preview** runs the code in a closed frame that cannot reach your site or your
account. Many networks show nothing there because the frame is not a page of your
site, so an empty preview does not mean that the code is wrong.

**To check your ads, open your site in a private window.** You and everyone else who
can open the admin see no ads, so that ad code never runs in a browser that can
change your site. **Show ads to your team** on the Ads page changes that. Leave it
off unless you need it. Clicking your own ads can get your account closed by the
network.

## Add a sponsor's banner

If somebody pays you directly for a place on your site, you need no code. Open
**Ads → Add a banner**.

| Setting | What it does |
|---|---|
| **Name** | For you only. It is also in the file you can send to your sponsor. |
| **Image** | A JPEG, PNG, or WebP image of up to 8 MB that does not move. It shows at its own size, or smaller where there is less room, so use the size you want it to have. An image larger than 1940 × 1200 pixels is made smaller. |
| **Link** | The page your sponsor wants readers to open: a full address that starts with `https://` or `http://`. It opens in a new tab. |
| **What the banner says** | Read aloud to readers who cannot see the image. |

The places, the days, **Show on mature series**, and the switch work as they do for
[an ad](#add-an-ad). Banners and ads that share a place take turns.

Every banner has the word **Sponsored** above it, and its link is marked as paid for
(`rel="sponsored nofollow"`), as search engines ask. Your country may have more rules
for advertising.

To run a banner for a month, set **First day** and **Last day**. It starts and stops
on its own, and its counts stay until you delete it.

## Views and clicks

The list shows both totals for every banner. Click them for the totals of each day, and
for **Download CSV**, a file your sponsor can open in a spreadsheet.

- **A view** is counted when at least half of the banner has been on screen for one
  second, once each time a page is opened, however often the banner is on that page.
- **A click** is counted when somebody follows the banner's link.
- **You and your team are not counted while signed in**, even with **Show ads to your
  team** on. When you check your banners in a private window, you count as a reader.

**The counts are approximate.** Tell your sponsor so. Views leave out readers who block
scripts, and many ad blockers hide banners altogether. Robots, and readers who open
the same page many times, can add to both.

One internet address can add up to 60 views and 30 clicks to a banner in a minute.
What comes on top of that is not counted, but the link still works. If your site is
behind a proxy or a CDN, all your readers count as one address, and a busy site counts
too few, until you [name the proxy](install/reverse-proxy.md).

A banner that is much taller than the screen of a phone may never have half of itself
in view there, so it counts clicks but few views. Wide banners do not have that
problem.

Only the totals of each day are kept, and nothing about who saw or clicked a banner.
For the limit, addresses are sorted into 256 groups, and only how much each group has
just added is noted.

## Where ads never show

- On a locked chapter's page and in the preview of a chapter.
- On account, sign-in, and age-check pages, on error pages, and on the pages of other
  plugins.
- To anyone who can open the admin, unless you turn on **Show ads to your team**.
- To a reader another plugin has made ad-free. Subscribers of
  [Premium Chapters](premium-chapters.md#no-ads-for-subscribers) are, unless you turn
  that off there.

## ads.txt

Most networks ask for a file at `https://your-site/ads.txt` that names who may sell
your ads. They tell you the lines to put in it. KomaEngine has no screen for it yet,
so add the file yourself:

**Shared hosting, cPanel, Plesk, or a VPS.** Create a text file named `ads.txt` in the
`public/` folder of your site, next to `index.php`, and paste the lines. One-click
updates keep it. When you update by hand, copy it to the new folder, as you do with
`public/robots.txt`.

**Docker.** Save the lines as `ads.txt` next to `docker-compose.yml`, and make the
file readable by everyone (`chmod 644 ads.txt`). Create `compose.override.yaml` beside
it, or add to the one you have:

```yaml
services:
  app:
    volumes:
      - ./ads.txt:/var/www/html/public/ads.txt:ro
```

Then start the site again as you usually do. After changing the file, restart the
`app` service.

Open `https://your-site/ads.txt` to check: it must show your lines and nothing else.
Networks can take a day or more to notice it.

## When an ad does not show

Go through these in order:

1. Is there a notice on the Ads page that advertising is off?
2. Does the list say **Running** next to the ad?
3. Are you signed in? Use a private window, and turn off your ad blocker there.
4. Is the place one you can see now? The places above and between pages need vertical
   reading, and an ad after page 10 needs a chapter with more than ten pages.
5. Is it a mature series, or can the visitor see mature series in the lists? Then the
   ad needs **Show on mature series**.
6. Does your network know this site? Many show nothing until they have approved it, or
   have no ad for this visitor.

**Nothing appears above or between pages.** Those places are filled once vertical
reading starts. Code that uses `document.write()` can do nothing by then, and the Ads
page says so next to the ad. It cannot tell when the code loads a script that does the
same. Ask your network for asynchronous code, or choose other places.

**Between pages, one ad shows in place of another.** Some networks' codes set their
options in one script and read them in the next. Two of those in one chapter can mix
them up. Use one of them between pages, and the other somewhere else.

**Saving fails with "403 Forbidden" or without a message.** Some hosts have a firewall
that blocks forms with `<script>` in them. Ask your host to allow it for
addresses on your site that start with `/livewire`.

**The same ad shows in only one of several places.** Some networks fill each ad unit
once on a page. Make one unit per place at your network, and add each as its own ad.

## Who can add ads

Only administrators, for code and for banners, because of the permission
`configure_monetization`. **Users &
Roles** shows who has it. KomaEngine has no screen to give it to another role, but a
plugin or your own code can.

Before you do that, know what it means. Whoever has this permission can run any code on
the pages your readers open. It can read what is on the page, act as the reader who
opened it, and show anything in place of your site. With **Show ads to your team** on,
that includes you: such code could make its author an administrator. Give it only to
people you would trust with your site itself.

## Backups and removal

A [full-site backup](install/recovery.md) includes your ads, the images and counts of
your banners, and the plugin.

Deleting a banner deletes its image and its counts too, so download the counts first if
your sponsor wants them.

Disabling the plugin takes its ads off your pages at once and keeps them for when you
enable it again. Deleting the plugin on the Plugins screen also keeps them. They are in
the database tables `plugin_koma_ads_ads` and `plugin_koma_ads_totals`, and the images are
in the folder `plugins/koma-ads` of your media storage.

## Versions

### 1.0.0

The first version in the plugin directory.
