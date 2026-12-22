# WhatsApp button on the public pages (2.10.10)

## Where it is

| Page | Where | Button id |
|---|---|---|
| Home `/` | under the hero buttons, and in the closing "Ready to bring your screens to life?" section | `waHero`, `waFinal` |
| Audience pages `/for/…` | the same two places | `waHero`, `waFinal` |
| Sign-up `signup.php` (form) | below the form, after "Start free trial" | `waSignup` |

The button is part of the page (not `position: fixed`), so it can never cover the cookie banner or a sign-up button. On phones it takes the full width, like the other buttons.

While the cookie banner is open, `assets/js/ads.js` adds bottom padding equal to the banner's height, so the end of a page (the sign-up page's WhatsApp button, for example) can still be scrolled above it.

## Number and message

**Number:** the support phone from Super Admin → Platform settings (`platform_support_phone`), turned into a WhatsApp number by `Landing::whatsappNumber()`. Accepted forms:

- `+<country code> …`
- `91` + a 10-digit mobile
- a 10-digit Indian mobile (6–9 first)
- `0` + a 10-digit mobile

A landline or a missing number shows no button.

The older contact chips still use `Landing::phoneLinks()` and are unchanged.

**Message** (`Landing::whatsappUrl()`), in the page's language. Example: *Hello! I came from the "Temples & religious places" page of your website (https://ledtv.akdwk.in/for/temples). Please tell me more about Krishna Cloud TV Management.*

The page name is "Home", the audience name, or "Free trial sign-up". The link is the page's public address (with `?lang=` for Gujarati / Hindi). Nothing about the visitor is included.

## Tracking

The existing click tracking in `assets/js/ads.js` sends `whatsapp_click` to GA4 (with `link_location` = the button id) and `Contact` (`content_name: whatsapp`) to Meta. It only does this after the visitor clicks "Accept all" in the cookie banner. Before that, or after "Only necessary", nothing is sent.

## Tests

`AudiencePagesTest::testWhatsAppButtonWithPageMessage` checks:

- the number formats;
- the button and its message on home, `/for/temples` and sign-up in 3 languages;
- the closing-section buttons on home and `/for/` pages;
- that the sign-up button comes after the form, and that the button is not floating;
- that no button appears for a landline.

The phone-size browser check is in `docs/TEST_REPORT.md`.
