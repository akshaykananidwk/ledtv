# AK Earn partner connector (2.10.5)

Connects Krishna Cloud TV (ledtv.akdwk.in) to the AK Computer partner / commission master **AK Earn**
(`https://earn.akdwk.in`, API v1). Code: `core/AkEarn.php`, page `admin/platform_akearn.php`, task
`core/Tasks/AkEarnTask.php`, migration `039_ak_earn.sql`.

## Setup (Super Admin → Insight → AK Earn partners)

AK Earn URL (default `https://earn.akdwk.in`), **Site key** and **Site secret** from AK Earn admin → Sites → this
site. Stored as platform settings `akearn_url`, `akearn_site_key`, `akearn_site_secret`; the secret is a password
field, never printed back, never logged and never sent to the browser. *Save and test* runs the signed `ping` and,
when it answers OK, sends the plans as products. Empty site key = disconnected (nothing is sent, no script).

## Browser

When connected, `https://earn.akdwk.in/connector/ak-connect.js` with `data-site-key` is added before `</body>` of
the public pages (landing `index.php`, `signup.php`, `demo.php`, `app/`). It stores `?ref=CODE` in the cookie
`ak_ref` (domain `.akdwk.in`) and a visitor id `ak_vid`, sends the page-view beacon, and adds hidden `ak_ref` /
`ak_vid` fields to the sign-up form (`data-ak-form`). The landing page CSP allows the AK Earn origin in
`script-src` / `connect-src` only while connected.

## Server events (signed POST /api/v1/events, same ids as the official SDK)

| When | Event | Event id | Code |
|---|---|---|---|
| Public sign-up form sent | `lead` (visitor's ref + visitor id) | `lead-md5(mobile\|product\|date)` | `Signup::register` |
| Customer account created (auto, OTP verified or approved later) | `signup` with the ref stored at sign-up (`signups.ak_ref/ak_vid`) | `signup-<mobile>` | `Signup::provision` |
| Invoice created | `order_created` | `order_created-<invoice no>` | `Billing::createInvoice` (trial upgrade: after the plan is set) |
| Invoice marked paid, customer's first paid invoice | `payment_success` (creates commission) | `payment_success-<invoice no>` | `Billing::markPaid` |
| Later invoices of the same customer marked paid | `renewal` | `renewal-<invoice no>` | `Billing::markPaid` |
| Unpaid invoice cancelled | `cancel` | `cancel-<invoice no>` | `Billing::cancel`, replaced upgrade invoice |

`order_id` = invoice number, `amount` = invoice total in INR (non-INR invoices are not sent), `product_code` =
`plan-<plan id>`, `customer_mobile` = 10-digit Indian mobile of the invoice / customer contact. Invoice events never
carry the admin's own cookie (`ref_code` empty: the master attributes by the customer's mobile / first sale).
No commission amounts are sent. This system has no refunds (paid invoices cannot be cancelled), so no `refund`
event is sent.

## 2.10.9: no personal data by default

The Super Admin setting **"Send the customer's name, mobile and e-mail to AK Earn"** (`akearn_share_contact`) is **off** by default.

When it is off:

- **`lead`** is not sent, because AK Earn requires `customer_mobile` for a lead.
- **`signup`** carries only the partner code and visitor id saved at sign-up. It has no name, mobile or e-mail, and its id is `signup-s<sign-up no>`.
- **Invoice events** have no `customer_name` / `customer_mobile`. They carry the partner code and visitor id saved at the customer's sign-up (`signups.ak_ref` / `ak_vid`), so AK Earn credits the partner by "ref_code sent by the site" instead of by the mobile.
- **The browser script** `ak-connect.js` is loaded with `data-no-beacon="1"`, so it never sends typed mobile numbers to `/api/v1/identify`. That switch also stops its page-view beacon, so `assets/js/ak-beacon.js` sends the same beacon (site key, visitor id, ref, URL).

**What is lost while it is off:**

- partners do not see leads;
- AK Earn cannot match an order to a lead that a salesman added by mobile number;
- customers who signed up without a partner link cannot be matched by mobile later.

Switch it on to get the 2.10.5 behaviour back.

Since 2.10.9 invoice events also carry the stored partner code when the switch is on.

The TV app download is no longer sent as a `visit` event (see `ad_tracking.md`).

## Products

Plans are sent to `POST /api/v1/products` after every plan save and from the page: code `plan-<id>`, name,
price = renewal price = price per TV per month, billing `monthly`, description, url `<site>/signup.php`, status
active / inactive.

## Reliability

Every call is fail-safe (6 s timeout, exceptions caught): a failed or slow master never breaks a sign-up or a
payment. Network errors, 5xx and 429 are queued (platform setting `akearn_queue`, max 500, 7 days) and sent by
`AkEarnTask` every 15 minutes, before the next event, or with *Send queued events now*; 4xx (bad data) is not
retried. The page shows the last 50 events (mobile masked) with the master's status.

*Send test event* (2.10.6) sends one server-side `visit` event (`visit-test-…`, no customer, no amount, no partner)
so the AK Earn connection check can see a server event without a real sign-up or payment.

Not used: daily stats push (per-event hooks exist), SSO login.

Tests: `tests/Integration/Apps/AkEarnTest.php`.
