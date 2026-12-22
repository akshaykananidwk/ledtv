# Ad tracking: GA4, Meta Pixel, Google Ads (2.10.9)

## Code

| Part | File |
|---|---|
| Logic | `hotelcast/core/AdTracking.php` |
| Admin page | `admin/platform_ads.php` |
| Cookie banner and browser loader | `assets/js/ads.js` |
| Banner styles | `assets/css/ads.css` |
| Retry of failed server-side payments | `core/Tasks/AdTrackingTask.php` |
| Migration | `migrations/040_ad_tracking.sql` |
| Test | `tests/Integration/Apps/AdTrackingTest.php` |

AK Earn (`ak_earn.md`) is separate and keeps working.

## Admin (Super Admin → Insight → Ad tracking)

| Field | Format | Used for |
|---|---|---|
| GA4 Measurement ID | `G-XXXXXXXXXX` | GA4 browser tag + server-side purchase |
| GA4 API secret | secret (password field) | server-side purchase (Measurement Protocol) |
| Meta Pixel ID | digits | Meta browser pixel |
| Meta Conversions API token (optional) | secret | server-side Purchase to Meta |
| Google Ads ID | `AW-123456789` | Google Ads tag |
| Google Ads conversion label | e.g. `AbC-D_efG12` | the registration conversion |

Every platform is **off while its field is empty**. With all IDs empty, no banner, no script and no CSP entry is added, and nothing is sent.

How secrets are handled:

- Secrets are platform settings. They are never printed back, never sent to the browser, and masked in stored error texts.
- Leaving a secret empty keeps the saved one; the "Remove the saved …" checkbox clears it.
- Emptying an ID also removes its secret.

## Cookie consent

On the public pages (home, `/for/…`, sign-up, demo), the page only gets a small JSON config and `assets/js/ads.js`.

The script shows a banner (English / ગુજરાતી / हिन्दी) with **Accept all** and **Only necessary**. The answer is kept 180 days in the `hc_consent` cookie (`all` / `necessary`). A **Cookie settings** link in the footer opens the banner again.

**Before "Accept all", no Google or Meta script is loaded and nothing is sent.** This was checked in headless Chromium: 0 requests before Accept; after it only `gtag.js` and `fbevents.js` load.

Privacy settings in the tags:

- **Meta:** `fbq('set', 'autoConfig', false)`, so Meta does not read buttons or form fields, and there is no automatic advanced matching.
- **Google Ads:** `allow_enhanced_conversions: false`.
- **Form values:** the script never reads them.

## Events

| Event | When | GA4 | Meta | Google Ads |
|---|---|---|---|---|
| Registration | sign-up form accepted (every mode: instant account, e-mail code, manual approval). Queued in the session and sent by the browser on the next page, also on the first panel page after an instant account | `sign_up` (`method: trial_form`) | `CompleteRegistration` | conversion `AW-ID/label` |
| TV app download | click on a link to `/app` | `tv_app_download` | `TvAppDownload` (custom) | — |
| WhatsApp | click on a `wa.me` / `api.whatsapp.com` link | `whatsapp_click` | `Contact` (`content_name: whatsapp`) | — |
| Call | click on a `tel:` link | `call_click` | `Contact` (`content_name: call`) | — |
| Plan payment | Super Admin marks an invoice paid (server); only customers who accepted cookies; value before GST | `purchase` | `Purchase` (needs the CAPI token) | import the GA4 `purchase` key event |

**Google Ads and plan payments:** only one conversion label is configured. A paid invoice happens in the admin's browser, not the customer's, so Google Ads cannot get it from a browser tag. Sending it from the server would need the Google Ads API (OAuth developer token).

The recommended way: link GA4 and Google Ads, then import the GA4 `purchase` key event as a Google Ads conversion. The `gclid` saved on each invoice also allows a manual offline-conversion upload.

## Plan payment from the server

There is no online payment. When the Super Admin marks an invoice paid (`Billing::markPaid`), `AdTracking::invoicePaid()` sends a purchase.

**Only for customers who accepted cookies at sign-up.** For the others nothing is sent to GA4 or Meta, and the row is marked `skipped`. "The others" means those who chose "Only necessary", never answered, or were created by hand in admin. The retry task never sends a skipped row.

**What is sent:**

- `value` = invoice amount **before GST** in INR, `currency: INR`, the same as on the other akdwk.in sites. No tax field. Non-INR invoices and zero amounts are skipped;
- `transaction_id` / `order_id` = invoice number;
- plan code, TV count, unit price.

**GA4** (Measurement Protocol `www.google-analytics.com/mp/collect`):

- `client_id` is the GA client id saved at sign-up.
- If the customer accepted but no GA cookie existed yet, it is a pseudonymous id per customer.

**Meta** (Conversions API `graph.facebook.com/<pixel>/events`, `action_source: system_generated`, `event_id: purchase-<invoice no>`):

- `user_data` = `_fbp` / `_fbc` and `external_id` = a SHA-256 of a site secret plus the customer number. It is never the number itself.

