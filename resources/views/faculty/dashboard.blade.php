<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full bg-[#070b14] text-slate-100 antialiased">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>TRILOCK &bull; Faculty Dashboard</title>

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@300;400;500;600;700;800&family=JetBrains+Mono:wght@400;500;600;700&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css">
    <script defer src="https://cdn.jsdelivr.net/npm/alpinejs@3.x.x/dist/cdn.min.js"></script>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="min-h-full bg-[#070b14] text-slate-100 font-sans"
      x-data="facultyDoor(@js($doorStatus), @js($doorLive))">

    <div class="fixed top-0 left-1/4 w-150 h-75 bg-cyan-600/10 rounded-full blur-[140px] pointer-events-none -z-10"></div>
    <div class="fixed bottom-0 right-1/4 w-150 h-75 bg-blue-600/10 rounded-full blur-[140px] pointer-events-none -z-10"></div>

    <!-- Top bar -->
    <header class="px-6 h-20 bg-[#090e1c]/80 border-b border-slate-800/80 flex items-center justify-between sticky top-0 z-30 backdrop-blur-xl">
        <div class="flex items-center gap-3">
            <div class="w-10 h-10 rounded-xl bg-linear-to-tr from-cyan-500 via-teal-500 to-blue-600 p-[1.5px]">
                <div class="w-full h-full bg-[#0a1020] rounded-[10px] flex items-center justify-center text-cyan-400">
                    <i class="fa-solid fa-shield-halved"></i>
                </div>
            </div>
            <div>
                <h1 class="text-lg font-bold text-white tracking-tight">TRILOCK Faculty</h1>
                <p class="text-xs text-slate-400 hidden sm:block">Computer Laboratory Door Access</p>
            </div>
        </div>

        <div class="flex items-center gap-3">
            <div class="text-right hidden sm:block">
                <p class="text-xs font-bold text-white">{{ Auth::user()->full_name }}</p>
                <p class="text-[11px] text-slate-400 font-mono">Faculty &bull; {{ Auth::user()->employee_student_id }}</p>
            </div>
            <form method="POST" action="{{ route('logout') }}">
                @csrf
                <button type="submit" title="Sign Out" class="p-2.5 rounded-xl bg-slate-900/80 border border-slate-800 text-slate-400 hover:text-rose-400 hover:border-rose-500/40 transition cursor-pointer">
                    <i class="fa-solid fa-power-off text-sm"></i>
                </button>
            </form>
        </div>
    </header>

    <main class="max-w-5xl mx-auto p-6 space-y-6">

        {{-- Flash messages --}}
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

        <!-- Door status + manual unlock -->
        <section class="p-6 sm:p-8 rounded-3xl glass-card border border-slate-800/80 shadow-2xl relative overflow-hidden">
            <div class="absolute top-0 right-0 w-40 h-40 bg-cyan-500/10 rounded-full blur-2xl pointer-events-none"></div>

            <div class="flex items-center justify-between border-b border-slate-800/80 pb-3.5">
                <span class="text-[11px] font-bold text-slate-400 uppercase tracking-wider flex items-center gap-2">
                    <i class="fa-solid fa-door-closed text-cyan-400"></i> Door Status
                </span>
                <span class="text-xs font-mono text-slate-500" x-text="lastRefreshed ? ('Updated ' + lastRefreshed) : ''"></span>
            </div>

            <div class="my-8 text-center">
                <div class="w-24 h-24 rounded-3xl mx-auto flex items-center justify-center text-4xl mb-4 border transition duration-500"
                     :class="view().tile">
                    <i class="fa-solid" :class="view().icon"></i>
                </div>
                <h2 class="text-2xl font-black text-white tracking-tight uppercase" x-text="view().label"></h2>
                <p class="text-xs text-slate-400 mt-1">The door relocks automatically once it has been opened and closed again.</p>
            </div>

            <div class="pt-5 border-t border-slate-800/80 flex flex-col items-center gap-3">
                @if($mainControllers->isEmpty())
                    <p class="text-xs text-amber-400 font-mono text-center">
                        <i class="fa-solid fa-triangle-exclamation mr-1"></i>
                        No door controller is registered yet. Contact an administrator.
                    </p>
                @else
                    <form method="POST" action="{{ route('faculty.unlock') }}" class="flex flex-wrap items-center justify-center gap-3"
                          @submit="if (!confirm('Unlock the door now?')) $event.preventDefault(); else submitting = true">
                        @csrf

                        @if($mainControllers->count() > 1)
                            <select name="device_id" required class="glass-input rounded-xl px-3.5 py-3 text-sm text-white">
                                @foreach($mainControllers as $device)
                                    <option value="{{ $device->id }}">{{ $device->device_name }}</option>
                                @endforeach
                            </select>
                        @else
                            <input type="hidden" name="device_id" value="{{ $mainControllers->first()->id }}">
                        @endif

                        <button type="submit" :disabled="submitting"
                                class="px-8 py-3.5 bg-linear-to-r from-emerald-500 to-teal-500 hover:from-emerald-400 hover:to-teal-400 disabled:opacity-60 text-white font-bold text-sm rounded-xl shadow-lg shadow-emerald-500/20 transition transform active:scale-95 flex items-center gap-2 cursor-pointer">
                            <i class="fa-solid" :class="submitting ? 'fa-spinner fa-spin' : 'fa-key'"></i>
                            <span x-text="submitting ? 'Sending…' : 'Unlock Door'">Unlock Door</span>
                        </button>
                    </form>
                    <p x-show="!live" x-cloak class="text-xs text-amber-400 font-mono text-center">
                        The door controller is offline. Your unlock will be delivered when it reconnects.
                    </p>
                @endif
            </div>
        </section>

        <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
            <!-- Door controllers -->
            <section class="p-6 rounded-3xl glass-card border border-slate-800/80 shadow-xl">
                <h3 class="text-[11px] font-bold text-slate-400 uppercase tracking-wider flex items-center gap-2 mb-4">
                    <i class="fa-solid fa-microchip text-teal-400"></i> Door Controllers
                </h3>
                <ul class="space-y-2">
                    <template x-for="d in devices" :key="d.id">
                        <li class="flex items-center justify-between text-sm">
                            <span class="text-slate-200" x-text="d.name"></span>
                            <span class="flex items-center gap-1.5 text-[11px] font-mono font-bold uppercase"
                                  :class="d.status === 'online' ? 'text-emerald-300' : 'text-amber-300'">
                                <span class="w-2 h-2 rounded-full" :class="d.status === 'online' ? 'bg-emerald-400' : 'bg-amber-400'"></span>
                                <span x-text="d.status"></span>
                            </span>
                        </li>
                    </template>
                    <li x-show="devices.length === 0" class="text-xs text-slate-500">None registered.</li>
                </ul>
            </section>

            <!-- My recent unlocks -->
            <section class="md:col-span-2 p-6 rounded-3xl glass-card border border-slate-800/80 shadow-xl">
                <h3 class="text-[11px] font-bold text-slate-400 uppercase tracking-wider flex items-center gap-2 mb-4">
                    <i class="fa-solid fa-clock-rotate-left text-teal-400"></i> My Recent Manual Unlocks
                </h3>
                <div class="overflow-x-auto">
                    <table class="w-full text-left text-sm">
                        <thead>
                            <tr class="text-slate-400 text-[11px] font-extrabold uppercase tracking-wider border-b border-slate-800/80">
                                <th class="py-2.5 px-2">Date</th>
                                <th class="py-2.5 px-2">Time</th>
                                <th class="py-2.5 px-2">Door</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-800/50">
                            @forelse($myUnlocks as $log)
                                <tr>
                                    <td class="py-2.5 px-2 font-mono text-xs text-slate-300">{{ $log->created_at?->format('Y-m-d') }}</td>
                                    <td class="py-2.5 px-2 font-mono text-xs text-slate-300">{{ $log->created_at?->format('H:i:s') }}</td>
                                    <td class="py-2.5 px-2 text-xs text-slate-300">{{ $log->device?->device_name ?? '—' }}</td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="3" class="py-6 text-center text-xs text-slate-500">You haven't unlocked the door from here yet.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <p class="mt-3 text-[11px] text-slate-500">Every manual unlock is recorded in the access log under your name.</p>
            </section>
        </div>
    </main>

<script>
function facultyDoor(initialStatus, initialLive) {
    return {
        status: initialStatus,
        live: initialLive,
        devices: @js($mainControllers->map(fn ($d) => ['id' => $d->id, 'name' => $d->device_name, 'status' => $d->isOnline() ? 'online' : 'offline'])->values()),
        lastRefreshed: null,
        submitting: false,

        init() {
            this.poll();
            setInterval(() => this.poll(), 10000);
        },

        poll() {
            fetch(@js(route('faculty.status')), { headers: { Accept: 'application/json' } })
                .then(r => r.ok ? r.json() : Promise.reject(r.status))
                .then(data => {
                    this.status = data.door_status;
                    this.live = data.door_live;
                    this.devices = data.devices;
                    this.lastRefreshed = new Date().toLocaleTimeString([], { hour: '2-digit', minute: '2-digit', second: '2-digit' });
                })
                .catch(() => { /* keep last known state on a transient network drop */ });
        },

        view() {
            const label = this.status.replace(/_/g, ' ').toUpperCase();
            if (!this.live) {
                return { icon: 'fa-plug-circle-xmark', label: 'Controller offline · last: ' + label, tile: 'bg-slate-800/60 text-slate-400 border-slate-700' };
            }
            switch (this.status) {
                case 'left_open': return { icon: 'fa-triangle-exclamation', label, tile: 'bg-rose-500/15 text-rose-400 border-rose-500/40' };
                case 'opened':    return { icon: 'fa-door-open', label, tile: 'bg-amber-500/15 text-amber-400 border-amber-500/40' };
                case 'unlocked':  return { icon: 'fa-lock-open', label, tile: 'bg-emerald-500/15 text-emerald-400 border-emerald-500/40' };
                default:          return { icon: 'fa-lock', label, tile: 'bg-cyan-500/10 text-cyan-400 border-cyan-500/30' };
            }
        },
    };
}
</script>
</body>
</html>
