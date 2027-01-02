# Premium Chapters

Premium Chapters is a free, first-party KomaEngine plugin for selling your
own chapters: one-time chapter unlocks, one site-wide subscription, and early
access for paid chapters. Readers pay on Stripe's hosted Checkout page, through
**your own Stripe account**. KomaEngine supplies the plugin; it takes no cut,
runs no payment service, and never sees the payments or card details. The
Stripe relationship is yours, and so is the responsibility for what you sell:
sell only work you have the right to sell.

It needs KomaEngine 1.3 or later to install from the directory (the features
it uses arrived in 1.2) and PHP 8.3 or later. It is MIT-licensed like the rest
of KomaEngine, and it is not in the release ZIP or the Docker image: you
install it only if you want it.

1. [Install and enable](#install-and-enable)
2. [Connect Stripe](#connect-stripe): the currency, keys, the webhook, and
   the subscription plan
3. [Prices and early access](#prices-and-early-access)
4. [Refunds, disputes, and reconcile](#refunds-disputes-and-reconcile)
5. [Backups and the application key](#backups-and-the-application-key)
6. [Try it in Stripe test mode](#try-it-in-stripe-test-mode) before taking
   real payments, then [go live](#going-live)
7. [Versions](#versions)

## What readers see

- A paid chapter shows a locked page that says what it costs, for example
  "Buy this chapter for USD 1.99 to read it." Signed out, it offers
  **Sign in**; signed in, **Buy** and, when a plan is on sale,
  **Subscribe**. Its page images are not served to anyone who has not paid.
- Subscribers see no ads, from KomaEngine 1.5 on, unless you
  [turn that off](#no-ads-for-subscribers).
- After paying, the reader comes back to the chapter and reads it. **My
  purchases** (`/plugins/premium-chapters/purchases`, linked from the locked
  page) lists their unlocks and their subscription, and their **Account**
  page shows the newest under **Purchases**.
- Free chapters, and paid chapters whose free date has passed, read as
  before.

## Install and enable

In the admin, open **Plugins → Add new**, find **Premium Chapters**, and click
**Install**. KomaEngine downloads it from the signed directory on
komaengine.com, checks its signature and every file, and puts it in
`storage/app/extensions/plugins/premium-chapters`, where it survives updates
and container rebuilds. To install a copy you downloaded yourself, use
**Plugins → Upload** (it is then marked "Uploaded — not verified"), or from a
terminal:

```bash
php artisan koma:extension:install plugin premium-chapters
```

Then click **Enable** under Premium Chapters on the Plugins screen. Enabling
creates its tables; if that fails, it stays disabled and the Plugins screen
says why. It adds **Series & Chapters → Premium Chapters** with **Sales**,
**Pricing**, and **Settings**; before KomaEngine 1.5, **Premium Chapters** is a
menu item of its own under System. Only administrators see it.

Updates appear on **Plugins** and **Updates** when the directory lists a newer
version; **Update** installs it the same way.

KomaEngine's scheduler runs `premium-chapters:reconcile` every hour (see
[Reconcile](#reconcile)), so keep the scheduled task from your install guide
running. `php artisan schedule:list` should list it.

### Moving from an earlier copy

Before 1.3, Premium Chapters was installed by copying its folder into
`plugins/premium-chapters`. That folder counts as a bundled plugin, which
always wins over an installed one, so the directory install refuses while it
is there. To move:

1. Make a backup (`php artisan koma:site-backup:create`).
2. Update the site to KomaEngine 1.4.1 or later with the old copy still in
   place, and open any page once. KomaEngine then records that the plugin
   guards chapters. Without that record, paid chapters read as free from
   step 3 until you have installed and enabled the plugin again.
3. Remove `plugins/premium-chapters` (on Docker, rebuild the image without
   it). Every chapter on the site, free ones too, is closed until step 4, so
   do it at a quiet time.
4. Install Premium Chapters from **Plugins → Add new**. It is still enabled,
   so chapters open by their prices again on the next request. **Clear
   notice** under it on the Plugins screen removes the "Failed during
   loading" note that step 3 left.

Its prices, unlocks, subscriptions, and settings stay in the database under
the same names, so nothing else changes.

### Disabling, removing, or a failing plugin

- **Disabled** on the Plugins screen: paid chapters become free for everyone,
  because KomaEngine no longer asks which chapters are paid. The plugin's
  tables, sales records, and settings stay; enabling it again locks the same
  chapters again. To remove the plugin for good, disable it first, then
  **Delete** it.
- **Its folder is missing** while it is enabled, for example removed by hand
  or absent from one Docker container: from 1.4.1, KomaEngine keeps it
  enabled and closes every chapter on the site, free ones too. **Plugins**
  lists it under **Not loaded**. Put the folder back or install the plugin
  again; **Disable** there makes paid chapters free instead. Earlier versions
  disabled the plugin, so its paid chapters became free.
- **Fails while deciding a chapter** (for example, its tables are missing):
  KomaEngine locks the chapter rather than opening it. Readers see "This
  chapter cannot be opened right now. Please try again later.", and
  **Plugins** shows "Failed during chapter access" with the error.
- **Fails while starting:** KomaEngine keeps it enabled and closes every
  chapter on the site, free ones too, because it can no longer tell which are
  paid. **Plugins** shows the stage that failed. Chapters open again on the
  first request after the cause is fixed. Check the Plugins screen after every
  update.

## Connect Stripe

Everything below is under **Premium Chapters → Settings**. Do it first in
Stripe's test mode ([walkthrough](#try-it-in-stripe-test-mode)), then again
with live keys ([going live](#going-live)).

### Currency

Choose the site currency and click **Save settings**. Every price, and the
subscription plan, is in this one currency; it cannot change while any price
or the plan uses it.

### Keys

From the Stripe Dashboard (**Developers → API keys**) you need the publishable
key and the secret key. Test-mode keys start with `pk_test_` and `sk_test_`,
live keys with `pk_live_` and `sk_live_`; the mode follows the keys.

- **In Settings:** paste them and click **Save settings**. The secret key and
  the webhook signing secret are stored encrypted with the site's application
  key and never shown again, apart from their last four characters. Leaving a
  field empty when you save keeps what is stored.
- **As server environment variables**, which take the place of the stored
  values; Settings then names the variable instead of showing a field:

  | Setting | Variable |
  |---|---|
  | Publishable key | `PREMIUM_CHAPTERS_STRIPE_PUBLISHABLE_KEY` |
  | Secret key | `PREMIUM_CHAPTERS_STRIPE_SECRET_KEY` |
  | Webhook signing secret | `PREMIUM_CHAPTERS_STRIPE_WEBHOOK_SECRET` |

  On shared hosting, add them to `.env` (unless the configuration is cached
  with `php artisan config:cache`, which stops `.env` being read). KomaEngine's
  Docker Compose file passes only its own variables, so add a
  `compose.override.yaml` next to `docker-compose.yml` and put the values in
  the env file you start Compose with:

  ```yaml
  services:
    app:
      environment: &premium-chapters
        PREMIUM_CHAPTERS_STRIPE_PUBLISHABLE_KEY: ${PREMIUM_CHAPTERS_STRIPE_PUBLISHABLE_KEY:-}
        PREMIUM_CHAPTERS_STRIPE_SECRET_KEY: ${PREMIUM_CHAPTERS_STRIPE_SECRET_KEY:-}
        PREMIUM_CHAPTERS_STRIPE_WEBHOOK_SECRET: ${PREMIUM_CHAPTERS_STRIPE_WEBHOOK_SECRET:-}
    worker:
      environment: *premium-chapters
    scheduler:
      environment: *premium-chapters
  ```

Click **Test connection**. It reads your Stripe balance and says "Connected to
Stripe in test mode. No real payments will be taken." or the live-mode
equivalent. If Stripe refuses the key, it says so without repeating Stripe's
message, which can quote part of a key.

### The webhook

Stripe tells the site about payments, refunds, and subscriptions through a
webhook. Settings shows the site's address for it under **Webhook endpoint**:

```text
https://your-site.example/webhooks/premium-chapters/stripe
```

In the Stripe Dashboard, under **Developers → Webhooks**, add an endpoint at
that address and select exactly these events:

- `checkout.session.completed`
- `checkout.session.async_payment_succeeded`
- `customer.subscription.created`
- `customer.subscription.updated`
- `customer.subscription.deleted`
- `invoice.paid`
- `invoice.payment_failed`
- `charge.refunded`
- `charge.dispute.created`

Copy the endpoint's signing secret (it starts with `whsec_`) into **Webhook
signing secret**, or into `PREMIUM_CHAPTERS_STRIPE_WEBHOOK_SECRET`. The site
refuses any webhook request not signed with it, or more than five minutes old.
The address must be reachable from the internet over HTTPS; a site on your own
computer can use the Stripe CLI instead (see the walkthrough).

### One Stripe account, several sites

One Stripe account can serve more than one site, such as a staging site and
the live one. Stripe sends every event on the account to every webhook
endpoint, and reconcile reads the whole account, so each Checkout and
subscription this site starts carries a tag for the site (`koma_site` in its
metadata, worked out from the site's application key), and the site acts only
on its own. The tag follows the application key: a copy of a live site
restored with the same `APP_KEY` is the same site to Stripe, so give a test
copy test-mode keys. If you change the application key, list the old one in
`APP_PREVIOUS_KEYS` so earlier sales still count.

### You are the seller

Every Checkout the plugin starts turns off Stripe's **Managed Payments**, where
Stripe acts as the merchant of record. You are the seller of record: the
payment, and any tax due on it, are yours, as with any Stripe account you run
yourself. Your account's own Managed Payments setting is left as it is.

### The subscription plan

Under **Subscription plan**, give the plan a name, a price in the site
currency, and monthly or yearly billing, then click **Save plan**. That
creates a Product and a recurring Price in your Stripe account. While Stripe
reports a reader's subscription active or trialing, every paid chapter is
unlocked for them; any other status locks them again. Saving a different plan
creates a new Product and Price and archives the old ones: new subscribers get
the new price, current ones keep theirs. **Stop selling subscriptions**
archives the plan; current subscriptions carry on until they end.

The plan belongs to the Stripe account and mode it was saved with. When the
keys change to another account, or from test to live, Settings says that
readers cannot subscribe until you click **Save plan** again. For keys set as
environment variables, click **Test connection** after changing them to have
the plan checked.

### No ads for subscribers

**Subscribers see no ads**, under **Subscription plan**, is on when you install or
update the plugin, and is saved as soon as you click it. It needs KomaEngine 1.5
or later; on an earlier version the box is not there.

While it is on, a reader whose subscription is active or in a trial sees no ads
in KomaEngine's ad spots, whether [Koma Ads](koma-ads.md) or another plugin fills
them. Ads that a theme or plugin shows in some other way are not covered. When
the subscription ends or a renewal fails, the ads come back together with the
locks. A reader who bought single chapters still sees ads.

While advertising is on for the site too, the locked page and **My purchases**
tell readers that subscribers see no ads. If you turn the box off later,
remember that people may have subscribed because of that line.

### What goes to Stripe

With Premium Chapters enabled and your keys entered, the site talks to Stripe's
API on your behalf: to start a Checkout, to save the plan, for **Test
connection**, and for the hourly reconcile. With each Checkout it sends the
product name (the series title and chapter), the price, the reader's account
number on your site, the chapter and series numbers, and the site tag; readers
type their email and card details on Stripe's own page. The Stripe library's
usage telemetry is turned off. None of this reaches KomaEngine or
komaengine.com.

## Prices and early access

Under **Premium Chapters → Pricing**, type part of a series' title under
**Find a series** and click it; long series show their chapters 25 to a page.

- **Series defaults:** a chapter price for every chapter of the series, and
  optional early-access days. With early access, a paid chapter becomes free
  that many days after it is published.
- **Each chapter:** **Series price**, **Free**, or **Own price**, and an
  optional **Free from** date of its own.

Prices are in the site currency (set it first) and must be above zero. A
chapter is paid while it has a price and its free date has not passed. Staff
who can edit series always read every chapter. When a paid chapter is
published in a series with early-access days, now or by its schedule, it gets
its own free date at that moment; changing the series' days later does not move
dates already set.
Take a chapter down and that date is cleared; publish it again, and early access
starts again from the new publication. A date you chose yourself stays.

**Free from** always shows the day a chapter opens. Empty it on a published
chapter and the chapter stays paid, whatever the series' early access says, also
after you take it down and publish it again; the line under its title says
"stays paid". To give it early access again, take the chapter down, save any
date, empty it and save again, then publish.

## Refunds, disputes, and reconcile

Refunds and disputes happen in Stripe; the site follows them through the
webhook and, as a safety net, the hourly reconcile.

- **A full refund** of a chapter (in the Stripe Dashboard, under **Payments**)
  locks it again for that reader; My purchases shows "Refunded or revoked" and
  Sales "Revoked: refunded". A partial refund changes nothing. If the reader
  bought the chapter twice, Sales lists both payments, and refunding either
  one leaves the chapter unlocked by the other.
- **A payment for a chapter you deleted meanwhile** (the reader was still on
  Stripe's page) unlocks nothing. Sales shows "Unlocked nothing: refund it in
  Stripe", and My purchases tells the reader to contact you.
- **A subscription paid from an account you deleted meanwhile** unlocks
  nothing, but Stripe goes on charging for it. Sales lists it as "Deleted
  account"; cancel it in the Stripe Dashboard.
- **A dispute** locks the chapter for the reader at once ("Revoked:
  disputed"). Answer it in the Stripe Dashboard as usual; winning it does not
  unlock the chapter again yet.
- **Subscriptions:** Stripe decides. When a renewal fails, the chapters lock
  until it is paid. The locked page and My purchases then offer **Pay for your
  subscription**, which opens Stripe's page for the unpaid invoice, in place
  of **Subscribe**: a second subscription would charge the reader twice.
  When Stripe has no invoice open to pay, the reader is told to contact you:
  cancel that subscription in the Stripe Dashboard, and they can subscribe
  again. Stripe can also email the reader a link to change their card; turn on
  "Send emails when card payments fail" in your Stripe billing settings.
  **Cancel at period end** keeps them open until the period
  ends, **Cancel immediately** locks them at once. Refunding an invoice does
  not change access by itself; cancel the subscription too if access should
  end. Readers cannot cancel on the site yet; My purchases tells them to
  contact you.

### Reconcile

If the webhook misses something (the site was down, the endpoint was
misconfigured), reconcile repairs it from Stripe's own records:

```bash
php artisan premium-chapters:reconcile           # the last 3 days
php artisan premium-chapters:reconcile --days=30 # up to 90
```

It fixes purchases and subscriptions that never unlocked, and refunds,
disputes, cancellations, and renewals that never locked or unlocked, prints
each change, and ends with "No changes." or the number of changes. Running it
twice changes nothing more, and it touches only this site's sales. A
subscription the Stripe account does not have, such as one made with test keys
before the site went live, is named as skipped and left as it is. Without a
secret key it does nothing. On Docker Compose:

```bash
docker compose --env-file ../koma.docker.env exec app \
  gosu www-data php artisan premium-chapters:reconcile
```

## Backups and the application key

KomaEngine's full-site backup covers Premium Chapters with no extra step: every
price, unlock, subscription record, processed webhook event, and setting
(including the stored secret key and webhook signing secret), and the plugin's
files. A restore puts the plugin back in
`storage/app/extensions/plugins/premium-chapters` (see the
[recovery guide](install/recovery.md)). Stripe keeps its own record of every
payment; the backup does not replace it. After a restore, run reconcile once
to catch anything since the backup:

```bash
php artisan premium-chapters:reconcile --days=30
```

The secret key and webhook signing secret are encrypted with the site's
`APP_KEY`. Restore onto a site with a different `APP_KEY` and Settings asks for
them again; prices, unlocks, and subscriptions come back either way. Keys
supplied as environment variables are not in the backup; set them again on
the new server.

## Try it in Stripe test mode

Run the whole flow with Stripe's test mode before taking real payments: a
chapter bought, a subscription started, a refund that locks the chapter again.
No real money moves. Use test-mode keys only (`pk_test_`, `sk_test_`).

On a site reachable from the internet, add a test-mode webhook endpoint as
above. On your own computer (here `http://localhost:8080` with Docker
Compose), let the Stripe CLI receive webhooks and pass them on. Keep the test
keys in an env file of their own beside KomaEngine's, readable only by you,
and load them without printing them:

```bash
set -a; . ../stripe-test.env; set +a
export STRIPE_API_KEY="$PREMIUM_CHAPTERS_STRIPE_SECRET_KEY"
docker run --rm -e STRIPE_API_KEY stripe/stripe-cli:v1.53.1 listen \
  --events checkout.session.completed,checkout.session.async_payment_succeeded,customer.subscription.created,customer.subscription.updated,customer.subscription.deleted,invoice.paid,invoice.payment_failed,charge.refunded,charge.dispute.created \
  --forward-to http://host.docker.internal:8080/webhooks/premium-chapters/stripe
```

The CLI forwards only the nine events above, and refuses to start without a
list. It prints a signing secret (`whsec_…`) when it starts; put it in
`PREMIUM_CHAPTERS_STRIPE_WEBHOOK_SECRET` in that env file, then start the site
with both env files so the `compose.override.yaml` above picks the keys up:

```bash
docker compose --env-file ../koma.docker.env --env-file ../stripe-test.env up -d --wait
```

Then, with test keys:

1. Under **Settings**, choose a currency, **Test connection**, and save a
   monthly plan.
2. Under **Pricing**, give a chapter a price.
3. As a reader, open the chapter, click **Buy**, and pay with Stripe's test
   card `4242 4242 4242 4242` (any future date and CVC). The chapter opens,
   and it appears under **My purchases** and on **Sales**.
4. Refund the payment in the Stripe Dashboard; the chapter locks again.
5. As another reader, **Subscribe**; every paid chapter opens. Cancel the
   subscription immediately in the Dashboard; they lock again.

## Going live

1. While the test keys are still in place, refund the test purchases and cancel
   the test subscriptions in the Stripe Dashboard, and let the site lock them
   again. What you leave stays unlocked for those readers: with live keys the
   site can no longer ask Stripe about it.
2. Under **Settings**, save the live publishable key and secret key.
3. In the Dashboard's live mode, add the webhook endpoint again and save its
   own signing secret; the test one does not work for live events.
4. Click **Save plan** if you sell subscriptions. The plan you tested exists
   only in test mode.
5. Click **Test connection**. It should say "Connected to Stripe in live
   mode."

## What it does not do yet

- Readers cannot cancel or change a subscription on the site.
- A dispute you later win does not unlock the chapter again.
- Stripe's Managed Payments (Stripe as the seller) is not used; you are the
  seller.

## Versions

Update from **Plugins**, or with
`php artisan koma:extension:update plugin premium-chapters`. The version you run
is on the Plugins screen.

### 1.1.0

There is no database update to run. If you come from 1.0.0, also do what
[1.0.1](#101) asks for.

- Subscribers see no ads. This is on after the update; to go on showing them ads,
  turn off **Subscribers see no ads** under **Settings → Subscription plan**. It
  needs KomaEngine 1.5 or later, and changes nothing on earlier versions.
- On KomaEngine 1.5 or later, the menu item moved from System to **Series &
  Chapters → Premium Chapters**. The addresses of its pages stay the same.
- A link on **Pricing** was too pale to read well.

### 1.0.1

Fixes only; there is no database update to run. After updating, do these
things once:

- Run `php artisan premium-chapters:reconcile --days=90` before you refund
  anything. Version 1.0.0 kept only one payment when a reader paid twice for a
  chapter, and none for a chapter deleted meanwhile; this records the missing
  ones. Stripe is read 90 days back at most.
- Open **Pricing** for series with early access. If you emptied a **Free from**
  date before, or take down a chapter that was scheduled for midnight or whose
  price you saved on **Pricing**, check the date shown there: this version cannot
  tell the dates 1.0.0 set at midnight from ones you chose, and keeps them.

- If you sell subscriptions, look on **Sales** for a reader listed with two active
  ones; version 1.0.0 could let that happen. Cancel one in the Stripe Dashboard
  and refund what it charged. Sales lists the latest 50; for more, look in
  Stripe.

What changed:

- A reader whose renewal failed was offered **Subscribe** again and could end up
  with two subscriptions. They now pay for the one they have. Clicking
  **Subscribe** in two tabs, or again before the site heard of the payment, no
  longer starts a second one either.
- After changing test keys to live ones, the plan kept its test price, so nobody
  could subscribe, and neither could a reader who had subscribed in test mode.
  Settings now says when the plan must be saved again, and saving it creates it
  in the account in use. It also notices a plan whose Product was archived in
  Stripe.
- One subscription the Stripe account does not have stopped the whole reconcile
  run. It is now skipped and named.
- After paying twice for a chapter, refunding the first payment locked it.
- Emptying **Free from** did not keep a chapter paid when its series had early
  access, and a chapter taken down and published again could open at once
  instead of starting early access again. **Pricing** now shows the day a chapter
  opens, and emptying it keeps the chapter paid.
- A payment for a chapter, or by an account, deleted meanwhile left no trace.
  Sales now shows it, so you can refund or cancel it.
- On MySQL and MariaDB, the return page and the webhook arriving together could
  record one payment twice, so that a refund did not lock the chapter, or show
  the reader an error after subscribing.
- A Stripe key with a space inside it, or a **Free from** after 2037, showed an
  error page instead of a message.
- The day a subscription period ends could show one day off on a site whose
  timezone is not UTC.

### 1.0.0

The first version in the plugin directory.
