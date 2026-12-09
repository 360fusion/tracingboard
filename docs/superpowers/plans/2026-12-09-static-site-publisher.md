# Static website publisher: making it solid

Goal: a lodge's public website is a folder of plain files that keeps working on any host while Tracing Board is down. Only the parts that genuinely need the platform (booking, documents, contact form, members-only pages) should depend on it, and those should fail politely.

Code: `app/Services/StaticSite/*` (`StaticSiteBuilder`, `StaticPagePrerenderer`, `SiteDeployer`, the connections), `app/Jobs/{BuildStaticSite,DeployStaticSite}.php`, `app/Http/Controllers/StaticSiteController.php`, `resources/js/Components/Pages/PagePublishPane.vue`, `app/Support/ZiggyScript.php`, tests in `tests/Feature/StaticSiteTest.php`. The CLAUDE.md "Static website export" paragraph describes the design.

## What a built version looked like (9 Dec 2026, local demo)

- `index.html` was 705 KB: 690 KB was Ziggy's route table, inline in every page, with 334 `admin.*` routes.
- The page data held the publisher's name, email and clubs. `Auth::forgetUser()` in `StaticSiteBuilder::fetch()` does not sign the session guard out, so a build run inside a web request (sync queue: the local demo) renders as the person who pressed Publish. Live and staging build on a `sites` worker with no session, so no published site is believed affected.
- Boost's `browser-logger-active` script was in the output (local only; Boost is not installed on live).
- Only `.htaccess` carries the 404 page and the security headers, so Nginx, GitHub Pages, Cloudflare Pages and Netlify get neither.
- Links start with `/`, so a version only works at the root of a domain.
- Nothing checks that a destination actually shows the version just pushed.
- Booking, documents and the contact form break silently when the platform is down.

## Workstreams

Each runs in its own worktree branch off `dev`; they touch different code, except that 1 and 2 both edit `StaticSiteBuilder` (1 owns `fetch()` and the route script; 2 owns `writeExtras()`, `htaccess()` and `rewrite()`).

### 1. Privacy and page weight (main session)
- Render static pages truly signed out: no user, no session data, a fresh guard; a test that a build started by a signed-in admin carries no name, email or club list.
- Ship the route table once per version as `/build/routes-{hash}.js` instead of inline in every page, built from the `guest` group and only the routes the public site calls.
- Strip dev-only scripts (Boost's browser logger, Vite client) from the output.
- Test: page size limit and no `admin.` / `superadmin.` route names in a built page.

### 2. Works on any host, and in a subfolder (session `site-any-host`)
- Write `_headers` (Netlify / Cloudflare Pages) and `_redirects` alongside `.htaccess`, from the same `securityHeaders()` and the club's redirects; a `404.html` GitHub Pages picks up; `.nojekyll` so GitHub Pages serves `_`-prefixed files.
- A version built for an address with a path (`settings.static_site_url` = `https://example.org/lodge/`) works there: every link, asset, picture and the route table use that base path.
- Tests for each file and for a subfolder build.

### 3. Destinations: proof it is live, and GitHub Pages (session `site-deploy-checks`)
- Each push includes `/.well-known/tracingboard-version.txt` (version id and build time). After a push, fetch it from the destination's public address and record whether it matches; on mismatch or no answer, mark the push "sent but not showing" and email the website editors (the existing `tellWebsiteEditors`).
- A GitHub destination can turn on GitHub Pages for the repository and branch (Pages API), set the custom domain (`CNAME` file) and show its status.
- A public address field per destination (where to check), shown on the Publish screen with the last check's result.

### 4. Polite failure when the platform is down (session `site-offline`)
- On the static site, booking buttons, document links, the contact form and members-only links check the platform is reachable (a small CORS-open endpoint, cached for the visit) and, if not, show "Online booking is unavailable just now, please try again later" in place of a broken page or a failed post; the contact form keeps what was typed.
- Event pages keep showing the date, venue and price from the built page.

### 5. Final check (main session, after merging 2 to 4)
- `php artisan test --compact tests/Feature/StaticSiteTest.php`, `composer analyse`, `npm run check:templates`, `npm run check:components`, then full run section L and a build pushed to a local folder served by a plain static server (`python3 -m http.server`) with the platform stopped.

## Not planned

Hold-then-pay-out and other payment work; a hosted CDN product of our own.
