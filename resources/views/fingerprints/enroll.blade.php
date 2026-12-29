@extends('layouts.app')

@section('header_title', 'Scan Fingerprints')

@section('content')
@php($perUser = \App\Models\Fingerprint::PER_USER)
<div class="max-w-2xl mx-auto space-y-6 pb-16" x-data="fingerprintEnroll()" x-init="boot()">

    <div class="p-6 sm:p-7 rounded-3xl glass-card border border-slate-800/80 shadow-2xl space-y-5">
        <div class="flex items-center gap-3">
            <div class="w-10 h-10 rounded-xl bg-purple-500/10 border border-purple-500/30 text-purple-400 flex items-center justify-center">
                <i class="fa-solid fa-fingerprint"></i>
            </div>
            <div>
                <h3 class="text-base font-bold text-white tracking-tight">{{ $user->full_name }}</h3>
                <p class="text-xs text-slate-400 font-mono">{{ $user->employee_student_id }} &middot; {{ $user->role }}</p>
            </div>
        </div>

        <div class="text-xs text-slate-400 leading-relaxed">
            Scan <span class="text-white font-semibold">{{ $perUser }} different fingers</span> on the lock's sensor.
            At the door, <span class="text-white font-semibold">either finger</span> works as the fingerprint step
            (with the RFID card and PIN). Saving replaces the fingerprints this user has now:
            @forelse($user->fingerprints as $fp)
                <span class="font-mono text-purple-300">#{{ $fp->fingerprint_id }}{{ $fp->status !== 'active' ? ' (disabled)' : '' }}</span>@if(!$loop->last), @endif
            @empty
                <span class="italic">none enrolled</span>
            @endforelse
        </div>

        @if($mainControllers->count() > 1)
            <div x-show="!token">
                <label class="block text-xs font-semibold text-slate-300 mb-1">ESP32 controller with the sensor</label>
                <select x-model="deviceId" class="w-full px-4 py-2.5 glass-input rounded-xl text-white text-sm">
                    <option value="">Select a controller...</option>
                    @foreach($mainControllers as $d)
                        <option value="{{ $d->id }}">{{ $d->device_name }}</option>
                    @endforeach
                </select>
                <button @click="startSession()" :disabled="!deviceId || busy"
                        class="mt-3 px-4 py-2.5 rounded-xl text-xs font-bold bg-purple-600 hover:bg-purple-500 text-white disabled:opacity-40">
                    Use this controller
                </button>
            </div>
        @endif

        <div x-show="banner" class="p-3 rounded-xl bg-rose-950/70 border border-rose-500/40 text-rose-200 text-xs" x-text="banner"></div>
        <div x-show="saved" class="p-3 rounded-xl bg-emerald-950/70 border border-emerald-500/40 text-emerald-200 text-xs" x-text="saved"></div>

        <div x-show="token && !saved" class="space-y-4">
            <p class="text-sm font-semibold text-center"
               :class="{'scanning':'text-cyan-300','done':'text-emerald-400','error':'text-red-400','idle':'text-slate-400'}[state]"
               x-text="statusText()"></p>

            <div class="flex flex-wrap justify-center gap-2">
                <template x-for="(id,i) in ids" :key="id">
                    <span class="px-3 py-1 rounded-full bg-emerald-500/10 border border-emerald-500/25 text-xs font-mono font-bold text-emerald-300">
                        <i class="fa-solid fa-check mr-1"></i>Finger <span x-text="i+1"></span>: Slot #<span x-text="id"></span>
                    </span>
                </template>
            </div>

            <div class="flex flex-wrap justify-center gap-2">
                <button x-show="state!=='done'" @click="scan()" :disabled="state==='scanning'||busy"
                        class="px-4 py-2.5 rounded-xl text-xs font-bold bg-cyan-600 hover:bg-cyan-500 text-white disabled:opacity-40">
                    <span x-text="state==='scanning' ? 'Scanning finger '+finger()+'...' : (state==='error' ? 'Retry finger '+finger() : 'Start finger '+finger()+' of '+PER_USER)"></span>
                </button>
                <button x-show="state==='done'" @click="ids=[]; scan()" :disabled="busy"
                        class="px-4 py-2.5 rounded-xl text-xs font-bold bg-slate-800 hover:bg-slate-700 text-slate-200">
                    <i class="fa-solid fa-rotate-right mr-1"></i> Re-scan both fingers
                </button>
                <button x-show="state==='done'" @click="save()" :disabled="busy"
                        class="px-4 py-2.5 rounded-xl text-xs font-bold bg-emerald-600 hover:bg-emerald-500 text-white">
                    <i class="fa-solid fa-floppy-disk mr-1"></i> Save both fingerprints
                </button>
            </div>

            <div class="rounded-xl bg-[#090c21]/90 border border-slate-800 p-3 h-40 overflow-y-auto font-mono text-[11px] space-y-0.5" x-ref="log">
                <template x-for="(m,i) in log" :key="i">
                    <div :class="{'info':'text-slate-400','ok':'text-emerald-400','warn':'text-amber-400','err':'text-rose-400'}[m.t]">
                        <span class="text-slate-600" x-text="m.ts"></span> <span x-text="m.msg"></span>
                    </div>
                </template>
            </div>
        </div>

        <div class="flex justify-between pt-3 border-t border-slate-800/60">
            <a href="{{ route('users.index') }}" @click="cancel()" class="px-4 py-2.5 rounded-xl text-xs font-semibold bg-slate-800 hover:bg-slate-700 text-slate-300">
                <span x-text="saved ? 'Back to users' : 'Cancel'"></span>
            </a>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script>
