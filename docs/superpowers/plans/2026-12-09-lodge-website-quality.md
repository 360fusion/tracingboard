# Lodge websites: search, sharing, icons and speed

Follows the static publisher plan (`2026-12-09-static-site-publisher.md`). Found by checking Wealden Lodge's site on the demo, as the platform serves it and as a built version, on 9 Dec 2026.

Already fixed (commit 61778d69): page titles no longer end in "- Tracing Board"; the opening hero or slideshow title is the page's one h1; empty contact cards are hidden instead of "Not configured"; blocks without an id get a stable one, so form field ids are no longer `-undefined`.

## 1. A version knows its address before it goes out

Without "Your website's address" (`settings.static_site_url`) and without an active domain, `StaticSiteBuilder::siteAddress()` is null: the version has no `sitemap.xml`, and its canonical link and `og:url` are just `/`.

- On the Publish screen (`PagePublishPane.vue`), ask for the address before the first push or download when there is none, with a short reason ("search engines and link previews need it").
- When a destination has a public address (workstream 3), offer it as the site address.
- Test: a version built with no address warns on the Publish screen; one with an address has an absolute canonical and a sitemap.

## 2. Every shared link has a picture

`SiteSeo::forPage()` uses the page's share image, then the site's, then the club logo. The demo lodge had none of these, so links have no picture.

- Fall back further to the page's opening hero or slideshow image, then the first image on the page.
- News articles: the post's cover image first (check `SiteSeo` for posts).
- Show the share image the page will use in the page settings, so the editor sees it.
- Test: each fallback step.

## 3. Every site has a tab icon

`SiteSeo` sends `site_icon_url` only; with none set there is no icon at all.

- Fall back to the club logo, else a generated icon: the lodge's initial in its theme colour, made once and saved (PNG 32 and 180 px, plus `favicon.ico` at the root of a built version, which browsers ask for without being told).
- Test: icon tags for each case; a built version carries the icon files.

## 4. Lighter public pages

The public site loads about 252 KB of JavaScript and 213 KB of CSS (uncompressed). The CSS is the whole app's, admin screens included.

- Build a public stylesheet of its own (a second Vite input whose Tailwind sources are only the public site's components), and have `app.blade.php` load it for the public site and static versions.
- Check what the public JavaScript pulls in (Ziggy's `route()`, icon sets, date libraries) with a bundle report and split what only the admin uses.
- Measure before and after; the static builder copies whatever the manifest names, so check a built version still works with the platform stopped.

**Done (branch `claude/site-a11y-weight-5269ae`).** Measured on Wealden's built version (demo, home page, phone), files as `python3 -m http.server` sends them (no compression):

| | Before | After |
|---|---|---|
| Route table (`routes-*.js`, blocks the first paint) | 248 KB (guest table, 207 routes) | 39 KB (`site` table: `public.*` only) |
| Stylesheet (blocks the first paint) | 199 KB, gzip 27 KB (`app.css`) | 96 KB, gzip 15 KB (`site.css`) |
| `app.js` | 59 KB | 40 KB (no second copy of Ziggy's `route()`) |
| All JS loaded | 679 KB, gzip 152 KB | 451 KB, gzip 141 KB |
| Page weight (Lighthouse) | 944 KiB | 565 KiB |
| First contentful paint (Lighthouse, mobile) | 6.0 s | 4.2 s |

- `resources/css/site.css` (second Vite input; shared tokens and base styles moved to `shared.css`) reads Tailwind classes only from the files the public pages import. `npm run check:site-css` (in CI) walks those imports and fails if one is missing. `app.blade.php` loads it, and a guest gets the `site` route table, on `HandleInertiaRequests::isClubWebsite()` routes (`public.site*`, `public.event*`) rendering a `Public/` page; the Inertia version carries site/app, so moving between the website and the app is a full page load. Every element on the five demo pages has the same computed style with either stylesheet (phone and desktop, light and dark).
- The Inter preload is left off website pages: most themes never draw it; the traditional ones still load it through `@font-face`.
- Left alone: Vue + Inertia (192 KB) and `BlockRenderer` (125 KB, all blocks plus the block icon set). Splitting blocks into async components would make the prerendered page blank its blocks until each chunk arrives (Vue re-mounts rather than hydrates); worth doing only together with hydration.

## 5. Checks that need a proper tool

- Lighthouse (mobile) on a built version served from plain files, for performance, accessibility, best practices and SEO; record the scores in this plan and fix what it finds.
- Keyboard: the mobile menu opens, traps focus, closes on Escape and returns focus; every block's buttons and links can be reached.
- Colour contrast for each site theme (`resources/js/Support/siteThemes.js`), light and dark, against WCAG AA.
- Add the checks that pass to the full run (section L) so they stay passing.

**Done (branch `claude/site-a11y-weight-5269ae`).** Lighthouse 13.5 (mobile) on Wealden's built version served from plain files:

| Page | Performance | Accessibility | Best practices | SEO |
|---|---|---|---|---|
| Home, before item 4 | 63 | 100 | 96 | 92 |
| Home, after item 4 | 76 | 100 | 96 | 92 |
| About / Contact, after | 76 / 74 | 100 | 96 | 92 |

The remaining best-practices and SEO points are the missing `favicon.ico` (item 3) and a relative canonical link because the demo has no site address (item 1); caching is the test server's. Still slow on Lighthouse's simulated 4G: Vue + Inertia and the blocks bundle (see 4).

- Keyboard: the phone menu did not keep focus or close on Escape; now (PublicHeader) Tab and Shift+Tab cycle between the Menu button and its links while it is open, Escape closes it and focus returns to the button. Every link, button and field on the demo pages is reached with Tab; the blocks' code has no click handlers on elements Tab cannot reach.
- Contrast (all 41 themes, light and dark, home, about, contact, join, news; text over pictures and gradients is not judged). Fixed: the required-field star (red at 3.6:1; it now takes the label's colour) and the form errors (`rose-700`/`rose-300`); the masonic footer (`slate-500` on navy, 3.3:1); the classic layout's faded white text on the accent header and footer (3.5 to 4.4:1); the lodge gold schemes' small accent text on cream (4.4:1, 4.1:1 in the faded hero subtitle): `completePalette` now darkens `accentDeep` to 5.5:1 against the tint, given shades included. All 82 combinations now pass.
- Full run section L: L4 (menu by keyboard on the built version), L5 (Tab reaches everything on each built page), L6/L7 (contrast in every theme, light and dark). Checks live in `tests/journeys/site-checks.mjs`. Not run end to end here (the full run resets the shared demo database); the same functions were run against the demo.

## Order

1 and 3 are small and independent; 2 is small; 4 is the largest and benefits from 5's measurements first. 1 touches `PagePublishPane.vue`, which the publisher's workstream 3 also edited, so it goes after that is merged (done).
