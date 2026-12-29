@extends('layouts.faculty')

@section('title', 'My Unlocks')

@section('content')
<div x-data="facultyFeed(@js(route('faculty.unlocks')), @js($items))" class="space-y-6">
    <div x-show="sessionExpired" x-cloak class="p-4 rounded-2xl border text-sm bg-amber-950/60 border-amber-500/40 text-amber-200">
        <i class="fa-solid fa-triangle-exclamation mr-1"></i>
        Your session has ended. <a href="{{ route('login') }}" class="underline font-semibold">Sign in again</a> to see new entries.
    </div>

    <section class="p-6 rounded-3xl glass-card border border-slate-800/80 shadow-xl">
        <h3 class="text-[11px] font-bold text-slate-400 uppercase tracking-wider flex items-center gap-2 mb-4">
            <i class="fa-solid fa-clock-rotate-left text-teal-400"></i> My Recent Unlocks
        </h3>
        <div class="overflow-x-auto">
            <table class="w-full text-left text-sm">
                <thead>
                    <tr class="text-slate-400 text-[11px] font-extrabold uppercase tracking-wider border-b border-slate-800/80">
                        <th class="py-2.5 px-2">Date</th>
                        <th class="py-2.5 px-2">Time</th>
                        <th class="py-2.5 px-2">Door</th>
                        <th class="py-2.5 px-2">How</th>
                        <th class="py-2.5 px-2">Result</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-800/50">
                    <template x-for="u in items" :key="u.id">
                        <tr>
                            <td class="py-2.5 px-2 font-mono text-xs text-slate-300" x-text="u.date"></td>
                            <td class="py-2.5 px-2 font-mono text-xs text-slate-300" x-text="u.at"></td>
                            <td class="py-2.5 px-2 text-xs text-slate-300" x-text="u.door ?? '—'"></td>
                            <td class="py-2.5 px-2 text-xs text-slate-300" x-text="u.how"></td>
                            <td class="py-2.5 px-2 text-xs font-mono font-bold"
                                :class="{'pending':'text-amber-300','unlocked':'text-emerald-300','not_delivered':'text-rose-300','denied':'text-rose-300'}[u.state] || 'text-slate-400'">
                                <span x-text="u.label"></span>
                                <span x-show="u.reason" x-text="u.reason" class="block text-[11px] font-normal"></span>
                            </td>
                        </tr>
                    </template>
                    <tr x-show="items.length === 0" x-cloak>
                        <td colspan="5" class="py-6 text-center text-xs text-slate-500">You haven't unlocked the door yet.</td>
                    </tr>
                </tbody>
            </table>
        </div>
        <p class="mt-3 text-[11px] text-slate-500">Unlocks from the dashboard and with your card, fingerprint and PIN at the door. All are recorded in the access log under your name; dashboard unlocks include the IP address they came from.</p>
    </section>
</div>
@endsection

@include('faculty.feed-script')
