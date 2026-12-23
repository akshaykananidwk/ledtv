# Captcha — bot protection (2.10.7, smart policy 2.11.0)

## 2.11.0: only when it looks like a bot (default)

Super Admin → Platform settings → Security → **When**:

- **Only when it looks like a bot (recommended, default)** — `captcha_policy = smart`.
- **Always on the forms below** — `always`, the 2.10.7 behaviour that the table further down describes.

With the smart policy, normal visitors never see the picture on these pages:

- log in
- forgot password
- free-trial sign-up
- "Send a new code"

Every form still has the hidden bot trap, the time-to-submit check and the rate limits. The picture appears only when `Captcha::needed()` sees one of these:

| Signal | Pages |
|---|---|
| More than 3 codes (OTP) e-mailed to sign-ups from one network in the hour, or more than 3 trial sign-ups from it | sign-up form, "Send a new code" |
| More than 3 "forgot password" requests from one network in the hour | forgot password |
| 3 or more wrong log-ins in 15 minutes for that name or from that network | log in (also for staff accounts) |
| A throw-away mailbox (`Captcha::DISPOSABLE_DOMAINS`, e.g. mailinator, yopmail, temp-mail) or a machine-made looking address: 6+ consonants in a row, a long letter/digit mix, or no real domain | sign-up, forgot password |
| The visitor already got the picture in this session (it stays for 1 hour) | the same form |

When a signal appears only on sending (for example a bad address typed into a form that had no picture):

- nothing is stored or sent;
- the form comes back with the picture and the message "Please complete the security check below."

Counters: `Captcha::record()` / `events()` in `rate_limits` (keys `cap_risk:<event>:<ip>`), plus wrong log-ins from `login_attempts`.

The advertiser portal keeps asking always.

Tests: `CaptchaTest::test7SmartPolicyOnlyWhenRisky` (tests 1–6 run with the `always` policy).

---

`core/Captcha.php`, pictures `captcha.php` (admin / sign-up session) and `advertise/captcha.php` (advertiser portal
session), button script `assets/js/captcha.js`, setting Super Admin → Platform settings → **Security**
(`captcha_enabled`, default on).

## Where it is asked

| Page | Captcha | Notes |
|---|---|---|
| `admin/login.php` | owners of a customer (`super_admin`), platform admins, resellers / chain admins, unknown names | **not** for staff accounts of a customer (staff, reception, manager, custom roles) — the field says "Staff accounts can leave this empty". Checked before the password, so a wrong captcha never counts as a password try |
| `admin/forgot_password.php` | always | the reset e-mail is only sent after the captcha |
| `signup.php` (free trial) | always | replaces the optional math question while the captcha is on |
| `signup.php` "Send a new code" (OTP) | always | the first code is sent by the registration form (which has the captcha) |
| `advertise/signup.php`, `advertise/login.php`, `advertise/verify.php` "Send a new code" | always | |

`admin/reset_password.php` needs the secret link from the e-mail and has no captcha.

## How it works

* 5 characters (no 0/O, 1/I/L) drawn with GD: scaled and rotated glyphs, arcs, lines and dots; 170×56 PNG, never
  cached. Without GD a small sum ("How much is 4 + 7?") is used instead.
* The answer is kept in the visitor's session per form, hashed with a random salt, valid 10 minutes, **single use**:
  every check, right or wrong, needs a new picture. Upper / lower case and spaces do not matter. "↻" loads a new
  picture.
* Every form also has a hidden honeypot field (`hc_website`): a bot that fills it is refused.
* At most 120 pictures per 10 minutes per IP.
* Existing protection stays: CSRF tokens on every form, account lock after 5 wrong passwords (15 minutes), at most 20
  failed log-ins per 15 minutes per network, sign-up / OTP rate limits, neutral "forgot password" answers.

## Tests

`tests/Integration/Apps/CaptchaTest.php`. In a test sandbox the captcha is off unless the config sets
`captcha_test` (a fixed answer), so other tests are not affected.
