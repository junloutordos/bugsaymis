<!DOCTYPE html>
@php
    // Night mode on first paint, so a dark page never flashes white. resources/js/Utils/theme.mjs takes over from here.
    $appearance = $page['props']['appearance'] ?? null;
    $themed = ($appearance['available'] ?? false) && ! \App\Support\Appearance::excludes($page['component'] ?? '');
@endphp
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="{{ $themed && $appearance['mode'] === 'dark' ? 'dark' : '' }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">

        <title inertia>{{ config('app.name', 'Atlas') }}</title>

        <link rel="icon" type="image/png" href="/favicon.png?v=2">
        <link rel="apple-touch-icon" href="/apple-touch-icon.png?v=3">
        <meta name="theme-color" content="#0088F0">
        {{-- Installable desktop app (employees). Student portal pages get no manifest, nor do queue tickets,
             so "Add to Home Screen" reopens the ticket itself. --}}
        @unless(request()->is('student-portal', 'student-portal/*', 'requests/queue/*'))
            <link rel="manifest" href="/manifest.json">
        @endunless

        @if($themed && $appearance['mode'] === 'system')
            <script data-cfasync="false">if (matchMedia('(prefers-color-scheme: dark)').matches) document.documentElement.classList.add('dark')</script>
        @endif

        <!-- Fonts -->
        <link rel="preconnect" href="https://fonts.bunny.net">
        <link href="https://fonts.bunny.net/css?family=inter:400,500,600,700,800|poppins:600,700,800&display=swap" rel="stylesheet" />

        <!-- Scripts -->
        {{-- Guests get only the public route map (config/ziggy.php); signed-in users get all routes.
             data-cfasync=false: keep Cloudflare Rocket Loader away from the Ziggy script --}}
        {!! str_replace('<script ', '<script data-cfasync="false" ', app(\Tighten\Ziggy\BladeRouteGenerator::class)->generate(auth()->check() ? null : 'guest')) !!}
        @php
            $viteEntries = array_values(array_filter(['resources/js/app.js', \App\Support\PageViteEntry::for($page['component'] ?? null)]));
        @endphp
        @vite($viteEntries)
        @inertiaHead
    </head>
    <body class="font-sans antialiased">
        @inertia
    </body>
</html>
