# Home page 3D, complete feature list, faster public pages (2.11.0)

## Home page (`index.php`, `assets/landing/landing.css`, `landing.js`)

- **3D hero**: a wall of three TVs plus a phone, in pure CSS 3D (`.stage3d` / `.scene`). There is no library and nothing is downloaded.
  - The centre TV shows the live darshan, menu and token; the left one a menu board; the right one a token number.
  - Desktop: the wall turns with the mouse.
  - Phones: it sways slowly and is shown at the top, before the text.
  - "Reduce motion" keeps it still.
- **Complete feature list** (`#all-features`, menu "All features"): every module of the registry (`core/Features.php`, through `Landing::featureIndex()`) by group, with its description, plus all display apps.
  - A module added to the registry appears here by itself.
  - The platform's own admin modules (`Landing::INTERNAL_MODULES`) are left out.
  - The JSON-LD `SoftwareApplication` carries the same list as `featureList` for search engines.
  - The count also shows in the numbers strip.
- **Feature groups as tabs**: one group is visible at a time; the pills switch it and `#f-<id>` links open the matching tab. Every group stays in the HTML, so search engines and visitors without JavaScript see all of them.
- **Phones**: the "Who is it for" cards and the 5 steps become swipeable rows. The page went from about 22,500 px to about 13,000 px tall, with all text still in the page.

## Log in, sign up, forgot / reset password

- New look (`assets/css/auth.css`, `admin/partials/auth_side.php`):
  - wide screens: a side panel with a small 3D screen wall and six key features;
  - phones: the form only.
  - With a customer's own branding (`?b=`) the side panel is not shown.
- Sign-up:
  - the language field was removed (the page language is used; switch it below the form);
  - City and Screens sit side by side on phones;
  - the button shows a spinner and cannot be pressed twice.
- Captcha only when needed: see `captcha.md` (2.11.0).

## Speed

| Page (phone, first visit) | Before | 2.11.0 |
|---|---|---|
| Home (English) | 13 requests, 495 KB | 9 requests, 148 KB |
| Home (Gujarati) | 13 requests, ~540 KB | 11 requests, 246 KB |
| Log in | 7 requests, 586 KB, Google Fonts | 8 requests, 505 KB, no outside server |
| Sign-up | 9 requests, 597 KB, Google Fonts | 10 requests, 516 KB, no outside server |

Where the savings come from:

- **Icons on the public pages**: a 13 KB subset font plus 5 KB CSS (`assets/landing/icons.woff2` / `icons.css`), instead of the full 127 KB font plus 84 KB CSS. After adding an icon to a public page, run `python3 tools/landing-icons.py`; `LandingPageTest` fails when an icon is missing.
- **Fonts per language**: each language loads only its own web font. An English page no longer downloads the Gujarati and Hindi fonts just because of the language switcher.
- **No more Google Fonts**: the admin panel, log in, sign-up, password pages, demo, advertiser portal and TV preview use `assets/css/fonts.css` with the fonts on this server.

## Tests

- `LandingPageTest::testCompleteFeatureListFromTheRegistry`
- `LandingPageTest::testSmallIconFontCoversThePublicPages`
- `CaptchaTest::test7SmartPolicyOnlyWhenRisky`

A browser check covers the tabs, the 3D tilt, the WhatsApp button and the cookie banner on 3 phone sizes, and confirms there are no JavaScript errors.
