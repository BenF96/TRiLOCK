@extends('layouts.app')

@section('header_title', 'Faculty History')

@php
    $methods = [
        'manual_remote'        => ['Remote unlock (dashboard)', 'fa-globe'],
        'multi_factor'         => ['Card + fingerprint + PIN', 'fa-shield-halved'],
        'multi_factor_offline' => ['Card + fingerprint + PIN (offline)', 'fa-plug-circle-xmark'],
        'rfid_bypass'          => ['Bypass card', 'fa-bolt'],
        'rfid_bypass_offline'  => ['Bypass card (offline)', 'fa-bolt'],
    ];
    $label = 'block text-[10px] font-bold text-slate-400 uppercase tracking-wider mb-1.5';
    $input = 'w-full px-3.5 py-2.5 glass-input rounded-xl text-white text-xs';
@endphp

@section('content')
<div class="space-y-6">
    <a href="{{ route('faculty-manage.index', ['tab' => 'active']) }}" class="inline-flex items-center gap-2 text-xs text-slate-400 hover:text-cyan-300">
        <i class="fa-solid fa-arrow-left"></i> Manage Faculty
    </a>

    <form method="GET" action="{{ route('faculty-manage.history') }}"
          class="p-6 rounded-3xl glass-card border border-slate-800/80 shadow-xl grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-6 gap-3.5">
        <div>
            <label for="faculty" class="{{ $label }}">Faculty member</label>
            <select name="faculty" id="faculty" class="{{ $input }}">
                <option value="">All faculty</option>
                @foreach($faculty as $f)
                    <option value="{{ $f->id }}" @selected(($filters['faculty'] ?? null) == $f->id)>{{ $f->full_name }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="type" class="{{ $label }}">Type</label>
            <select name="type" id="type" class="{{ $input }}">
                <option value="">All activity</option>
                <option value="remote" @selected(($filters['type'] ?? null) === 'remote')>Remote unlocks</option>
                <option value="door" @selected(($filters['type'] ?? null) === 'door')>At the door</option>
            </select>
        </div>
        <div>
            <label for="result" class="{{ $label }}">Result</label>
            <select name="result" id="result" class="{{ $input }}">
                <option value="">All results</option>
                @foreach(['unlocked' => 'Unlocked', 'pending' => 'Waiting for lock', 'not_delivered' => 'Not delivered', 'denied' => 'Denied'] as $value => $text)
                    <option value="{{ $value }}" @selected(($filters['result'] ?? null) === $value)>{{ $text }}</option>
                @endforeach
            </select>
        </div>
        <div>
            <label for="from" class="{{ $label }}">From</label>
            <input type="date" name="from" id="from" value="{{ $filters['from'] ?? '' }}" class="{{ $input }}">
        </div>
        <div>
            <label for="to" class="{{ $label }}">To</label>
            <input type="date" name="to" id="to" value="{{ $filters['to'] ?? '' }}" class="{{ $input }}">
        </div>
        <div class="flex items-end gap-2">
            <button class="flex-1 py-2.5 px-4 bg-cyan-600 hover:bg-cyan-500 text-white font-bold rounded-xl text-xs transition cursor-pointer">
                <i class="fa-solid fa-filter mr-1"></i> Filter
            </button>
            @if(array_filter($filters))
                <a href="{{ route('faculty-manage.history') }}" class="px-3.5 py-2.5 bg-slate-800 hover:bg-slate-700 text-slate-300 rounded-xl text-xs">Reset</a>
            @endif
        </div>
    </form>

    <div class="rounded-3xl glass-card border border-slate-800/80 shadow-2xl overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr class="text-left text-[10px] uppercase tracking-wider text-slate-500 border-b border-slate-800/80">
                        <th class="py-3 px-5">Faculty member</th>
                        <th class="py-3 px-3">Date &amp; time</th>
                        <th class="py-3 px-3">Door</th>
                        <th class="py-3 px-3">How</th>
                        <th class="py-3 px-3">Result</th>
                        <th class="py-3 px-5">IP address</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-800/60">
                @forelse($logs as $log)
                    @php
                        $denied = $log->access_type === 'denied';
                        [$how, $icon] = $methods[$log->authentication_method] ?? [ucfirst(str_replace('_', ' ', $log->authentication_method)), 'fa-key'];
                    @endphp
                    <tr class="align-top hover:bg-slate-900/40 transition">
                        <td class="py-3.5 px-5">
                            <div class="font-semibold text-white">{{ $log->user->full_name }}</div>
                            <div class="text-[11px] font-mono text-slate-500">{{ $log->user->employee_student_id }}</div>
                        </td>
                        <td class="py-3.5 px-3 font-mono text-xs text-slate-300">{{ $log->date_label }} <span class="text-slate-500">{{ $log->time_label }}</span></td>
                        <td class="py-3.5 px-3 text-xs text-slate-300">{{ $log->device?->device_name ?? '—' }}</td>
                        <td class="py-3.5 px-3 text-xs text-slate-300"><i class="fa-solid {{ $icon }} mr-1 text-slate-500"></i> {{ $how }}</td>
                        <td class="py-3.5 px-3 text-xs font-mono font-bold {{ $denied ? 'text-rose-300' : match ($log->door_status) { 'unlocked' => 'text-emerald-300', 'pending' => 'text-amber-300', 'not_delivered' => 'text-rose-300', default => 'text-slate-400' } }}">
                            {{ $denied ? 'Denied' : \App\Support\RemoteUnlock::label($log->door_status) }}
                            @if($denied && $log->denial_reason_label)
                                <div class="mt-0.5 text-[11px] font-normal text-rose-300/80">{{ $log->denial_reason_label }}</div>
                            @endif
                        </td>
                        <td class="py-3.5 px-5 font-mono text-xs text-slate-400">{{ $log->remote_ip ?? '—' }}</td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="6" class="p-12 text-center text-slate-500 text-sm">
                            <i class="fa-solid fa-clock-rotate-left text-3xl mb-3 block text-slate-700"></i>
                            {{ array_filter($filters) ? 'No faculty activity matches these filters.' : 'No faculty activity yet.' }}
                        </td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>
        @if($logs->hasPages())
            <div class="p-4 border-t border-slate-800/80">{{ $logs->links() }}</div>
        @endif
    </div>
</div>
@endsection
