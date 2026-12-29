@extends('layouts.faculty')

@section('title', 'Faculty Dashboard')

@section('content')
<div x-data="facultyDoor(@js($devices), @js($lastUnlock))"
     class="space-y-6">

    <div x-show="sessionExpired" x-cloak class="p-4 rounded-2xl border text-sm bg-amber-950/60 border-amber-500/40 text-amber-200">
        <i class="fa-solid fa-triangle-exclamation mr-1"></i>
        Your session has ended. <a href="{{ route('login') }}" class="underline font-semibold">Sign in again</a> to see the live door status.
    </div>

    <!-- Door status + manual unlock -->
    <section class="p-6 sm:p-8 rounded-3xl glass-card border border-slate-800/80 shadow-2xl relative overflow-hidden">
        <div class="absolute top-0 right-0 w-40 h-40 bg-cyan-500/10 rounded-full blur-2xl pointer-events-none"></div>

        <div class="flex items-center justify-between border-b border-slate-800/80 pb-3.5">
            <span class="text-[11px] font-bold text-slate-400 uppercase tracking-wider flex items-center gap-2">
                <i class="fa-solid fa-door-closed text-cyan-400"></i>
                Door Status<span x-show="selected()" x-text="' · ' + (selected()?.name ?? '')"></span>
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

        {{-- Outcome of this faculty member's latest unlock, live --}}
        <div x-show="lastUnlock" x-cloak class="mb-5 text-center text-xs font-mono"
             :class="{'pending':'text-amber-300','unlocked':'text-emerald-300','not_delivered':'text-rose-300'}[lastUnlock?.state] || 'text-slate-400'">
            <i class="fa-solid mr-1" :class="{'pending':'fa-spinner fa-spin','unlocked':'fa-circle-check','not_delivered':'fa-circle-xmark'}[lastUnlock?.state] || 'fa-circle-info'"></i>
            Your last unlock from this page<span x-text="lastUnlock?.door ? ' (' + lastUnlock.door + ')' : ''"></span>
            at <span x-text="lastUnlock?.at"></span>: <span class="font-bold" x-text="lastUnlock?.label"></span>
            <span x-show="lastUnlock?.state === 'not_delivered'"> - the lock didn't receive it.</span>
        </div>

        <div class="pt-5 border-t border-slate-800/80 flex flex-col items-center gap-3">
            @if($mainControllers->isEmpty())
                <p class="text-xs text-amber-400 font-mono text-center">
                    <i class="fa-solid fa-triangle-exclamation mr-1"></i>
                    No door controller is registered yet. Contact an administrator.
                </p>
            @else
                <form method="POST" action="{{ route('faculty.unlock') }}" class="flex flex-wrap items-center justify-center gap-3"
                      @submit.prevent="unlock($event.target)">
                    @csrf

                    @if($mainControllers->count() > 1)
                        <select name="device_id" required x-model.number="selectedId" class="glass-input rounded-xl px-3.5 py-3 text-sm text-white">
                            @foreach($mainControllers as $device)
                                <option value="{{ $device->id }}">{{ $device->device_name }}</option>
                            @endforeach
                        </select>
                    @else
                        <input type="hidden" name="device_id" value="{{ $mainControllers->first()->id }}">
                    @endif

                    <button type="submit" :disabled="submitting || waiting() || !selectedOnline()"
                            class="px-8 py-3.5 bg-linear-to-r from-emerald-500 to-teal-500 hover:from-emerald-400 hover:to-teal-400 disabled:opacity-50 disabled:cursor-not-allowed text-white font-bold text-sm rounded-xl shadow-lg shadow-emerald-500/20 transition transform active:scale-95 flex items-center gap-2 cursor-pointer">
                        <i class="fa-solid" :class="submitting || waiting() ? 'fa-spinner fa-spin' : 'fa-key'"></i>
                        <span x-text="submitting ? 'Sending…' : (waiting() ? 'Unlocking…' : 'Unlock Door')">Unlock Door</span>
                    </button>
                </form>
                <p x-show="error" x-cloak x-text="error" role="alert" class="text-xs text-rose-300 font-mono text-center"></p>
                <p x-show="!selectedOnline()" x-cloak class="text-xs text-amber-400 font-mono text-center">
                    <span x-text="selected()?.name ?? 'The door controller'"></span> is offline, so it can't be unlocked remotely right now.
                </p>
            @endif
        </div>
    </section>

    <!-- Door controllers, each with its own door status -->
    <section class="p-6 rounded-3xl glass-card border border-slate-800/80 shadow-xl">
        <h3 class="text-[11px] font-bold text-slate-400 uppercase tracking-wider flex items-center gap-2 mb-4">
            <i class="fa-solid fa-microchip text-teal-400"></i> Doors
        </h3>
        <ul class="grid grid-cols-1 sm:grid-cols-2 gap-x-8 gap-y-3">
            <template x-for="d in devices" :key="d.id">
                <li class="text-sm">
                    <div class="flex items-center justify-between">
                        <span class="text-slate-200" x-text="d.name"></span>
                        <span class="flex items-center gap-1.5 text-[11px] font-mono font-bold uppercase"
                              :class="d.status === 'online' ? 'text-emerald-300' : 'text-amber-300'">
                            <span class="w-2 h-2 rounded-full" :class="d.status === 'online' ? 'bg-emerald-400' : 'bg-amber-400'"></span>
                            <span x-text="d.status"></span>
                        </span>
                    </div>
                    <p class="text-[11px] font-mono text-slate-500" x-text="'Door: ' + doorLabel(d)"></p>
                </li>
            </template>
            <li x-show="devices.length === 0" class="text-xs text-slate-500">None registered.</li>
        </ul>
    </section>
</div>
@endsection

@push('scripts')
<script>
// How often to refresh: quickly while an unlock is on its way, otherwise often enough to feel live
const POLL_PENDING_MS = 1000, POLL_IDLE_MS = 3000;

function facultyDoor(initialDevices, initialLastUnlock) {
    return {
        devices: initialDevices,
        selectedId: initialDevices.length ? initialDevices[0].id : null,
        lastUnlock: initialLastUnlock,
        error: '',
        requestNo: 0,
        lastRefreshed: null,
        submitting: false,
        sessionExpired: false,
        timer: null,

        init() {
            this.poll();
            // Don't keep polling from a background tab; catch up when it's shown again
            document.addEventListener('visibilitychange', () => { if (!document.hidden) this.poll(); });
        },

        // One refresh at a time: the next is scheduled when this one finishes, so a slow
        // server never piles requests up.
        poll() {
            clearTimeout(this.timer);
            if (document.hidden || this.sessionExpired) return;
            const no = ++this.requestNo;
            fetch(@js(route('faculty.status')), { headers: { Accept: 'application/json' } })
                .then(r => this.read(r))
                // Ignore a reply that an unlock or a newer refresh has overtaken
                .then(({ ok, data }) => { if (ok && no === this.requestNo) this.apply(data); })
                .catch(() => { /* keep last known state on a transient network drop */ })
                .finally(() => { if (no === this.requestNo) this.schedule(); });
        },

        schedule() {
            clearTimeout(this.timer);
            this.timer = setTimeout(() => this.poll(), this.waiting() ? POLL_PENDING_MS : POLL_IDLE_MS);
        },

        // Signed out / session expired: the middleware answers 401/403/419, or the request
        // gets redirected to the sign-in page
        async read(r) {
            if (r.redirected || [401, 403, 419].includes(r.status)) {
                this.sessionExpired = true;
                throw new Error('session');
            }
            return { ok: r.ok, status: r.status, data: await r.json().catch(() => ({})) };
        },

        apply(data) {
            this.devices = data.devices;
            this.lastUnlock = data.last_unlock;
            this.lastRefreshed = new Date().toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit', second: '2-digit', hour12: true });
        },

        waiting() {
            return this.lastUnlock?.state === 'pending';
        },

        async unlock(form) {
            if (this.submitting || this.waiting()) return;
            if (!confirm('Unlock ' + (this.selected()?.name ?? 'the door') + ' now?')) return;

            this.submitting = true;
            this.error = '';
            clearTimeout(this.timer);
            this.requestNo++; // a refresh already on its way predates this unlock
            try {
                const { ok, status, data } = await this.read(await fetch(form.action, {
                    method: 'POST', body: new FormData(form), headers: { Accept: 'application/json' },
                }));
                if (ok) this.apply(data);
                else this.error = status === 429 ? 'Too many unlocks in a row. Wait a minute and try again.'
                                                 : (data.message || 'The unlock could not be sent. Try again.');
            } catch (e) {
                if (!this.sessionExpired) this.error = "Couldn't reach the server, so the unlock may not have been sent. Check your last unlock above before trying again.";
            } finally {
                this.submitting = false;
                this.schedule();
            }
        },

        selected() {
            return this.devices.find(d => d.id === this.selectedId) ?? this.devices[0] ?? null;
        },

        selectedOnline() {
            return this.selected()?.status === 'online';
        },

        doorLabel(d) {
            return d.door_status ? d.door_status.replace(/_/g, ' ') : 'not reported yet';
        },

        view() {
            const d = this.selected();
            if (!d) return { icon: 'fa-question', label: 'No door', tile: 'bg-slate-800/60 text-slate-400 border-slate-700' };

            const label = d.door_status ? d.door_status.replace(/_/g, ' ').toUpperCase() : 'UNKNOWN';
            if (d.status !== 'online') {
                return { icon: 'fa-plug-circle-xmark', label: 'Controller offline · last: ' + label, tile: 'bg-slate-800/60 text-slate-400 border-slate-700' };
            }
            switch (d.door_status) {
                case 'left_open': return { icon: 'fa-triangle-exclamation', label, tile: 'bg-rose-500/15 text-rose-400 border-rose-500/40' };
                case 'opened':    return { icon: 'fa-door-open', label, tile: 'bg-amber-500/15 text-amber-400 border-amber-500/40' };
                case 'unlocked':  return { icon: 'fa-lock-open', label, tile: 'bg-emerald-500/15 text-emerald-400 border-emerald-500/40' };
                case 'locked':    return { icon: 'fa-lock', label, tile: 'bg-cyan-500/10 text-cyan-400 border-cyan-500/30' };
                default:          return { icon: 'fa-question', label, tile: 'bg-slate-800/60 text-slate-400 border-slate-700' };
            }
        },
    };
}
</script>
@endpush
