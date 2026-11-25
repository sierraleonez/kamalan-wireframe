# Plan: visitor journeys and per-vendor analytics with Umami — built (self-hosted Umami; waiting for .env values)

**Effort:** about 1 day, plus ~15 minutes of setup from you. Umami is cookie-free and stores no
personal data, so no cookie banner is needed; the privacy page gets one paragraph about it.

**Where Umami runs** (your choice)
- **Umami Cloud, free plan (recommended to start):** no load on this server (it has ~600 MB RAM
  free), up to 100k events/month. You create the account and send me the website ID.
- **Self-hosted** at stats.eventaries.cloud (Docker + PostgreSQL): no limits, data stays here, but
  uses ~300–400 MB RAM, so the server may need more memory.

**What is tracked**
- Every page view, including in-site navigation (Livewire), with the occasion and category.
- Events, each tagged with the vendor (ref + name), occasion and where on the page it happened:
  **WhatsApp click** (the main conversion), ♡ save / unsave, share, photo gallery / viewer opened,
  listing filter used, review written, sign-in started / finished, Verified badge tapped.
- WhatsApp clicks are also counted on our own server through the existing /go/{ref} link, so the
  numbers stay right even when an ad blocker hides Umami.
- Admins are never counted. No names, emails or account IDs are sent.

**Journeys (Umami Funnel / Journey reports)**
- Home → occasion page → listing → vendor page → WhatsApp.
- Vendor card → vendor page → ♡ save → Tersimpan → WhatsApp.
- Guest ♡ → sign-in → saved (how many finish signing in).

**Per vendor, in our admin**
- A **Statistik** tab on each vendor (last 7 / 30 / 90 days): page views, WhatsApp clicks,
  click rate, saves, and where clicks come from (home, listing, collection, Tersimpan…), read from
  Umami's API plus our own click counts.
- A vendor list column "Klik WA (30 hari)" and a home dashboard widget: top vendors by clicks.
- Optional later: a monthly PDF/email report per vendor to send to partners.

**Needed from you:** the Cloud vs self-hosted choice; for Cloud, the website ID and an API key
(for the admin Statistik tab).

**Check:** tests for the click counter and the event tags in the page; then live: click through a
vendor journey and see it appear in Umami and in the vendor's Statistik tab.
