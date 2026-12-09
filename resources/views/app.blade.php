<!DOCTYPE html>
{{-- The app's own pages paint their background before Vue mounts, so a full page load shows the page colour, not white. Club
     websites (Public/*) keep the browser default: their theme sets the background. --}}
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['bg-slate-100 dark:bg-slate-950' => ! str_starts_with($page['component'] ?? '', 'Public/'), 'cm-admin-shell' => str_starts_with($page['component'] ?? '', 'Admin/')])>
    <head>
        <meta charset="utf-8">
        {{-- In the app, iOS would zoom the page into any text box with small text and leave it zoomed; pinching still zooms on iPhones. --}}
        <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover{{ \App\Support\NativeApp::isApp(request()) ? ', maximum-scale=1' : '' }}">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        @isset($seo)
            {{-- A club's public page: what search engines and link previews read (see App\Support\SiteSeo). --}}
            <title>{{ $seo['title'] }}</title>
            @if ($seo['description'] !== '')
                <meta name="description" content="{{ $seo['description'] }}">
            @endif
            @if ($seo['robots'])
                <meta name="robots" content="{{ $seo['robots'] }}">
            @else
                <link rel="canonical" href="{{ $seo['canonical'] }}">
            @endif
            @if ($seo['icon'])
                <link rel="icon" href="{{ $seo['icon'] }}">
                <link rel="apple-touch-icon" href="{{ $seo['icon'] }}">
            @endif
            <meta property="og:type" content="website">
            <meta property="og:site_name" content="{{ $seo['site_name'] }}">
            <meta property="og:title" content="{{ $seo['title'] }}">
            @if ($seo['description'] !== '')
                <meta property="og:description" content="{{ $seo['description'] }}">
            @endif
            <meta property="og:url" content="{{ $seo['canonical'] }}">
            @if ($seo['image'])
                <meta property="og:image" content="{{ $seo['image'] }}">
            @endif
            <meta name="twitter:card" content="{{ $seo['image'] ? 'summary_large_image' : 'summary' }}">
            <meta name="twitter:title" content="{{ $seo['title'] }}">
            @if ($seo['description'] !== '')
                <meta name="twitter:description" content="{{ $seo['description'] }}">
            @endif
            @if ($seo['image'])
                <meta name="twitter:image" content="{{ $seo['image'] }}">
            @endif
            @include('partials.web-app-detect')
            @if ($seo['json_ld'] !== '')
                <script type="application/ld+json">{!! $seo['json_ld'] !!}</script>
            @endif
        @else
            <title>{{ config('app.name', 'Laravel') }}</title>
            @include('partials.web-app-head')
        @endisset
        <script>
            (function () {
                try {
                    var stored = localStorage.getItem('superadmin-theme');
                    var dark = stored ? stored === 'dark' : window.matchMedia('(prefers-color-scheme: dark)').matches;
                    document.documentElement.classList.toggle('dark', dark);
                } catch (e) {}
            })();
        </script>
        {!! \App\Support\ZiggyScript::render(\App\Http\Middleware\HandleInertiaRequests::routeGroup(auth()->user(), request())) !!}
        {{-- A lodge's website has a stylesheet of its own, made only from the classes its pages use, and its theme picks
             its fonts. --}}
        @php($clubWebsite = \App\Http\Middleware\HandleInertiaRequests::isClubWebsite(request()) && str_starts_with($page['component'] ?? '', 'Public/'))
        {{-- The app's text font starts downloading with the page, so text doesn't redraw once it arrives. --}}
        @unless (app(\Illuminate\Foundation\Vite::class)->isRunningHot() || $clubWebsite)
            <link rel="preload" href="{{ \Illuminate\Support\Facades\Vite::asset('public/fonts/inter-latin.woff2') }}" as="font" type="font/woff2" crossorigin>
        @endunless
        @vite([$clubWebsite ? 'resources/css/site.css' : 'resources/css/app.css', 'resources/js/app.js'])
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
    </body>
</html>
