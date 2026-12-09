# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Commands

```bash
composer setup                                  # install, .env, key, migrate, npm build
composer dev                                    # runs the dev processes (`php artisan dev`, see `dev:list`); its worker takes transactional,default,bulk. Website builds need `php artisan queue:work --queue=sites` with the Vite dev server stopped
npm run build                                   # Vite build; needed after any Vue/CSS change if `composer dev` isn't running
php artisan test --compact                      # full suite (in-memory SQLite, about 3 minutes; the cross-club sweeps and lodge seeder tests are the slowest)
php artisan test --compact tests/Feature/SecurityAuditTest.php --filter=test_name
vendor/bin/pint --dirty --format agent          # required after touching PHP
composer analyse                                # PHPStan/Larastan at level 6; the problems that already existed are in phpstan-baseline.neon, so only new code is held to it (fix some, then regenerate with --generate-baseline)
npm run lint                                    # ESLint + eslint-plugin-vue over resources/js (warnings are existing style; errors fail CI)
composer check                                  # what CI runs: pint --test, PHPStan, tests
npm run check:templates                        # every Vue template only reads names its script defines (catches `window.print()` in a template, or a name left behind when a section is moved)
npm run check:components                        # renders every component split out of the big pages (settings, accounting, website builder, dialogs) with stand-in data
npm run check:urls                              # which accounting tab and report an address names, the website builder's page and screen addresses, and its page-settings rules
npm run check:ranges                            # the reports tab's preset date ranges and the financial-year labels, including January and leap-year edges
npm run check:blocks                            # every element in the page editor's palette builds a block of its own type and appears in the insert menu
npm run check:design                            # no new off-palette or hex colours, 6px buttons, emoji in buttons or Title Case labels; known cases are in tests/js/design-baseline.json (lower it with `node tests/js/design-check.mjs --update` after fixing some; the counts should only go down)
```