function fingerprintEnroll() {
    return {
        PER_USER: {{ $perUser }},
        deviceId: {{ $mainControllers->count() === 1 ? $mainControllers->first()->id : 'null' }},
        token: null, busy: false, banner: null, saved: null,
        state: 'idle', ids: [], log: [], sse: null,

        async boot() {
            if ({{ $mainControllers->count() > 1 ? 'false' : 'true' }}) await this.startSession();
        },

        finger() { return Math.min(this.ids.length + 1, this.PER_USER); },

        statusText() {
            return {
                idle: this.ids.length ? 'Finger 1 saved - now scan a DIFFERENT finger' : 'Click Start, then place finger 1 on the lock sensor',
                scanning: 'Scanning finger ' + this.finger() + ' of ' + this.PER_USER + ' on the lock...',
                done: 'Both fingers scanned - save to replace the old fingerprints',
                error: 'Finger ' + this.finger() + ' failed - retry',
            }[this.state];
        },

        async startSession() {
            this.busy = true;
            const r = await this.post('{{ route('fingerprints.enroll.start', $user) }}', { device_id: this.deviceId });
            this.busy = false;
            if (r.status === 'ok') this.token = r.session_token;
            else this.banner = r.message || 'Could not start a fingerprint session.';
        },

        async scan() {
            const finger = this.finger();
            this.banner = null;
            this.state = 'scanning';
            this.addLog(`Activating sensor for finger ${finger} of ${this.PER_USER}...`);
            if (finger > 1) this.addLog('Use a DIFFERENT finger than the first one.', 'warn');
            if (this.sse) { this.sse.close(); this.sse = null; }

            const r = await this.post('{{ route('enroll.fingerprint.start') }}', { session_token: this.token, finger });
            if (r.status !== 'ok') { this.state = 'error'; this.addLog(r.message || 'Sensor command failed.', 'err'); return; }

            this.sse = new EventSource('{{ route('enroll.fingerprint.status') }}?session_token=' + this.token);
            this.sse.addEventListener('status', e => this.addLog(e.data));
            this.sse.addEventListener('success', e => {
                const d = JSON.parse(e.data);
                if (!this.ids.includes(d.fingerprint_id)) this.ids.push(d.fingerprint_id);
                this.state = this.ids.length >= this.PER_USER ? 'done' : 'idle';
                this.addLog(`Finger ${this.ids.length} of ${this.PER_USER} stored in slot #${d.fingerprint_id}`, 'ok');
                this.sse.close(); this.sse = null;
            });
            this.sse.addEventListener('step_error', e => {
                this.state = 'error'; this.addLog(e.data, 'err');
                this.sse.close(); this.sse = null;
            });
            this.sse.addEventListener('error', () => {
                if (this.state === 'scanning') { this.state = 'error'; this.addLog('Connection lost or timed out - retry.', 'err'); }
                if (this.sse) { this.sse.close(); this.sse = null; }
            });
        },

        async save() {
            this.busy = true;
            const r = await this.post('{{ route('fingerprints.enroll.commit') }}', { session_token: this.token });
            this.busy = false;
            if (r.status === 'ok') { this.saved = r.message; this.token = null; }
            else this.banner = r.message || 'Saving failed.';
        },

        cancel() {
            if (this.token && !this.saved) {
                navigator.sendBeacon('{{ route('fingerprints.enroll.cancel') }}',
                    new Blob([JSON.stringify({ session_token: this.token, _token: csrf() })], { type: 'application/json' }));
            }
        },

        async post(url, data) {
            try {
                const r = await fetch(url, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf() },
                    body: JSON.stringify(data),
                });
                const body = await r.json();
                return (!r.ok && body.message) ? { status: 'error', message: body.message } : body;
            } catch (e) {
                return { status: 'error', message: 'Request failed - check the connection.' };
            }
        },

        addLog(msg, t = 'info') {
            const ts = new Date().toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit', second: '2-digit', hour12: true });
            this.log.push({ ts, msg, t });
            this.$nextTick(() => { if (this.$refs.log) this.$refs.log.scrollTop = this.$refs.log.scrollHeight; });
        },
    };
}
function csrf() { return document.querySelector('meta[name="csrf-token"]').content; }
</script>
@endpush
