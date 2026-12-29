<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full scroll-smooth bg-[#090c21] text-slate-100 antialiased">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>TRILOCK &bull; @yield('title', 'Faculty')</title>
    @include('partials.favicon')

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-full bg-[#090c21] text-slate-100 font-sans" @yield('body_attrs')>

    <div class="fixed top-0 left-1/4 w-150 h-75 bg-cyan-600/10 rounded-full blur-[140px] pointer-events-none -z-10"></div>
    <div class="fixed bottom-0 right-1/4 w-150 h-75 bg-blue-600/10 rounded-full blur-[140px] pointer-events-none -z-10"></div>

    @php
        $dashboard = route('faculty.dashboard');
        $nav = [
            ['Dashboard', 'fa-door-closed', $dashboard, request()->routeIs('faculty.dashboard')],
            ['Unlocks', 'fa-clock-rotate-left', $dashboard . '#unlocks', false],
            ['Enrollment', 'fa-id-badge', $dashboard . '#enrollment', false],
            ['Camera', 'fa-camera', $dashboard . '#camera', false],
            ['My Account', 'fa-user-gear', route('faculty.account'), request()->routeIs('faculty.account')],
        ];
    @endphp
    <header x-data="{ menu: false }" @keydown.escape.window="menu = false" @click.outside="menu = false"
            class="bg-[#0c0f26]/95 border-b border-slate-800/80 sticky top-0 z-30 backdrop-blur-xl">
        <div class="px-6 h-20 flex items-center justify-between gap-4">
            <a href="{{ $dashboard }}" class="flex items-center gap-3 shrink-0">
                <img src="{{ asset('logo.svg') }}" alt="" class="w-10 h-10 rounded-xl">
                <div>
                    <h1 class="text-lg font-bold text-white tracking-tight">TRILOCK Faculty</h1>
                    <p class="text-xs text-slate-400 hidden sm:block">Computer Laboratory Door Access</p>
                </div>
            </a>

            <nav aria-label="Main" class="hidden lg:flex items-center gap-1">
                @foreach($nav as [$name, $icon, $url, $active])
                    <a href="{{ $url }}" @if($active) aria-current="page" @endif
                       class="px-3 py-2 rounded-xl text-xs font-semibold transition {{ $active ? 'bg-cyan-500/15 text-cyan-200' : 'text-slate-400 hover:text-white hover:bg-slate-900' }}">
                        <i class="fa-solid {{ $icon }} mr-1"></i> {{ $name }}
                    </a>
                @endforeach
            </nav>

            <div class="flex items-center gap-3">
                <div class="text-right hidden sm:block lg:hidden xl:block">
                    <p class="text-xs font-bold text-white">{{ Auth::user()->full_name }}</p>
                    <p class="text-[11px] text-slate-400 font-mono">Faculty &bull; {{ Auth::user()->employee_student_id }}</p>
                </div>
                <form method="POST" action="{{ route('logout') }}" class="hidden lg:block">
                    @csrf
                    <button type="submit" title="Sign Out" aria-label="Sign Out" class="p-2.5 rounded-xl bg-slate-900/80 border border-slate-800 text-slate-400 hover:text-rose-400 hover:border-rose-500/40 transition cursor-pointer">
                        <i class="fa-solid fa-power-off text-sm"></i>
                    </button>
                </form>
                <button type="button" @click="menu = !menu" :aria-expanded="menu.toString()" aria-controls="faculty-menu" aria-label="Menu"
                        class="lg:hidden w-11 h-11 rounded-xl bg-slate-900 border border-slate-800 text-slate-300 hover:text-white transition cursor-pointer">
                    <i class="fa-solid" :class="menu ? 'fa-xmark' : 'fa-bars'"></i>
                </button>
            </div>
        </div>

        {{-- Burger menu (phones and tablets) --}}
        <nav id="faculty-menu" aria-label="Menu" x-show="menu" x-cloak x-transition.opacity
             class="lg:hidden absolute inset-x-0 top-full bg-[#0c0f26] border-b border-slate-800 shadow-2xl p-4 space-y-1">
            <p class="sm:hidden px-4 pb-2 text-xs text-slate-400">{{ Auth::user()->full_name }} &bull; {{ Auth::user()->employee_student_id }}</p>
            @foreach($nav as [$name, $icon, $url, $active])
                <a href="{{ $url }}" @click="menu = false" @if($active) aria-current="page" @endif
                   class="flex items-center gap-3 px-4 py-3 rounded-xl text-sm font-semibold transition {{ $active ? 'bg-cyan-500/15 text-cyan-200' : 'text-slate-300 hover:text-white hover:bg-slate-900' }}">
                    <i class="fa-solid {{ $icon }} w-5 text-center"></i> {{ $name }}
                </a>
            @endforeach
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" class="w-full flex items-center gap-3 px-4 py-3 rounded-xl text-sm font-semibold text-rose-300 hover:bg-rose-500/10 transition cursor-pointer">
                    <i class="fa-solid fa-power-off w-5 text-center"></i> Sign Out
                </button>
            </form>
        </nav>
    </header>

    <main class="max-w-5xl mx-auto p-6 space-y-6">
        @php
            $flashes = [
                'success' => ['box' => 'bg-emerald-950/60 border-emerald-500/40 text-emerald-200', 'icon' => 'fa-circle-check text-emerald-400'],
                'warning' => ['box' => 'bg-amber-950/60 border-amber-500/40 text-amber-200', 'icon' => 'fa-triangle-exclamation text-amber-400'],
                'error'   => ['box' => 'bg-rose-950/60 border-rose-500/40 text-rose-200', 'icon' => 'fa-circle-xmark text-rose-400'],
            ];
        @endphp
        @foreach ($flashes as $key => $style)
            @if(session($key))
                <div class="p-4 rounded-2xl border text-sm flex gap-3 {{ $style['box'] }}">
                    <i class="fa-solid mt-0.5 {{ $style['icon'] }}"></i>
                    <span>{{ session($key) }}</span>
                </div>
            @endif
        @endforeach
        @if($errors->any())
            <div class="p-4 rounded-2xl bg-rose-950/60 border border-rose-500/40 text-rose-200 text-sm">
                @foreach($errors->all() as $error)
                    <p>{{ $error }}</p>
                @endforeach
            </div>
        @endif

        @yield('content')
    </main>

    @stack('scripts')
</body>
</html>