Herd serves the app at `tracingboard.test` (a `herd link`; `club-manager.test`, from the folder name, still works and the phone app's dev config uses it; the Herd line in the Boost section below assumes the folder name). The CLI PHP memory limit (128M) is low: tests that decode large images set `memory_limit` themselves.

Keep replies concise. Record a rule in `.ai/rules` (Boost's `record-rule`) only when the user explicitly asks for one, never as a by-product of other work. (Kept here because `php artisan boost:update` rewrites the Boost section below.) Socialite is only a dependency of `360fusion/launchpad`, not used by the app, so its Boost skill is left out.

## Architecture

Multi-tenant club manager (Masonic lodges and rowing clubs) on Laravel 13 / Inertia v3 / Vue 3 / Tailwind v4, with Livewire 4 for the accounting and committee screens.

**Tenancy and URLs.** A user belongs to clubs through the `club_user` pivot (`role`: owner/admin/treasurer/coach/member, `status`: active/pending/past). Club slugs sit at the top level of the URL space, so `App\Support\ReservedClubSlugs` keeps them from shadowing fixed paths. Areas:
- `/members/...`: the unified member area (dashboard, calendar, inbox, per-club pages at `/members/{slug}/...`). Queries come from `App\Support\MemberScope`, which limits every page to the user's active clubs (all of them, or one).
- `/{slug}/admin/...`: club admin. `/site/{clubSlug}`: public website. `/{slug}` and old `/clubs/...` URLs are redirects.
- A lodge's own domain (`ClubDomain`, served only once `domain_status` is `active`): the global `IdentifyTenantByDomain` middleware rewrites `lodge.org/x` to the `/site/{slug}/x` route before routing, so site routes need no second copy. Build public site links with `/site/{slug}` and pass canonical or sitemap URLs through `ClubDomain::publicUrl()`. `settings.site_redirect_to_domain` forwards `/site/{slug}` to the domain. Caddy asks `/internal/domain-allowed` before issuing a certificate. A new domain only goes `active` when its DNS points here *and* it carries the TXT record `_clubmanager-verify.<domain>` (`ClubDomain::ownershipRecord()`; a value only that club can know), so one club cannot claim a hostname that already points at the platform; domains already active are not re-checked for it. Tests fake DNS with `ClubDomain::useDnsLookup()`.

**Authorization is keyed on the URL shape, not per controller.** `EnsureUserCanAdministerClub` is appended to the web group and self-activates on any route with a `{clubSlug}`/`{slug}` segment followed by `/admin`. It maps the first segment after `/admin` to a capability via `config/club_permissions.php` (`route_map`), and each club can override roles per capability in `settings.permission_matrix`. Consequences:
- A new admin section must be added to `route_map`, otherwise it falls back to "any staff role".
- Club actions that live outside `/admin` (member approve/import/export, domain) need `->middleware('club.admin:manage_members')` (the alias takes a capability).
- Inside code, use `App\Support\ClubAccess` (`can`, `authorize`, `canAssignRole`); only owners may grant, change or remove `owner`.
- Livewire updates hit `/livewire/update`, not the page URL, so the admin middleware is registered as persistent and every public identifier (`clubSlug`, `meetingId`, ...) is `#[Locked]`. Look records up with `where('club_id', ...)`, never bare `find($id)` from client input, and load users through `$club->users()`.
- `tests/Feature/AdminRouteSweepTest.php` requests every admin route as a member, another club's admin and each staff role; it fails when a route is left unprotected or unmapped.

**Conventions added by the 2026-10 quality pass.**
- Controllers get the club from the URL with `$this->findClub($clubSlug)` (cached on the request; the admin middleware loads it first), never `Club::where('slug', ...)->firstOrFail()`. Forms with long rule lists use a `FormRequest` that extends `App\Http\Requests\ClubRequest` (`StorePostRequest`, `StoreEventRequest`, `UpdateClubSettingsRequest`).
- Roles are `App\Enums\ClubRole` and the club membership status is `App\Enums\ClubMemberStatus`; use their cases instead of strings.
- Big pages are split into components by section (`Components/Settings`, `Components/Accounting/{Reports,Sections}`); a section gets the page's `form` and read-only values as props. A template cannot call `window` or `setTimeout`: put those in the script.
- Routes live in `routes/{public,club,superadmin,legacy}.php` (required in that order by `routes/web.php`: the first match wins) and `routes/api.php` (stateless, no CSRF). Ziggy sends a visitor only the routes of their area (`config/ziggy.php`, chosen in `app.blade.php`); `HandleInertiaRequests::version()` includes the group so signing in or out forces a full page load.
- Loops over accounts, members or rows must not query per item: `Account::loadTotals()`, `Account::actualsForYear()` and `Member::loadActiveOffices()` load a whole list in one query. Tests compare query counts before and after adding rows.
- Tests build clubs with `Club::factory()` and `ClubType::factory()`.
- Financial rows are protected from `ON DELETE CASCADE` of a club or user on PostgreSQL (migration `protect_financial_records_from_cascade_deletes`); there is no code path that deletes a club or a user.

**Code layout.** `app/Models`, `app/Http/Controllers` and `resources/js/Pages` hold most of the app (Inertia pages, controllers often over 500 lines; `AccountingAdminController` and `Accounting/Index.vue` are very large). `app/Domains/ClubAccounting` is a second, Livewire-based layer (models on `club_acc_*` tables, services, Blade views in `resources/views/livewire`) for banking, reconciliation, subscriptions, members roster, candidates and committee governance. Shared UI kit: `resources/js/Components/Ui`; dark mode is the `.dark` class and the members layout has an optional side nav (`Utils/navMode`). Fonts are self-hosted in `public/fonts` (`@font-face` in `app.css`); load no font from an outside service, since the static sites' security policy only allows the site's own fonts.

**Cross-cutting helpers in `app/Support`** that new code should reuse:
- `UploadRules` / `ImageDownscaler`: every upload uses them (no SVG or HTML, 6000px max side, photos shrunk to 1920px). Rules on nested keys make `validated()` drop the sibling keys, so validate block files in a separate call.
- `RichTextSanitizer` and the `SanitizedHtml`/`SanitizedHtmlBlocks` casts sanitise on write for posts, pages and newsletters (those fields are rendered with `v-html`); block URL fields are also scheme-checked there.
- `Csv::safe()/line()` for any CSV output (formula injection, quoting).
- `Currencies` / `Club::currencyCode()`: each club keeps all its books in one currency (`settings.currency`, else its province's country, else GBP). Only currencies of countries that have a grand lodge or province are offered (registry in `Currencies`; add a country there to support a new one). The currency locks once the club has financial records (amounts are not converted). Never hard-code `£` or `'GBP'`: use `Currencies::format($amount, $club)` / `$club->currencyCode()` in PHP, `$cs` (symbol) in Vue templates, `currencySymbol()` in Vue scripts, and `$cs` in Livewire Blade views (a view composer supplies it from the component's `clubSlug`). Pages spanning several clubs must format per club on the server.
- **Member names:** a member's title is never entered. It is their `masonic_rank` (`Member::MASONIC_RANKS`: Bro, WBro, VWBro, RWBro, MWBro) and `Member::title` reads it, so the two cannot disagree; the old `members.title` column is ignored. Show a member with `formatted_rank_name` (rank, name, then grand and provincial rank) and use `full_name` only where no title is wanted. Do not build names by hand from `first_name`/`last_name`, and take the rank dropdown options from `Member::MASONIC_RANKS`.
- **Events:** bookings live in `event_registrations` (one booking) and `event_attendees` (the booker plus each guest, each with their own ticket type and starter/main/dessert). Never write bookings directly: go through `App\Services\Events\EventRegistrationService` (capacity with a row lock, waitlist, guest limits, meal and ticket validation, public guest tokens). An organiser adds or edits a booking for a member or visitor with `EventRegistrationService::saveByOrganiser` (through `EventOrganiserBookingController`; member search is `admin.events.member_search`), which skips the member-facing closing date, audience and guest-limit checks but still validates meals and tiers and refuses a price change once something is paid. Member and public event payloads come from `EventPayload`; guest list, catering summary and CSV come from `GuestListBuilder`. Edit dishes and ticket types in place (by id), because attendees point at them.
- **Event payments:** a lodge sets up `ClubPaymentMethod`s once (bank transfer, card, pay later, on the night; config is encrypted) and switches them on per event with `EventPaymentMethod`, each with an optional discount or fee. The lodge's Payment options page lists every kind with a switch (`is_active`); an option can only be switched on once `hasCompleteDetails()`, and switching it on adds it to every upcoming event that has no row for it (`offerOnUpcomingEvents`), so new events and existing ones offer it by default and the event form is only for per-event discounts and fees. The event form keeps an unsaved draft in the browser (`useDraft`). `EventPricing` is the only place a price is worked out (whole pence; the booking screen, the stored booking and the advertised price all use it); fees are refused on card and bank. Never change a booking's paid status directly: use `EventPaymentService`, which writes the append-only `event_payment_log` (who, when, amount, reason) and posts the ledger entry. Reminders run from `app:send-event-payment-reminders` (needs the server scheduler). Card payments use each lodge's own Stripe account: `StripeGateway` is the only code that calls Stripe (mock it in tests), `EventOnlinePayment` creates the Checkout session (repricing to the online option so paying early keeps the discount) and handles `POST /webhooks/stripe/{club}` (signature-checked with that lodge's secret, tied to a session started for that booking in that lodge; starting again expires the earlier page, recorded once per Stripe payment id). Cashier's routes are disabled. A lodge can also connect Stripe to the platform instead of pasting keys (`EVENTS_PLATFORM_PAYMENTS`, `config/platform_payments.php`): `StripeConnectController` links an existing account (Standard OAuth) or creates an Express one, `StripeConnectGateway` is the only code calling Connect, and the card option's `config.stripe_mode` is `connect`. Payments are direct charges on the lodge's account with the platform commission (`PlatformFees`) as `application_fee_amount`, confirmed by the single signed webhook `POST /webhooks/stripe-connect` (`EventOnlinePayment::handleConnectWebhook`) and logged in `platform_payments`; a lodge must accept the terms (`ClubPlatformAccount::canTakePayments`) before it is offered. Hold-then-pay-out mode and payout statements are not built. Card payments stay hidden until `EVENTS_ONLINE_PAYMENTS=true` and the lodge has saved both Stripe keys. PayPal works the same way beside card (`PayPalGateway` is the only code calling PayPal; the payer is captured on return, `POST /webhooks/paypal/{club}` is the backup; it needs client id, secret and webhook id, and only shows in currencies PayPal supports). Event emails (booking, guest, reminder, receipt, refund, waiting-list place) are wording the superadmin edits under Email templates, and each lodge can override for itself at `/{club}/admin/email-templates` (`club_email_templates`, sanitised by `EmailTemplateSanitizer`, only the keys in `EmailTemplate::LODGE_EDITABLE`, and only that email's own placeholders so a guest email can never gain payment details): fill them with `App\Support\EmailTemplate`, send follow-up ones through `EventMailer` (it never lets a mail error undo a booking or payment), and add any new template with a migration, because the seeder only runs on an empty table.
- **Meeting replies:** `app:send-meeting-replies` (hourly, from 9am lodge time) runs each published meeting's schedule from the lodge's settings (`meeting_ask_days` 7, `meeting_deadline_days` 3, `meeting_confirm_days` 1): ask members who have not replied, a last call the day dining closes, the Secretary's numbers (`MeetingNumbersMail`) once `rsvp_cutoff_at` passes (new meetings default to midnight before the numbers day, `MeetingReplies::defaultCutoff`), and a reminder to those coming; each step is stamped on the meeting (`replies_requested_at`, ...) so it goes once. Emails link to signed reply pages (`MeetingReplies::replyUrl`, route `summons.reply`) instead of making new tokens, so the summons link keeps working. After the cut-off a reply may drop dining but not add it (`MeetingReplies::guardDining`, used by every member write path), and once the numbers have gone each change is emailed to the Secretary (`afterChange`). Dining can be paid by card or PayPal at any point through the lodge's own options (`MeetingDiningPayment`, recorded by the same Stripe and PayPal webhooks: `meeting_rsvp_id` in Stripe's metadata, a PayPal custom id starting `mr`); each place keeps the payment that paid it (`online_provider`, `online_payment_id`), and a place paid then dropped is listed under "Paid but no longer dining" on the dining list for an owner or admin to refund through the same provider. Sync guests with `MeetingReplies::syncGuests`, which keeps a paid guest (as not dining when taken off) and hides them from the member with `listedGuests`. A lodge can set `settings.caterer_email`: the caterer gets the count, menu and dietary needs only (`MeetingNumbersMail` with `forCaterer`), and there is a caterer sheet (`admin.meetings.dining.caterer`, PDF with `?download=1`). The emails are templates (`meeting_reply_*`, `meeting_numbers*`) that lodges can reword. Read a guest's price with `MeetingReplies::guestFee` (the stored fee is a decimal string, so `"0.00" ?:` is wrong).
- **Paying by bank transfer:** a member can say they have paid (`said_paid_at` on event bookings and meeting replies, through `EventPaymentService::saidPaidByBank` / `MeetingDiningPayment::saidPaidByBank`); that marks nothing paid and only stops payment reminders. Money is marked paid when the Treasurer matches the bank line (`event_registration` and `meeting_dining` in `BankReconciliationMatcherService`, by reference and amount; the line is kept in `bank_transaction_id` so lists show "seen in the bank"). "Confirm all exact matches" uses `exactMatch`, which only takes a line with exactly one certain (100) match to a one-off document.
- **Signing-in book:** who actually came to a meeting (`SigningInBook`, `/{club}/admin/meetings/{id}/signing-in`, made for a phone at the door): members on their reply row (`attended_at`, a row is made if they never replied), members' guests on theirs, and visitors who walk in in `meeting_walk_ins`. `/{club}/admin/meetings/attendance` gives each member's attendance over the last year, counting only meetings where the book was used, longest absent first ("not seen in the last 3 meetings" for the Almoner).
- **Email and newsletters:** the platform's mailables are `ShouldQueue` on the `transactional` queue (so tests use `Mail::assertQueued`), and a worker must run `--queue=transactional,default,bulk`; static website builds and sends run on their own `sites` queue with a second worker (`--queue=sites`), so newsletters never wait behind them. Newsletters send only through `NewsletterSender` (draft to sent once; `SendNewsletterJob` builds recipients with `NewsletterAudience`, then one `SendNewsletterDelivery` per person on the `bulk` queue, recorded in `newsletter_deliveries`, unique per newsletter and email). Members are signed up to their club's channels unless they opted out (mandatory channels cannot be opted out); visitors need an active subscription. Every email has a private one-click unsubscribe link (`/webhooks/newsletters/unsubscribe/{token}`) and a browser copy (`/site/newsletter/{token}`). The digest (`app:send-weekly-digest --scheduled`, hourly) goes through the same path.
- **Candidate pipeline** (`app/Domains/ClubAccounting/{Enums/CandidateStage,Models/Candidate,Models/CandidateEvent,Services/CandidateTransitionService}.php`, Livewire pages `Candidates/{CandidatePipeline,CandidateDetail}` sharing `Concerns/HandlesCandidateActions`): enquiry → first interview → informal meeting → lodge committee → proposed (Form P, committee recommendation, proposal date) → accepted (ballot result; only elected/not-elected is stored, never vote counts) → initiated (creates a `Member`, unchanged). Every stage change goes through `CandidateTransitionService::transitionStage()` (one step at a time; skipping or going back needs a reason) or `reject()`/`close()`/`hold()`/`reopen()` (owner/admin only), each writing an unchangeable row to `club_acc_candidate_events`; only plain notes/calls/meetings can be edited or removed. The board only shows the six active stages; Initiated/Rejected/Closed live in a "Completed and closed" strip. This is a first pass at UGLE Form P and Rule 159/163 (proposal at a regular meeting, ballot at the next, initiate within a year) built from public secretary handbooks, not verified against the Book of Constitutions — check with a Provincial Secretary before relying on the exact rule numbers or deadlines.
 sign-up confirmation is only enforced once a real mail driver is set (`log`/`array` skip it); `REQUIRE_EMAIL_VERIFICATION` overrides.

- **Static website export:** the website builder's Publish screen (`StaticSiteController`, `/{club}/admin/pages/publish`) builds a club's public site as plain files with `App\Services\StaticSite\StaticSiteBuilder` (queued `BuildStaticSite`): each page is rendered in-process as a signed-out visitor with the `static_site` request attribute (shared to Vue as `staticSite`, which makes links plain page loads and sends events, bookings, documents, the contact form and members-only pages to the platform), then drawn by headless Chrome when it is available (`StaticPagePrerenderer`; without Chrome the page keeps its data and Vue draws it). Each build is a version in its own folder on the `sites` disk with a `current` symlink switched in one step (`SiteRelease`, newest 5 kept). A lodge can serve the live version on its domain (`settings.static_site_serve`, answered from the files by `IdentifyTenantByDomain`), download it as a zip, or push it with `SiteDeployer` (queued `DeployStaticSite`) to FTP(S) (`FtpConnection`, public addresses only) or GitHub (Git Data API, one commit per push); pushes send only changed files by comparing `.clubmanager-manifest.json` and only delete files a previous push sent. The contact form route is CSRF-exempt and open to CORS so static sites can post to it. While a lodge serves the files (or a destination takes new versions automatically), saving a page, post, event, redirect or the club asks for a rebuild 30 minutes after the last edit (`RebuildsStaticSite` observer) and `app:rebuild-static-sites` runs nightly. Always ask for a version with `BuildStaticSite::request()`, never by dispatching the job: a version exists from the request on (`queued` → `building` → `ready`/`failed`, with page progress), a club has at most one waiting, Publish now turns a waiting automatic one into an immediate one, one build per club runs at a time (`WithoutOverlapping`), and a job only builds a version that is still `queued`; `SiteRelease::linkHost` keeps `sites/hosts/{domain}` linked to the live version so Caddy can serve it without PHP (rule in REMINDERS.md). A GitHub target with a cPanel folder also commits a `.cpanel.yml` (`SiteDeployer::cpanelYaml`). Every push also sends `.well-known/tracingboard-version.txt` (`SiteDeployer::VERSION_FILE`); after a done push `CheckStaticSiteLive` reads it back from the destination's public address (`config.public_url`, else `static_site_url`, else the GitHub Pages address; public addresses only, no redirects followed), retrying for about two minutes, and records `check_status` (`live`/`not_showing`) on the deploy, emailing the website editors when it is not showing. A GitHub target can turn on GitHub Pages (`SiteDeployer::githubPages`, token needs "Pages: read and write"); with Pages on, each push commits a `CNAME` for the lodge's domain. Destinations are FTP(S), SFTP (`SftpConnection`, server key remembered on the first push), cPanel's API with a token (`CpanelConnection`; removed files go to cPanel's trash) and GitHub; the file kinds share `RemoteFiles` and the push loop. A destination can take each new version automatically (`config.auto_send`); an automatic build identical to the live one is discarded, and failures of automatic work email the club's website editors. A version copies only the public site's code (walked from the Vite manifest), hard-links files unchanged from the live version, carries the security headers from `StaticSiteBuilder::securityHeaders()` in its `.htaccess` (also sent when we serve it, and in the Caddy rule), and can be previewed under `/{club}/admin/pages/publish/releases/{id}/preview/` before it goes live. `settings.static_site_url` is the address a self-hosted site is built for (canonical links, link previews, sitemap). The Publish screen asks for it before the first push or download when there is none (no sitemap and relative canonical links otherwise), offering a destination's public address. A path in it (`https://example.org/lodge/`) builds the version for that folder (`StaticSiteBuilder::basePath()`): every link, asset and server rule starts with it. Besides `.htaccess`, a version carries `_headers` and `_redirects` (Netlify, Cloudflare Pages), `.nojekyll` and `404.html` (GitHub Pages) and `favicon.ico`. Pages are rendered with the session emptied for the request (forgetting the user is not enough: the session guard reads them back), so nothing of the person who pressed Publish reaches the files; the Ziggy route table is one shared file per version (`build/routes-{group}-{hash}.js`, rewritten from the `ziggy.routes` address), and a visitor on a lodge's website gets the small `site` group (`public.*`, `HandleInertiaRequests::isClubWebsite()`) and its own stylesheet `resources/css/site.css` (only the public site's files; `npm run check:site-css` guards it). On a static site every link to the platform first asks `/api/v1/ping` (`usePlatformCheck`), and if it does not answer the visitor stays put with a notice; the contact form keeps what was typed when the post fails. On the password-protected staging site `RequireStagingPassword` lets the builder's own requests (the `static_site` attribute) and Chrome's signed ones through. Share pictures fall back from the page's own to the site's, the logo, then the first picture on the page (`SiteSeo`), and the tab icon from the chosen one to the logo, then a drawn initial (`SiteIcon`).

**Conventions that came out of the audit** (keep new code in line with these):
- **Form requests and authorization order.** Convert an inline `validate()` to a form request only when nothing has to be decided first. If an `abort`/authorization check must come before validation (for example `MemberSignatureController`, where a non-member must get a 403 and not a validation redirect), validate inline with `(new TheRequest)->rules()`. `AdminRouteSweepTest` fails when a route answers a non-member with anything but a refusal.
- **Larastan.** `parseModelCastsMethod: true` in `phpstan.neon` is what lets it read `casts()`; keep it on. Attribute accessors must be `protected function x(): Attribute`, Eloquent relations need `@return HasMany<Model, $this>`-style docs, and a model using `InteractsWithMedia` needs `@use InteractsWithMedia<\App\Models\Media>`. Do not regenerate the baseline to hide a new "undefined method" error: the count should only go down.
- **Big Vue pages.** Sections that edit the page's form (`useForm`) get it as a prop and mutate it on purpose (`vue/no-mutating-props` runs with `shallowOnly`); any state a section assigns itself (`showX = false`, a filter, a toggle) is a `defineModel` or an emitted event, never an assigned prop. State and actions that belong together live in a composable under `resources/js/Composables` (`useBankConnections`, `useStatementLines`, `useAccountingSettingsForms`, `useColourSchemeEditor`, `usePagePreviewLink`, ...). After moving anything, run `npm run check:templates` and `npm run check:components`, and open the screen.
- **Financial years.** A year number (report, year close, budget, auditors' and examiner's sign-off) is the calendar year the lodge's financial year ends in (`settings.financial_year_end_month`, April by default): turn dates into it with `Club::financialYearFor()` and years into dates with `Club::financialYearRange()`, never `whereYear()` or `now()->year`.
- **Face ID / fingerprint sign-in (app only).** `DeviceSignInController`: a phone that turns it on (straight after a password sign-in, or with the password) gets a 64-character key; only its hash is stored (`device_sign_in_keys`). The app keeps the key in the Keychain (`.biometryCurrentSet`) or Android Keystore (strong biometrics, invalidated by a new enrolment; Android 11+) through the AppLock plugin in `mobile/`, and `POST /login/device` signs in with it. A new password (`UpdateUserPassword`, `ResetUserPassword`) removes every key; unused for 180 days it stops working. It skips two-factor on purpose: the phone plus its face or finger stand in for it. `auth.signed_in_at` in the session (set on the `Login` event) says how recent the sign-in was; a `Login` listener must never return `false`, which stops the later ones.
- **Superadmin audit log and `app:doctor`.** Every non-GET request under `/superadmin` is recorded by `RecordSuperAdminActions` in the append-only `superadmin_actions` table (who, route, submitted input, and each model created, updated or deleted with its before and after; names that look like secrets are stored as `(changed)`, see `SuperAdminLog`). A new superadmin route needs nothing: put it inside the group in `routes/superadmin.php`. It is read at `/superadmin/audit-log`. `php artisan app:doctor` (`HealthChecks`) says whether an install is set up to be live; it fails on production or with `--strict`, warns elsewhere, so run it after a deploy. Add a check there when a new setting must be present in production. `/up` (for an uptime monitor) fails unless the database answers and Launchpad's scheduler and queue heartbeats were seen in the last five minutes (`HealthChecks::assertLive`; not checked on local/test). `OpsAlerts` emails `OPS_ALERT_EMAILS` (else the superadmins) when a job fails or a new kind of error is reported, sent directly rather than queued, each kind at most once an hour.
- **Status strings.** Invoice and bill statuses are `App\Enums\DocumentStatus`, events `App\Enums\EventStatus`; the columns stay plain strings, so compare with `->value` and do not add Eloquent casts (collection `where('status', ...)` and Blade comparisons would silently stop matching).

**Files.** Media goes through Spatie MediaLibrary on the public disk. Accounting invoice/bill attachments are the exception: they are stored on the private `local` disk and served only by `admin.accounting.attachments.show` (needs `manage_billing`). Gateway secrets in club settings are encrypted and never sent back to the browser.

**Database.** PostgreSQL is the intended database for production and what local dev runs (`DB_CONNECTION=pgsql`); the test suite runs on in-memory SQLite. Raw SQL and migrations must work on PostgreSQL first. Migrations that special-case a driver (`protect_financial_records_from_cascade_deletes`, `drop_status_check_constraint_from_accounting_bills`) only act on `pgsql`. The Forge staging server is still shared MySQL 8.4 until it is moved to PostgreSQL, so the cascade protection is not active there.

**Environment.** The "dev" site is a staging server (`APP_ENV=development`, `APP_DEBUG=false`); production password checks (`uncompromised`) only run when `APP_ENV=production`. `SESSION_SECURE_COOKIE` and `TRUSTED_PROXIES` are set per server.

<laravel-boost-guidelines>
=== foundation rules ===

# Laravel Boost Guidelines

## Foundational Context

This application is a Laravel application running on PHP 8.4. Always use the APIs that match the installed major version of each package — do not assume a version.

Before relying on a package's API, confirm its installed version:
- PHP packages: run `composer show --direct` to list direct dependencies with versions, or `composer show <vendor/package>` for a single package.
- JS packages: check `package.json` for the installed versions.

## Skills Activation

This project has domain-specific skills available in `**/skills/**`. You MUST activate the relevant skill whenever you work in that domain—don't wait until you're stuck.

## Conventions

- You must follow all existing code conventions used in this application. When creating or editing a file, check sibling files for the correct structure, approach, and naming.
- Use descriptive names for variables and methods. For example, `isRegisteredForDiscounts`, not `discount()`.
- Check for existing components to reuse before writing a new one.

## Verification Scripts

- Do not create verification scripts or tinker when tests cover that functionality and prove they work. Unit and feature tests are more important.

## Application Structure & Architecture

- Stick to existing directory structure; don't create new base folders without approval.
- Do not change the application's dependencies without approval.

## Frontend Bundling

- If a frontend change doesn't show in the UI or you get a "Unable to locate file in Vite manifest" error, run `npm run build` or ask the user to run `npm run dev` or `composer run dev`.

## Documentation Files

- You must only create documentation files if explicitly requested by the user.

=== boost rules ===

# Laravel Boost

## Tools

- Laravel Boost is an MCP server with tools designed specifically for this application. Prefer Boost tools over manual alternatives like shell commands or file reads.
- Use `database-query` to run read-only queries against the database instead of writing raw SQL in tinker.
- Use `database-schema` to inspect table structure before writing migrations or models.
- Use `get-absolute-url` to resolve the correct scheme, domain, and port for project URLs. Always use this before sharing a URL with the user.
- Use `browser-logs` to read browser logs, errors, and exceptions. Only recent logs are useful, ignore old entries.

## Searching Documentation (IMPORTANT)

- Use `search-docs` before changes that depend on Laravel ecosystem APIs, behavior, configuration, or version-specific syntax. Skip it for copy-only edits and other changes where package documentation is irrelevant. Reuse sufficient results already in context instead of searching again.
- Pass a `packages` array to scope results when you know which packages are relevant.
- Use multiple broad, topic-based queries: `['rate limiting', 'routing rate limiting', 'routing']`. Expect the most relevant results first.
- Do not add package names to queries because package info is already shared. Use `test resource table`, not `filament 4 test resource table`.

### Search Syntax

1. Use words for auto-stemmed AND logic: `rate limit` matches both "rate" AND "limit".
2. Use `"quoted phrases"` for exact position matching: `"infinite scroll"` requires adjacent words in order.
3. Combine words and phrases for mixed queries: `middleware "rate limit"`.
4. Use multiple queries for OR logic: `queries=["authentication", "middleware"]`.

## Project Rules

- This project contains committed, area-grouped rules in `.ai/rules` when that directory exists, including path-scoped framework guidelines under `.ai/rules/boost`. Before you enter plan mode or create/edit any file, you MUST first: open @.ai/rules/index.md (it maps file globs to rule files), read every rule file whose globs cover the path(s) in scope, and run `grep -rin 'keyword' .ai/rules` to catch what a path match alone misses. Do not write code until you have read and are following every matching rule. If `.ai/rules` does not exist, continue without it.

## Artisan

- Run Artisan commands directly via the command line (e.g., `php artisan route:list`). Use `php artisan list` to discover available commands and `php artisan [command] --help` to check parameters.
- Inspect routes with `php artisan route:list`. Filter with: `--method=GET`, `--name=users`, `--path=api`, `--except-vendor`, `--only-vendor`.
- Read configuration values using dot notation: `php artisan config:show app.name`, `php artisan config:show database.default`. Or read config files directly from the `config/` directory.

## Tinker

- Execute PHP in app context for debugging and testing code. Do not create models without user approval, prefer tests with factories instead. Prefer existing Artisan commands over custom tinker code.
- Always use single quotes to prevent shell expansion: `php artisan tinker --execute 'Your::code();'`
  - Double quotes for PHP strings inside: `php artisan tinker --execute 'User::where("active", true)->count();'`

=== php rules ===

# PHP

- Always use curly braces for control structures, even for single-line bodies.
- Use PHP 8 constructor property promotion: `public function __construct(public GitHub $github) { }`. Do not leave empty zero-parameter `__construct()` methods unless the constructor is private.
- Use explicit return type declarations and type hints for all method parameters: `function isAccessible(User $user, ?string $path = null): bool`
- Follow existing application Enum naming conventions.
- Prefer PHPDoc blocks over inline comments. Only add inline comments for exceptionally complex logic.
- Use array shape type definitions in PHPDoc blocks.

=== deployments rules ===

# Deployment

- Laravel can be deployed using [Laravel Cloud](https://cloud.laravel.com/), which is the fastest way to deploy and scale production Laravel applications.
- Activate the `deploying-to-cloud` skill whenever deploying to Laravel Cloud, configuring Cloud environments or resources, using the Cloud CLI, or troubleshooting Cloud deployments.

=== herd rules ===

# Laravel Herd

- The application is served by Laravel Herd at `https?://[kebab-case-project-dir].test`. Use the `get-absolute-url` tool to generate valid URLs. Never run commands to serve the site. It is always available.
- Use the `herd` CLI to manage services, PHP versions, and sites (e.g. `herd sites`, `herd services:start <service>`, `herd php:list`). Run `herd list` to discover all available commands.

=== tests rules ===

# Test Enforcement

- Add or update tests for behavior and logic changes when a test provides meaningful regression coverage.
- Pure copy, styling, and layout-only changes do not require new or updated tests.
- When test coverage applies, run the affected tests and ensure they pass.
- Test the changed behavior and its important failure modes, but do not add tests beyond them.
- Read the `testing-best-practices` skill before writing tests.

=== inertia-laravel/core rules ===

# Inertia

- Inertia creates fully client-side rendered SPAs without modern SPA complexity, leveraging existing server-side patterns.
- Components live in `resources/js/Pages` (unless specified in `vite.config.js`). Use `Inertia::render()` for server-side routing instead of Blade views.
- ALWAYS use `search-docs` tool for version-specific Inertia documentation and updated code examples.
- IMPORTANT: Activate `inertia-vue-development` when working with Inertia Vue client-side patterns.

# Inertia v3

- Use all Inertia features from v1, v2, and v3. Check the documentation before making changes to ensure the correct approach.
- New v3 features: standalone HTTP requests (`useHttp` hook), optimistic updates with automatic rollback, layout props (`useLayoutProps` hook), instant visits, simplified SSR via `@inertiajs/vite` plugin, custom exception handling for error pages.
- Carried over from v2: deferred props, infinite scroll, merging props, polling, prefetching, once props, flash data.
- When using deferred props, add an empty state with a pulsing or animated skeleton.
- Axios has been removed. Use the built-in XHR client with interceptors, or install Axios separately if needed.
- `Inertia::lazy()` / `LazyProp` has been removed. Use `Inertia::optional()` instead.
- Prop types (`Inertia::optional()`, `Inertia::defer()`, `Inertia::merge()`) work inside nested arrays with dot-notation paths.
- SSR works automatically in Vite dev mode with `@inertiajs/vite` - no separate Node.js server needed during development.
- Event renames: `invalid` is now `httpException`, `exception` is now `networkError`.
- `router.cancel()` replaced by `router.cancelAll()`.
- The `future` configuration namespace has been removed - all v2 future options are now always enabled.

=== laravel/core rules ===

# Do Things the Laravel Way

- Use `php artisan make:` commands to create new files (i.e. migrations, controllers, models, etc.). You can list available Artisan commands using `php artisan list` and check their parameters with `php artisan [command] --help`.
- If you're creating a generic PHP class, use `php artisan make:class`.
- Pass `--no-interaction` to all Artisan commands to ensure they work without user input. You should also pass the correct `--options` to ensure correct behavior.

### Model Creation

- When creating new models, create useful factories and seeders for them too. Ask the user if they need any other things, using `php artisan make:model --help` to check the available options.

## APIs & Eloquent Resources

- For APIs, default to using Eloquent API Resources and API versioning unless existing API routes do not, then you should follow existing application convention.

## URL Generation

- When generating links to other pages, prefer named routes and the `route()` function.

## Testing

- When creating models for tests, use the factories for the models. Check if the factory has custom states that can be used before manually setting up the model.
- Faker: Use methods such as `$this->faker->word()` or `fake()->randomDigit()`. Follow existing conventions whether to use `$this->faker` or `fake()`.
- When creating tests, make use of `php artisan make:test [options] {name}` to create a feature test, and pass `--unit` to create a unit test. Most tests should be feature tests.

=== livewire/core rules ===

# Livewire

- Livewire allows you to build dynamic, reactive interfaces in PHP without writing JavaScript.
- You can use Alpine.js for client-side interactions instead of JavaScript frameworks.
- Keep state server-side so the UI reflects it. Validate and authorize in actions as you would in HTTP requests.

=== pint/core rules ===

# Laravel Pint Code Formatter

- If you have modified any PHP files, you must run `vendor/bin/pint --dirty --format agent` before finalizing changes to ensure your code matches the project's expected style.
- Do not run `vendor/bin/pint --test --format agent`, simply run `vendor/bin/pint --format agent` to fix any formatting issues.

=== phpunit/core rules ===

# PHPUnit

- This project uses PHPUnit. Create tests with `php artisan make:test --phpunit {name}`.
- Do not include the test suite directory in `{name}`. Use `SomeFeatureTest`, not `Feature/SomeFeatureTest`.
- Read the `testing-best-practices` skill for guidance on coverage, naming, structure, dependency isolation, and review.

## Running Tests

- Run the narrowest set of tests that covers the change. Pass a file path or `--filter=testName` to `php artisan test --compact`.
- Rerun a test after each change to it.
- Run `vendor/bin/phpunit` to call the test runner directly. It accepts the same file path and `--filter=testName` arguments.

=== inertia-vue/core rules ===

# Inertia + Vue

Vue components must have a single root element.
- IMPORTANT: Activate `inertia-vue-development` when working with Inertia Vue client-side patterns.

</laravel-boost-guidelines>
