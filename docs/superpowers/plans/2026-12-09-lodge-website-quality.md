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

## 5. Checks that need a proper tool

- Lighthouse (mobile) on a built version served from plain files, for performance, accessibility, best practices and SEO; record the scores in this plan and fix what it finds.
- Keyboard: the mobile menu opens, traps focus, closes on Escape and returns focus; every block's buttons and links can be reached.
- Colour contrast for each site theme (`resources/js/Support/siteThemes.js`), light and dark, against WCAG AA.
- Add the checks that pass to the full run (section L) so they stay passing.

## Order

1 and 3 are small and independent; 2 is small; 4 is the largest and benefits from 5's measurements first. 1 touches `PagePublishPane.vue`, which the publisher's workstream 3 also edited, so it goes after that is merged (done).
