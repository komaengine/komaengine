# Premium Chapters

A free, first-party KomaEngine plugin for selling chapters: one-time chapter
unlocks, one site-wide subscription, and early access for paid chapters.
Payments run through **your own Stripe account**; KomaEngine takes no cut and
never sees the payments. Sell only work you have the right to sell.

Install it from **Plugins → Add new** in the KomaEngine admin (KomaEngine 1.3
or later), then enable it and connect your Stripe account under
**Premium Chapters → Settings**. It stays off until you enable it. On KomaEngine
1.5 or later, your subscribers also see no ads, unless you turn that off.

The operator guide, `docs/premium-chapters.md` in the KomaEngine repository,
covers setup, the Stripe webhook, prices, the subscription, early access,
refunds and disputes, and backups.

MIT License; see `LICENSE`. The bundled Stripe PHP library
(`vendor/stripe/stripe-php`) is MIT-licensed by Stripe.
