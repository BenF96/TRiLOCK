@extends('layouts.app')

@section('header_title', 'Manage Faculty')

@php
    $tabs = [
        'pending'   => ['label' => 'Pending approval', 'icon' => 'fa-user-clock', 'status' => 'pending'],
        'active'    => ['label' => 'Active',           'icon' => 'fa-user-check', 'status' => 'active'],
        'suspended' => ['label' => 'Suspended',        'icon' => 'fa-user-lock',  'status' => 'inactive'],
        'rejected'  => ['label' => 'Rejected',         'icon' => 'fa-user-xmark', 'status' => 'rejected'],
    ];
    $btn = 'px-3 py-1.5 rounded-lg text-[11px] font-bold transition inline-flex items-center gap-1.5 cursor-pointer';
@endphp

@section('content')
<div class="space-y-6">

    <!-- How approval works -->
    <div class="p-4 rounded-2xl bg-cyan-500/5 border border-cyan-500/20 text-xs text-slate-300 flex gap-3">
        <i class="fa-solid fa-circle-info text-cyan-400 mt-0.5"></i>
        <p>
            Faculty who register at <span class="font-mono text-cyan-300">/register</span> can't sign in until
            <strong class="text-white">you approve them here</strong>.
            Before approving, check the employee ID and name against school records: an approved faculty account can unlock the door remotely.
            Faculty you enrolled yourself don't register: use <strong class="text-white">Send sign-in link</strong> on the Active tab.
        </p>
    </div>

    <!-- Tabs + search -->
    <div class="flex flex-col lg:flex-row gap-4 lg:items-center justify-between">
        <nav class="flex flex-wrap gap-2">
            @foreach($tabs as $key => $t)
                @php $n = $counts[$t['status']] ?? 0; $on = $tab === $key; @endphp
                <a href="{{ route('faculty-manage.index', ['tab' => $key]) }}"
                   class="px-4 py-2 rounded-xl text-xs font-bold transition inline-flex items-center gap-2 border {{ $on ? 'bg-cyan-500/15 text-cyan-200 border-cyan-500/40' : 'bg-slate-900/60 text-slate-400 border-slate-800 hover:text-slate-200' }}">
                    <i class="fa-solid {{ $t['icon'] }}"></i> {{ $t['label'] }}
                    <span class="px-1.5 py-0.5 rounded-md text-[10px] font-mono {{ $key === 'pending' && $n > 0 ? 'bg-vermillion-600 text-white' : 'bg-slate-800 text-slate-300' }}">{{ $n }}</span>
                </a>
            @endforeach
            <a href="{{ route('faculty-manage.history') }}"
               class="px-4 py-2 rounded-xl text-xs font-bold transition inline-flex items-center gap-2 border bg-slate-900/60 text-slate-400 border-slate-800 hover:text-slate-200">
                <i class="fa-solid fa-clock-rotate-left"></i> History
            </a>
        </nav>

        <form method="GET" class="flex gap-2 w-full lg:w-80">
            <input type="hidden" name="tab" value="{{ $tab }}">
            <input type="search" name="search" value="{{ $search }}" placeholder="Search name, email or employee ID"
                   class="flex-1 px-4 py-2 glass-input rounded-xl text-sm">
            <button class="px-3 rounded-xl bg-slate-800 border border-slate-700 text-slate-300 hover:text-white" title="Search"><i class="fa-solid fa-magnifying-glass"></i></button>
        </form>
    </div>

    <!-- List -->
    <div class="rounded-3xl glass-card border border-slate-800/80 shadow-2xl overflow-hidden">
        @if($faculty->isEmpty())
            <div class="p-12 text-center text-slate-500 text-sm">
                <i class="fa-solid {{ $tabs[$tab]['icon'] }} text-3xl mb-3 block text-slate-700"></i>
                {{ $search !== '' ? 'No faculty match that search.' : match ($tab) {
                    'pending' => 'No registrations are waiting for approval.',
                    'active' => 'No active faculty accounts.',
                    'suspended' => 'No suspended faculty accounts.',
                    default => 'No rejected registrations.',
                } }}
            </div>
        @else
            <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left text-[10px] uppercase tracking-wider text-slate-500 border-b border-slate-800/80">
                        <th class="py-3 px-5">Faculty member</th>
                        <th class="py-3 px-3">Employee ID</th>
                        <th class="py-3 px-3">Email</th>
                        <th class="py-3 px-3">{{ $tab === 'pending' ? 'Registered' : 'Decision' }}</th>
                        <th class="py-3 px-5 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-800/60">
                @foreach($faculty as $f)
                    <tr class="align-top hover:bg-slate-900/40 transition" x-data="{ rejecting: false, deleting: false, resending: false }">
                        <td class="py-4 px-5">
                            <div class="font-semibold text-white">{{ $f->full_name }}</div>
                            <a href="{{ route('users.edit', $f) }}" class="text-[11px] text-slate-500 hover:text-cyan-300">Edit profile</a>
                            <span class="text-slate-700">·</span>
                            <a href="{{ route('faculty-manage.history', ['faculty' => $f->id]) }}" class="text-[11px] text-slate-500 hover:text-cyan-300">History</a>
                            @if($tab === 'active')
                                {{-- The door needs all three together, unless they hold a bypass card --}}
                                <div class="mt-1.5 flex flex-wrap gap-1.5 text-[10px] font-bold">
                                    @foreach([
                                        'Card'         => (bool) $f->activeRfidCard,
                                        'Fingerprints' => $f->activeFingerprints->isNotEmpty(),
                                        'PIN'          => (bool) $f->activePin,
                                    ] as $credential => $has)
                                        <span class="px-1.5 py-0.5 rounded-md border {{ $has ? 'bg-emerald-500/10 text-emerald-300 border-emerald-500/30' : 'bg-slate-900 text-slate-500 border-slate-800' }}">
                                            <i class="fa-solid {{ $has ? 'fa-check' : 'fa-xmark' }}"></i> {{ $credential }}
                                        </span>
                                    @endforeach
                                </div>
                            @endif
                        </td>
                        <td class="py-4 px-3 font-mono text-xs text-slate-200">{{ $f->employee_student_id }}</td>
                        <td class="py-4 px-3 text-xs">
                            <div class="text-slate-200 break-all">{{ $f->email }}</div>
                        </td>
                        <td class="py-4 px-3 text-xs text-slate-400">
                            @if($tab === 'pending')
                                <span title="{{ $f->created_at?->format(\App\Support\DisplayFormat::DATE_TIME) }}">{{ $f->created_at?->diffForHumans() }}</span>
                            @elseif($f->status === 'rejected')
                                Rejected {{ $f->rejected_at?->diffForHumans() }}
                                @if($f->approver) <div class="text-slate-500">by {{ $f->approver->full_name }}</div> @endif
                                @if($f->rejection_reason) <div class="mt-1 text-slate-300 italic">"{{ $f->rejection_reason }}"</div> @endif
                            @elseif($f->approved_at)
                                Approved {{ $f->approved_at->diffForHumans() }}
                                @if($f->approver) <div class="text-slate-500">by {{ $f->approver->full_name }}</div> @endif
                            @else
                                <span class="text-slate-600">Added by an admin</span>
                            @endif
                        </td>
                        <td class="py-4 px-5">
                            <div class="flex flex-wrap justify-end gap-2">
                                @if($tab === 'pending')
                                    <form method="POST" action="{{ route('faculty-manage.approve', $f) }}">
                                        @csrf
                                        <button class="{{ $btn }} bg-emerald-600 hover:bg-emerald-500 text-white"><i class="fa-solid fa-check"></i> Approve</button>
                                    </form>
                                    <button type="button" @click="rejecting = !rejecting" class="{{ $btn }} bg-rose-600/15 border border-rose-500/40 text-rose-300 hover:bg-rose-600/25"><i class="fa-solid fa-xmark"></i> Reject</button>
                                @elseif($tab === 'active')
                                    @if($f->hasFullDoorAccess())
                                        <span title="Already has a card, fingerprints and a PIN. To replace one, use the RFID Cards, Fingerprints or PIN page."
                                              class="{{ str_replace('cursor-pointer', 'cursor-not-allowed', $btn) }} bg-slate-900 border border-slate-800 text-slate-500"><i class="fa-solid fa-check"></i> Enrolled</span>
                                    @else
                                    <a href="{{ route('enroll.wizard', ['user' => $f->id]) }}" title="Enroll their card, fingerprints and PIN so they can open the door without their phone"
                                       class="{{ $btn }} bg-cyan-600 hover:bg-cyan-500 text-white"><i class="fa-solid fa-id-card"></i> Enroll at door</a>
                                    @endif
                                    @unless($f->approved_at) {{-- added by an admin, so they never chose a password --}}
                                        <form method="POST" action="{{ route('faculty-manage.sign-in-link', $f) }}"
                                              @if($liveLinks->has($f->email)) @submit.prevent="resending = !resending" @endif>
                                            @csrf
                                            <button title="Email them a link to choose a password for the faculty dashboard"
                                                    class="{{ $btn }} bg-slate-800 border border-slate-700 text-slate-200 hover:text-white"><i class="fa-solid fa-paper-plane"></i> Send sign-in link</button>
                                        </form>
                                    @endunless
                                    <form method="POST" action="{{ route('faculty-manage.suspend', $f) }}">
                                        @csrf
                                        <button class="{{ $btn }} bg-amber-500/15 border border-amber-500/40 text-amber-300 hover:bg-amber-500/25"><i class="fa-solid fa-user-lock"></i> Suspend</button>
                                    </form>
                                @elseif($tab === 'suspended')
                                    <form method="POST" action="{{ route('faculty-manage.reactivate', $f) }}">
                                        @csrf
                                        <button class="{{ $btn }} bg-emerald-600 hover:bg-emerald-500 text-white"><i class="fa-solid fa-user-check"></i> Reactivate</button>
                                    </form>
                                @else
                                    <form method="POST" action="{{ route('faculty-manage.approve', $f) }}">
                                        @csrf
                                        <button class="{{ $btn }} bg-slate-800 border border-slate-700 text-slate-200 hover:text-white"><i class="fa-solid fa-rotate-left"></i> Approve after all</button>
                                    </form>
                                @endif
                                <button type="button" @click="deleting = !deleting" title="Delete the account and its door enrollment"
                                        class="{{ $btn }} bg-slate-900 border border-slate-800 text-slate-400 hover:text-rose-300 hover:border-rose-500/40"><i class="fa-solid fa-trash"></i> Delete</button>
                            </div>

                            @if(!$f->approved_at && $liveLinks->has($f->email))
                                <form method="POST" action="{{ route('faculty-manage.sign-in-link', $f) }}" x-show="resending" x-cloak
                                      class="mt-3 ml-auto max-w-sm p-3 rounded-xl bg-amber-500/10 border border-amber-500/40 text-xs text-amber-200 text-left">
                                    @csrf
                                    <input type="hidden" name="resend" value="1">
                                    <p>The link sent at <strong>{{ $liveLinks[$f->email]->format('g:i A') }}</strong> still works. Sending another cancels it. Ask them to open their newest email first.</p>
                                    <div class="mt-2 flex justify-end gap-2">
                                        <button type="button" @click="resending = false" class="{{ $btn }} bg-slate-800 border border-slate-700 text-slate-200">Keep current link</button>
                                        <button class="{{ $btn }} bg-amber-500/15 border border-amber-500/40 text-amber-300 hover:bg-amber-500/25">Send a new link</button>
                                    </div>
                                </form>
                            @endif

                            <form method="POST" action="{{ route('faculty-manage.destroy', $f) }}" x-show="deleting" x-cloak
                                  class="mt-3 ml-auto max-w-sm p-3 rounded-xl bg-rose-600/10 border border-rose-500/40 text-xs text-rose-200 text-left">
                                @csrf
                                @method('DELETE')
                                <p>Delete <strong>{{ $f->full_name }}</strong>? Their account, card, fingerprints and PIN are removed for good. To block them only for now, use Suspend.</p>
                                <div class="mt-2 flex justify-end gap-2">
                                    <button type="button" @click="deleting = false" class="{{ $btn }} bg-slate-800 border border-slate-700 text-slate-200">Keep</button>
                                    <button class="{{ $btn }} bg-rose-600 hover:bg-rose-500 text-white">Delete for good</button>
                                </div>
                            </form>

                            @if($tab === 'pending')
                                <form method="POST" action="{{ route('faculty-manage.reject', $f) }}" x-show="rejecting" x-cloak class="mt-3 flex gap-2 justify-end">
                                    @csrf
                                    <input type="text" name="reason" maxlength="500" placeholder="Reason (optional, emailed to them)"
                                           class="w-64 px-3 py-1.5 glass-input rounded-lg text-xs">
                                    <button class="{{ $btn }} bg-rose-600 hover:bg-rose-500 text-white">Confirm reject</button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
            </div>
            <div class="px-5 py-4 border-t border-slate-800/80">{{ $faculty->links() }}</div>
        @endif
    </div>
</div>
@endsection
