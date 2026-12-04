@extends('layouts.app')

@section('header_title', 'RFID Bypass Access')

@section('content')
<div class="space-y-6">

    <!-- Explainer -->
    <div class="p-5 rounded-2xl border border-amber-500/30 bg-amber-500/10 flex items-start gap-3">
        <i class="fa-solid fa-triangle-exclamation text-amber-400 mt-0.5"></i>
        <div class="text-sm text-amber-100/90">
            Users registered here can unlock the door by tapping their <strong>RFID card alone</strong>.
            Fingerprint and PIN are skipped for them. Everyone else still needs
            <strong>RFID + fingerprint + PIN</strong>. Every bypass entry is logged as <span class="font-mono">RFID Bypass</span>.
        </div>
    </div>

    <div class="grid grid-cols-1 lg:grid-cols-3 gap-6">

        <!-- User Limit -->
        <div class="p-6 rounded-3xl glass-card border border-slate-800/80 shadow-2xl space-y-4">
            <div class="flex items-center gap-3 border-b border-slate-800/80 pb-4">
                <div class="w-9 h-9 rounded-xl bg-amber-500/10 border border-amber-500/30 text-amber-400 flex items-center justify-center">
                    <i class="fa-solid fa-users-gear"></i>
                </div>
                <div>
                    <h3 class="text-base font-bold text-white tracking-tight">Bypass User Limit</h3>
                    <p class="text-xs text-slate-400 font-mono">Max users allowed to bypass</p>
                </div>
            </div>

            <div class="flex items-end gap-2">
                <span class="text-4xl font-extrabold {{ $used >= $limit ? 'text-rose-300' : 'text-amber-300' }}">{{ $used }}</span>
                <span class="text-lg text-slate-400 font-bold mb-1">/ {{ $limit }} used</span>
            </div>
            <div class="w-full h-2 rounded-full bg-slate-800 overflow-hidden">
                <div class="h-full {{ $used >= $limit ? 'bg-rose-500' : 'bg-amber-400' }}" style="width: {{ $limit > 0 ? min(100, round($used / $limit * 100)) : 100 }}%"></div>
            </div>

            <form method="POST" action="{{ route('bypass.limit') }}" class="space-y-2">
                @csrf
                <label class="block text-[10px] font-bold text-slate-400 uppercase tracking-wider">Set limit</label>
                <div class="flex items-center gap-2">
                    <input type="number" name="bypass_user_limit" min="{{ $used }}" max="100" value="{{ $limit }}" required
                           class="w-24 px-3.5 py-2.5 glass-input rounded-xl text-white text-sm font-mono">
                    <button type="submit" class="px-4 py-2.5 bg-slate-800 hover:bg-slate-700 text-slate-200 rounded-xl text-xs font-semibold transition cursor-pointer">
                        Save Limit
                    </button>
                </div>
                <p class="text-[11px] text-slate-500">Set to 0 to stop any new bypass registrations.</p>
            </form>
        </div>

        <!-- Register -->
        <div class="lg:col-span-2 p-6 rounded-3xl glass-card border border-slate-800/80 shadow-2xl space-y-4">
            <div class="flex items-center gap-3 border-b border-slate-800/80 pb-4">
                <div class="w-9 h-9 rounded-xl bg-cyan-500/10 border border-cyan-500/30 text-cyan-400 flex items-center justify-center">
                    <i class="fa-solid fa-user-plus"></i>
                </div>
                <div>
                    <h3 class="text-base font-bold text-white tracking-tight">Register a User for Bypass</h3>
                    <p class="text-xs text-slate-400 font-mono">Uses the user's active RFID card</p>
                </div>
            </div>

            @if($used >= $limit)
                <p class="text-sm text-rose-300"><i class="fa-solid fa-ban mr-1"></i> The limit is reached. Revoke a user or raise the limit to register another.</p>
            @elseif($eligibleUsers->isEmpty())
                <p class="text-sm text-slate-400">No eligible users. A user needs an active account and an active RFID card
                    (<a href="{{ route('enroll.wizard') }}" class="text-cyan-400 hover:underline">enroll one</a>).</p>
            @else
                <form method="POST" action="{{ route('bypass.store') }}" class="flex flex-col sm:flex-row gap-3"
                      onsubmit="return confirm('Allow this user to unlock the door with an RFID tap ALONE, skipping fingerprint + PIN?')">
                    @csrf
                    <select name="user_id" required class="flex-1 px-3.5 py-2.5 glass-input rounded-xl text-white text-sm">
                        <option value="">Select user…</option>
                        @foreach($eligibleUsers as $user)
                            <option value="{{ $user->id }}">{{ $user->full_name }} ({{ $user->employee_student_id }}) — card {{ $user->activeRfidCard->card_uid }}</option>
                        @endforeach
                    </select>
                    <button type="submit" class="px-5 py-2.5 bg-linear-to-r from-amber-500 to-orange-500 hover:from-amber-400 hover:to-orange-400 text-white font-bold rounded-xl text-xs shadow-lg shadow-amber-500/20 transition flex items-center justify-center gap-2 cursor-pointer">
                        <i class="fa-solid fa-bolt"></i> Register Bypass
                    </button>
                </form>
            @endif
        </div>
    </div>

    <!-- Registered bypass users -->
    <div class="p-6 sm:p-7 rounded-3xl glass-card border border-slate-800/80 shadow-2xl space-y-5">
        <div class="flex items-center gap-3 border-b border-slate-800/80 pb-4">
            <div class="w-9 h-9 rounded-xl bg-amber-500/10 border border-amber-500/30 text-amber-400 flex items-center justify-center">
                <i class="fa-solid fa-bolt"></i>
            </div>
            <div>
                <h3 class="text-base font-bold text-white tracking-tight">Registered Bypass Users</h3>
                <p class="text-xs text-slate-400 font-mono">RFID-only unlock (fingerprint + PIN skipped)</p>
            </div>
        </div>

        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead>
                    <tr class="text-slate-400 text-[11px] font-extrabold uppercase tracking-wider border-b border-slate-800/80">
                        <th class="py-3 px-3">User</th>
                        <th class="py-3 px-3">Card UID</th>
                        <th class="py-3 px-3">Card State</th>
                        <th class="py-3 px-3">Registered</th>
                        <th class="py-3 px-3 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-800/50 font-medium">
                    @forelse($bypassCards as $card)
                        <tr class="hover:bg-slate-800/40 transition">
                            <td class="py-3.5 px-3">
                                <div class="font-bold text-white text-sm">{{ $card->user?->full_name ?? 'Unassigned' }}</div>
                                <div class="text-xs text-slate-400 font-mono">{{ $card->user?->employee_student_id }}</div>
                            </td>
                            <td class="py-3.5 px-3 font-mono font-bold text-cyan-300 tracking-wider">{{ $card->card_uid }}</td>
                            <td class="py-3.5 px-3">
                                <span class="px-2.5 py-1 rounded-lg text-xs font-mono font-bold uppercase tracking-wider border {{ $card->status === 'active' && $card->user?->status === 'active' ? 'bg-emerald-500/15 text-emerald-300 border-emerald-500/30' : 'bg-slate-800 text-slate-400 border-slate-700' }}">
                                    {{ $card->status === 'active' && $card->user?->status !== 'active' ? 'user inactive' : $card->status }}
                                </span>
                            </td>
                            <td class="py-3.5 px-3 text-xs text-slate-400 font-mono">{{ $card->updated_at?->format('Y-m-d H:i') }}</td>
                            <td class="py-3.5 px-3 text-right">
                                <form method="POST" action="{{ route('bypass.destroy', $card) }}" class="inline"
                                      onsubmit="return confirm('Revoke bypass for {{ $card->user?->full_name ?? $card->card_uid }}? They will need RFID + fingerprint + PIN again.')">
                                    @csrf
                                    @method('DELETE')
                                    <button type="submit" class="px-3 py-2 rounded-xl bg-slate-900 border border-slate-800 text-rose-300 hover:text-rose-200 hover:border-rose-500/40 text-xs font-semibold transition cursor-pointer">
                                        <i class="fa-solid fa-user-slash mr-1"></i> Revoke
                                    </button>
                                </form>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="5" class="py-12 text-center text-slate-500">
                                <i class="fa-solid fa-bolt text-3xl mb-2 text-slate-600 block"></i>
                                No users are registered for RFID bypass.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

</div>
@endsection
