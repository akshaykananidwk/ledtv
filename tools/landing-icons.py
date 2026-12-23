#!/usr/bin/env python3
"""2.11.0 Small icon font for the public pages (home, /for/ pages): only the Bootstrap Icons they use.
The full set is 127 KB font + 84 KB CSS; the subset is a few KB. Run after adding an icon to a public page:
    pip install fonttools brotli && python3 tools/landing-icons.py
Writes hotelcast/assets/landing/icons.woff2 and icons.css (both committed). LandingPageTest checks that every
icon class in the rendered public pages exists in icons.css."""
import re, pathlib
from fontTools import subset
from fontTools.ttLib import TTFont

root = pathlib.Path(__file__).resolve().parent.parent / 'hotelcast'
full_css = (root / 'assets/vendor/bootstrap-icons/bootstrap-icons.min.css').read_text()
codes = {m.group(1): m.group(2) for m in re.finditer(r'\.(bi-[a-z0-9-]+)::before\{content:"\\([0-9a-f]+)"\}', full_css)}
sources = ['index.php', 'for.php', 'core/Landing.php', 'core/Audiences.php', 'core/AdTracking.php', 'core/AkEarn.php',
           'assets/landing/landing.js', 'assets/js/ads.js']
used = set()
for s in sources:
    used |= set(re.findall(r'\bbi-[a-z0-9]+(?:-[a-z0-9]+)*', (root / s).read_text()))
used = sorted(u for u in used if u in codes)
extra = ['f26a', 'f4fa', 'f623']  # check / plus-circle / x-circle used by landing.css ::before rules
cps = sorted({int(codes[u], 16) for u in used} | {int(x, 16) for x in extra})
font = TTFont(root / 'assets/vendor/bootstrap-icons/fonts/bootstrap-icons.woff2')
opt = subset.Options(); opt.flavor = 'woff2'; opt.layout_features = []; opt.name_IDs = ['*']
sub = subset.Subsetter(opt); sub.populate(unicodes=cps); sub.subset(font)
font.flavor = 'woff2'; font.save(root / 'assets/landing/icons.woff2')
css = ('/* 2.11.0 Bootstrap Icons v1.11.3 (MIT), only the icons of the public pages — made by tools/landing-icons.py */\n'
       '@font-face{font-display:block;font-family:bootstrap-icons;src:url("icons.woff2") format("woff2")}\n'
       '.bi::before,[class*=" bi-"]::before,[class^=bi-]::before{display:inline-block;font-family:bootstrap-icons!important;'
       'font-style:normal;font-weight:400!important;font-variant:normal;text-transform:none;line-height:1;vertical-align:-.125em;'
       '-webkit-font-smoothing:antialiased;-moz-osx-font-smoothing:grayscale}\n'
       + ''.join('.%s::before{content:"\\%s"}' % (u, codes[u]) for u in used) + '\n')
(root / 'assets/landing/icons.css').write_text(css)
print(len(used), 'icons,', (root / 'assets/landing/icons.woff2').stat().st_size, 'bytes font,', len(css), 'bytes css')
