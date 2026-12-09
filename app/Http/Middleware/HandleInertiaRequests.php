<?php

namespace App\Http\Middleware;

use App\Domains\ClubAccounting\Enums\LodgeOffice;
use App\Domains\ClubAccounting\Models\Member;
use App\Enums\ClubMemberStatus;
use App\Enums\ClubRole;
use App\Models\Club;
use App\Models\ContactMessage;
use App\Models\LodgeClaim;
use App\Models\LodgeCorrection;
use App\Services\Halls\HallClubs;
use App\Support\Currencies;
use App\Support\NativeApp;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        // The route table and the stylesheet in the page depend on who is looking and where, so signing in or out, or
        // moving between a lodge's website and the app, forces a full page load.
        return parent::version($request).'|'.(self::routeGroup($request->user(), $request) ?? 'all').'|'.(self::isClubWebsite($request) ? 'site' : 'app');
    }

    /**
     * A page of a lodge's public website (its pages, news and events, also on its own domain and in static versions).
     * These load the website's own stylesheet (resources/css/site.css), and a visitor gets the small `site` route table.
     */
    public static function isClubWebsite(Request $request): bool
    {
        return $request->routeIs('public.site', 'public.site.*', 'public.event', 'public.event.*');
    }

    /**
     * Which of the Ziggy route groups in config/ziggy.php this person's pages carry; null means every route.
     */
    public static function routeGroup(?Authenticatable $user, ?Request $request = null): ?string
    {
        return match (true) {
            $user === null => $request && self::isClubWebsite($request) ? 'site' : 'guest',
            (bool) ($user->is_super_admin ?? false) => null,
            default => once(fn () => self::isStaffAnywhere($user) ? 'staff' : 'member'),
        };
    }

    /** A staff role in any active club, or an office in one: their member pages link into the club admin. */
    private static function isStaffAnywhere(Authenticatable $user): bool
    {
        $id = $user->getAuthIdentifier();

        return DB::table('club_user')->where('user_id', $id)->where('status', ClubMemberStatus::Active->value)
            ->whereNotIn('role', [ClubRole::Member->value, ClubRole::Visitor->value])->exists()
            || Member::where('user_id', $id)->active()->where('current_office', '!=', LodgeOffice::Member->value)->exists();
    }

    /**
     * On a lodge's own domain the page is answered by its /site/{club} route; the browser keeps the address it asked for.
     * A static website that lives in a folder keeps the folder in front of it.
     */
    public function urlResolver()
    {
        return fn (Request $request) => $request->attributes->has('club_domain_uri')
            ? ($request->attributes->get('static_site')['base'] ?? '').$request->attributes->get('club_domain_uri')
            : Str::start(Str::after($request->fullUrl(), $request->getSchemeAndHttpHost()), '/');
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        $user = $request->user();

        return [
            ...parent::share($request),
            'currency' => fn () => $this->currencyFor($request),
            // Whether the club named in the URL is a hall, so the admin menu is the hall's for anyone viewing it (superadmins too).
            'clubIsHall' => fn () => (bool) $this->urlClub($request)?->isHall(),
            // Whether it is any group (hall, province group or section): a club with no members of its own.
            'clubIsGroup' => fn () => (bool) $this->urlClub($request)?->isGroup(),
            'clubIsProvinceGroup' => fn () => (bool) $this->urlClub($request)?->isProvinceGroup(),
            'clubIsProvinceSection' => fn () => (bool) $this->urlClub($request)?->isProvinceSection(),
            // The lodge site's links drop their /site/{club} prefix when it is served on the lodge's own domain.
            'onClubDomain' => $request->attributes->has('club_domain_uri'),
            // Set while a page is rendered for the club's static website (App\Services\StaticSite\StaticSiteBuilder).
            'staticSite' => $request->attributes->get('static_site'),
            // The Android app crashes asking for push without Firebase, which is only set up alongside the server's FCM key.
            'androidPush' => NativeApp::isApp($request) && filled(config('services.fcm.credentials_path')),
            // The public half of the website's notification keys, for a browser turning notifications on (Support/webPush.js).
            'webPushKey' => $user && ! NativeApp::isApp($request) ? (config('services.webpush.public_key') ?: null) : null,
            'auth' => [
                'user' => $user ? [
                    'id' => $user->id,
                    'name' => $user->name,
                    'email' => $user->email,
                    'is_super_admin' => (bool) $user->is_super_admin,
                    'avatar_url' => $user->avatar_url ? (str_starts_with($user->avatar_url, 'http') ? $user->avatar_url : asset('storage/'.$user->avatar_url)) : null,
                ] : null,
                'clubs' => $user ? $user->clubs()->with('clubType')->orderBy('clubs.id')->get()->map(fn ($c) => [
                    'id' => $c->id,
                    'name' => $c->name,
                    'slug' => $c->slug,
                    'colour' => $c->colourKey(),
                    // For the lodge header (MembersLayout): "No. 1418 · Craft Lodge".
                    'number' => $c->lodge_number,
                    'type_name' => $c->clubType?->name,
                    'is_hall' => $c->isHall(),
                    'is_group' => $c->isGroup(),
                    // A group has no member area: switching to it opens its admin where this person starts.
                    'landing_url' => $c->isGroup() ? HallClubs::landingUrlFromPivot($c, $user) : null,
                    'role' => $c->pivot->role ?? 'member',
                    'member_number' => $c->pivot->member_number ?? '',
                    'status' => $c->pivot->status ?? 'active',
                ]) : [],
            ],
            // The bell in the header; named apart from the notifications page's own list.
            'bell' => $user ? fn () => [
                'unread' => $user->unreadNotifications()->count(),
                'recent' => $user->notifications()->latest()->limit(6)->get()->map(fn ($n) => [
                    'id' => $n->id,
                    'read' => $n->read_at !== null,
                    'at' => $n->created_at->toIso8601String(),
                    ...$n->data,
                ])->all(),
            ] : null,
            // The superadmin menu shows how many lodge claims and suggested fixes are waiting for a decision.
            'pendingLodgeClaims' => fn () => $user?->is_super_admin ? LodgeClaim::open()->count() : 0,
            'newContactMessages' => fn () => $user?->is_super_admin ? ContactMessage::whereNull('handled_at')->count() : 0,
            'pendingLodgeCorrections' => fn () => $user?->is_super_admin ? LodgeCorrection::open()->count() : 0,
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'info' => fn () => $request->session()->get('info'),
                'error' => fn () => $request->session()->get('error'),
            ],
        ];
    }

    /**
     * The currency of the club named in the URL, so every page shows amounts in it.
     * Pages that span several clubs get the default; they format amounts per club on the server.
     *
     * @return array{code: string, name: string, symbol: string}
     */
    private function currencyFor(Request $request): array
    {
        return Currencies::describe($this->urlClub($request)?->currencyCode() ?? Currencies::DEFAULT);
    }

    /**
     * The club named in the URL, loaded once per request (shared with Controller::findClub's cache).
     */
    private function urlClub(Request $request): ?Club
    {
        $slug = $request->route('clubSlug') ?? $request->route('slug');

        if (! is_string($slug) || $slug === '') {
            return null;
        }

        return $request->attributes->get("club:{$slug}")
            ?? tap(Club::where('slug', $slug)->first(), fn (?Club $club) => $club && $request->attributes->set("club:{$slug}", $club));
    }
}