**Once per invoice number.** Table `ad_conversions` has one row per (`purchase`, invoice number, platform), with a unique key.

- Marking the invoice paid again, or unpaid → paid again, finds the existing row and sends nothing.
- There is no "mark unpaid" button today. The test changes the status in the database to prove it.

**Failures.** Network errors and HTTP errors are stored as `failed` (any token in the error text is masked). `AdTrackingTask` retries them every 15 minutes, up to 6 tries, and the admin page also has **Retry now**.

The admin page lists the last 20 rows with their status.

## Where the customer came from (utm / gclid / fbclid)

A public URL with any of `utm_source`, `utm_medium`, `utm_campaign`, `gclid`, `fbclid` stores all five in the first-party cookie `hc_src`:

- 90 days, HttpOnly, no personal data;
- the last ad click wins and replaces the whole set.

The values are cleaned: control characters, `<>"'` and backslashes are removed, and `gclid` / `fbclid` keep only `A–Z a–z 0–9 _ . -`. Lengths are limited (100 / 100 / 150 / 255 / 255).

**Where it is saved:**

- On sign-up: `signups.utm_*`, `gclid`, `fbclid`, plus `ad_client` (`consent` 0/1 and, only with consent, `ga_cid` from `_ga`, `fbp` from `_fbp`, `fbc` from `_fbc` or built from `fbclid`).
- Copied to the customer (`hotels.*`) when the account is created.
- Copied to every invoice (`invoices.*`) when it is created.

**Where it is shown** (Super Admin only):

- **Sign-ups list:** a "google / cpc / diwali · gclid" badge.
- **Customer page:** "Ad source (at sign-up)" in Details.
- **Invoice page:** an "Ad source" card.
- **Not shown:** on the printed invoice or to the customer.

Customers created by hand in admin have no source.

## No personal data

No event, browser or server, contains a name, phone number, e-mail, the business name or guest data. The tests check the exact request bodies against the customer's name, mobile, e-mail and business name.

The same rule now applies to AK Earn by default (see `ak_earn.md`, setting "Send the customer's name, mobile and e-mail to AK Earn", off).

## AK Earn and the TV app download

2.10.8 sent each `/app` download to AK Earn as `visit` (`meta.note = tv_app_download`).

AK Earn's documentation says `visit` / the beacon count "unique visitors per day". Its partner reports show clicks, leads and sales, and the master code is not public. So a server-side `visit` most likely counts as an extra visit for the partner, and lowers the visit → sign-up conversion rate.

It could not be proved either way from here, so 2.10.9 stops sending it.

**What AK Earn needs to take app downloads without touching visits:**

- a new event type, e.g. `app_download` (or a general `engagement` type with `meta.name`);
- accepted on `POST /api/v1/events` with `event_id`, optional `ref_code` / `meta.visitor_id`, and no amount;
- shown in the site's live event log and the partner report as its own count;
- **excluded** from visitors, clicks and every conversion rate, and with no money effect;
- idempotent per `event_id`, like the other types.

Once AK Earn has it, the site can send `app_download` with the visitor's partner code. It would be one call in `app/index.php`.

## Update (when approved)

The work is on the branch `claude/ad-tracking-2.10.9`; the live site follows `ccr-624d98d2-ta5fc7`.

1. Merge `claude/ad-tracking-2.10.9` into `ccr-624d98d2-ta5fc7` on GitHub (or ask Claude to do it). Alternatively, set Auto-Update → GitHub settings → Branch to `claude/ad-tracking-2.10.9`.
2. Super Admin → Auto-Update → **Check for Update** → **Update Now**.

   The updater makes a full backup (files + database) first, installs the files, runs migration `040_ad_tracking.sql` (new columns + `ad_conversions` table), and rolls back by itself if the health check fails.
3. Check that Installed version shows **2.10.9** and there are no "Pending database migrations".
4. Super Admin → Insight → **Ad tracking**: enter the IDs, then Save.
5. Super Admin → Insight → **AK Earn partners**: decide on "Send the customer's name, mobile and e-mail to AK Earn" (off by default).

## Rollback

Choose one:

- **A. Files only, keeps all new data (recommended).**
  1. Auto-Update → GitHub settings → Branch = the previous branch (`ccr-624d98d2-ta5fc7` at 2.10.8) → Save.
  2. Check for Update → Update Now.

  The 2.10.8 code ignores the new columns and table. Sign-ups and invoices made in the meantime stay.

- **B. Same, from the backup.** Auto-Update → Backups → the `pre-update 2.10.8 → 2.10.9` backup → Restore → **untick** "Also restore the database" → Restore now.

- **C. Full rollback (files + database)** with the **Rollback** button in Update history. **Warning:** sign-ups, invoices, payments and settings made after the update are lost. Use it only right after the update.

After a rollback, also clear the IDs in Google / Meta if the tags should stop at once. Browsers that already accepted cookies keep the `hc_consent` cookie; it does nothing in 2.10.8.
