<!DOCTYPE html>
<html lang="en" class="h-full bg-[#090c21] text-slate-100 antialiased">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>TRILOCK &bull; @yield('title')</title>
    @include('partials.favicon')
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    <style>
        .legal h2 { font-size: 1.05rem; font-weight: 700; color: #fff; margin: 2rem 0 .6rem; }
        .legal h3 { font-size: .9rem; font-weight: 700; color: #e9edf5; margin: 1.2rem 0 .4rem; }
        .legal p, .legal li { font-size: .875rem; line-height: 1.7; color: #b9c2d9; }
        .legal p { margin: .5rem 0; }
        .legal ul { list-style: disc; padding-left: 1.25rem; margin: .5rem 0; }
        .legal li { margin: .25rem 0; }
        .legal strong { color: #e9edf5; }
        .legal a { color: #48a4ff; text-decoration: underline; }
        .legal .placeholder { color: #fd6e55; font-weight: 600; }
    </style>
</head>
<body class="min-h-full font-sans bg-[#090c21]">
    @php
        $org = config('trilock.organization');
        $contact = config('trilock.privacy_contact');
    @endphp

    <header class="border-b border-slate-800/80 bg-[#0c0f26]/80">
        <div class="max-w-3xl mx-auto px-6 h-16 flex items-center justify-between">
            <a href="{{ route('login') }}" class="flex items-center gap-3">
                <img src="{{ asset('logo.svg') }}" alt="" class="w-9 h-9 rounded-xl">
                <span class="font-extrabold tracking-wider text-white">TRI<span class="text-cyan-400">LOCK</span></span>
            </a>
            <nav class="flex gap-4 text-xs font-semibold">
                <a href="{{ route('legal.privacy') }}" class="{{ request()->routeIs('legal.privacy') ? 'text-cyan-300' : 'text-slate-400 hover:text-slate-200' }}">Privacy Policy</a>
                <a href="{{ route('legal.terms') }}" class="{{ request()->routeIs('legal.terms') ? 'text-cyan-300' : 'text-slate-400 hover:text-slate-200' }}">Terms &amp; Conditions</a>
            </nav>
        </div>
    </header>

    <main class="max-w-3xl mx-auto px-6 py-10">
        <h1 class="text-2xl sm:text-3xl font-extrabold text-white tracking-tight">@yield('title')</h1>
        <p class="mt-2 text-xs text-slate-500 font-mono">
            Last updated {{ \Illuminate\Support\Carbon::parse(config('trilock.legal_updated'))->format('F j, Y') }}
        </p>

        <article class="legal mt-6 p-6 sm:p-8 rounded-3xl glass-card border border-slate-800/80">
            @yield('content')
        </article>

        <p class="mt-8 text-center text-xs">
            <a href="{{ route('login') }}" class="text-slate-400 hover:text-cyan-400"><i class="fa-solid fa-arrow-left text-[10px] mr-1"></i> Back to sign in</a>
        </p>
    </main>
</body>
</html>
