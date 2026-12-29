@extends('layouts.faculty')

@section('title', 'My Camera Feed')

@section('content')
<div x-data="facultyFeed(@js(route('faculty.camera')), @js($items))" class="space-y-6">
    <div x-show="sessionExpired" x-cloak class="p-4 rounded-2xl border text-sm bg-amber-950/60 border-amber-500/40 text-amber-200">
        <i class="fa-solid fa-triangle-exclamation mr-1"></i>
        Your session has ended. <a href="{{ route('login') }}" class="underline font-semibold">Sign in again</a> to see new entries.
    </div>

    <section class="p-6 rounded-3xl glass-card border border-slate-800/80 shadow-xl">
        <h3 class="text-[11px] font-bold text-slate-400 uppercase tracking-wider flex items-center gap-2 mb-4">
            <i class="fa-solid fa-camera text-teal-400"></i> My Camera Feed
        </h3>
        <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
            <template x-for="c in items" :key="c.id">
                <a :href="c.url" target="_blank" rel="noopener" x-data="{ failed: false }" title="Open full size"
                   class="block rounded-2xl overflow-hidden border border-slate-800 bg-slate-900 hover:border-cyan-500/40 transition">
                    <img x-show="!failed" :src="c.url" x-on:error="failed = true" loading="lazy" alt="Door camera photo" class="w-full h-32 object-cover">
                    <div x-show="failed" x-cloak class="w-full h-32 flex items-center justify-center text-[11px] text-slate-500">Photo unavailable</div>
                    <div class="p-3 text-[11px] font-mono">
                        <p class="font-bold" :class="c.granted ? 'text-emerald-300' : 'text-rose-300'" x-text="c.granted ? 'Entry' : ('Denied' + (c.reason ? ': ' + c.reason : ''))"></p>
                        <p class="text-slate-300" x-text="c.date + ' ' + c.at"></p>
                        <p class="text-slate-500" x-text="c.door ?? ''"></p>
                    </div>
                </a>
            </template>
        </div>
        <p x-show="items.length === 0" x-cloak class="py-6 text-center text-xs text-slate-500">No photos yet. One appears here when your card, fingerprint or PIN is used at the door.</p>
        <p class="mt-3 text-[11px] text-slate-500">Only attempts made with your own credentials are shown. If a photo isn't you, tell an administrator right away.</p>
    </section>
</div>
@endsection

@include('faculty.feed-script')
