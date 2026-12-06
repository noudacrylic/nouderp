<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover, maximum-scale=1.0, user-scalable=no">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#1e3a8a">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">
    <meta name="apple-mobile-web-app-title" content="NOUD Mitra">
    <link rel="manifest" href="{{ asset('mitra.webmanifest') }}">
    <title>@yield('title', 'NOUD Mitra')</title>
    @include('layouts.partials._favicon')
    <link rel="apple-touch-icon" sizes="180x180" href="{{ asset('icons/icon-180.png') }}">
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        :root { --nav-h: 64px; }
        body {
            font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Oxygen, Ubuntu, sans-serif;
            background: #f1f5f9;
            min-height: 100vh;
            -webkit-tap-highlight-color: transparent;
        }
        .app-main { padding-bottom: calc(var(--nav-h) + env(safe-area-inset-bottom, 0px) + 12px); }
        .bottom-nav { padding-bottom: env(safe-area-inset-bottom, 0px); }
        [x-cloak] { display: none !important; }
    </style>
</head>
<body class="text-slate-800">

    @include('layouts.partials._flash')

    <div class="max-w-md mx-auto min-h-screen bg-slate-50 shadow-sm relative">
        <header class="bg-gradient-to-br from-[#1e40af] via-[#1e3a8a] to-[#172554] text-white px-5 pt-6 pb-5 rounded-b-3xl shadow-lg">
            <div class="flex items-start justify-between gap-3">
                <div class="min-w-0">
                    <p class="text-[11px] uppercase tracking-wider text-blue-200">NOUD Mitra · {{ $mitra->nama_toko }}</p>
                    <h1 class="text-xl font-bold mt-0.5">@yield('judul')</h1>
                    @hasSection('sub')<p class="text-xs text-blue-100 mt-1">@yield('sub')</p>@endif
                </div>
                <form method="POST" action="{{ route('logout') }}" onsubmit="return confirm('Keluar dari aplikasi mitra?')">
                    @csrf
                    <button class="text-[11px] bg-white/15 hover:bg-white/25 rounded-full px-3 py-1">Keluar</button>
                </form>
            </div>
            @yield('header')
        </header>

        <main class="app-main px-4 -mt-3">
            @yield('content')
        </main>

        @include('mitra.partials._nav')
    </div>

    @stack('scripts')
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>
    <script>
        if ('serviceWorker' in navigator) {
            window.addEventListener('load', function () {
                navigator.serviceWorker.register('{{ url('/mitra/sw.js') }}', { scope: '/mitra/' }).catch(function () {});
            });
        }
    </script>
</body>
</html>
