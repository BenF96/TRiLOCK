<!DOCTYPE html>
<html lang="en" class="h-full bg-[#090c21] text-slate-100 antialiased selection:bg-cyan-500 selection:text-white">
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
</head>
<body class="h-full font-sans antialiased bg-[#090c21] text-slate-100 flex items-center justify-center p-4 relative overflow-hidden">

    <div class="absolute -top-32 -left-32 w-96 h-96 bg-cyan-500/15 rounded-full blur-[120px] pointer-events-none"></div>
    <div class="absolute -bottom-32 -right-32 w-96 h-96 bg-blue-600/15 rounded-full blur-[120px] pointer-events-none"></div>

    <div class="w-full max-w-md p-8 sm:p-10 rounded-3xl bg-[#0f142c]/80 border border-slate-800/90 backdrop-blur-2xl shadow-2xl relative z-10">

        <div class="text-center mb-8">
            <div class="relative w-16 h-16 rounded-2xl bg-linear-to-tr from-cyan-500 via-teal-500 to-blue-600 p-[1.5px] shadow-xl shadow-cyan-500/30 mx-auto mb-5">
                <div class="w-full h-full bg-[#0f142c] rounded-[14px] flex items-center justify-center text-cyan-400">
                    <i class="fa-solid @yield('icon', 'fa-key') text-2xl"></i>
                </div>
            </div>
            <h1 class="text-2xl font-extrabold text-white tracking-tight mb-1">@yield('heading')</h1>
            <p class="text-xs text-slate-400">@yield('subheading')</p>
        </div>

        @if(session('status'))
            <div class="mb-6 p-4 rounded-2xl bg-emerald-950/70 border border-emerald-500/40 text-emerald-200 text-xs flex gap-2">
                <i class="fa-solid fa-circle-check mt-0.5 text-emerald-400"></i>
                <span>{{ session('status') }}</span>
            </div>
        @endif

        @if($errors->any())
            <div class="mb-6 p-4 rounded-2xl bg-rose-950/80 border border-rose-500/40 text-rose-300 text-sm">
                <ul class="list-disc list-inside space-y-1 text-xs text-rose-200">
                    @foreach($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        @yield('content')

        <div class="mt-8 pt-6 border-t border-slate-800/80 text-center text-xs">
            <a href="{{ route('login') }}" class="text-slate-400 hover:text-cyan-400 transition">
                <i class="fa-solid fa-arrow-left text-[10px] mr-1"></i> Back to sign in
            </a>
            @unless(View::hasSection('hide_legal'))
            <p class="mt-3 text-[11px] text-slate-500">
                <a href="{{ route('legal.privacy') }}" class="hover:text-cyan-400">Privacy Policy</a>
                <span class="mx-1.5">&bull;</span>
                <a href="{{ route('legal.terms') }}" class="hover:text-cyan-400">Terms &amp; Conditions</a>
            </p>
            @endunless
        </div>
    </div>

</body>
</html>
