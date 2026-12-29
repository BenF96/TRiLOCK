@extends('layouts.faculty')

@section('title', 'My Door Enrollment')

@section('content')
    <section class="p-6 rounded-3xl glass-card border border-slate-800/80 shadow-xl">
        <div class="flex items-center justify-between gap-3 mb-4">
            <h3 class="text-[11px] font-bold text-slate-400 uppercase tracking-wider flex items-center gap-2">
                <i class="fa-solid fa-id-badge text-teal-400"></i> My Door Enrollment
            </h3>
            <span class="px-2.5 py-1 rounded-lg border text-[11px] font-bold {{ $enrollment['can_open'] ? 'bg-emerald-500/10 text-emerald-300 border-emerald-500/30' : 'bg-amber-500/15 text-amber-300 border-amber-500/40' }}">
                {{ $enrollment['can_open'] ? 'Ready' : 'Incomplete' }}
            </span>
        </div>
        <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
            @foreach($enrollment['items'] as $item)
                <div class="p-4 rounded-2xl border border-slate-800 bg-slate-900/60">
                    <p class="text-sm font-semibold text-white flex items-center gap-2">
                        <i class="fa-solid {{ $item['icon'] }} {{ $item['enrolled'] ? 'text-emerald-400' : 'text-slate-600' }}"></i> {{ $item['name'] }}
                    </p>
                    @if($item['enrolled'])
                        <p class="mt-2 text-xs font-mono text-slate-300">{{ $item['detail'] }}</p>
                        @if($item['since'])<p class="text-[11px] font-mono text-slate-500">Since {{ $item['since'] }}</p>@endif
                    @else
                        <p class="mt-2 text-xs font-mono text-amber-300">Not enrolled</p>
                    @endif
                </div>
            @endforeach
            {{-- Granted by an admin, not a credential: without it the door just needs all three --}}
            <div class="p-4 rounded-2xl border border-slate-800 bg-slate-900/60">
                <p class="text-sm font-semibold text-white flex items-center gap-2">
                    <i class="fa-solid fa-bolt {{ $enrollment['bypass'] ? 'text-emerald-400' : 'text-slate-600' }}"></i> RFID bypass
                </p>
                <p class="mt-2 text-xs font-mono {{ $enrollment['bypass'] ? 'text-emerald-300' : 'text-slate-300' }}">{{ $enrollment['bypass'] ? 'Allowed' : 'Not allowed' }}</p>
                <p class="text-[11px] font-mono text-slate-500">{{ $enrollment['bypass'] ? 'Card only, no fingerprint or PIN' : 'Card, fingerprint and PIN needed' }}</p>
            </div>
        </div>
        <p class="mt-3 text-[11px] text-slate-400">{{ $enrollment['message'] }}</p>
    </section>
@endsection
