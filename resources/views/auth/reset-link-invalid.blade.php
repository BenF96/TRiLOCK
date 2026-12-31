@extends('layouts.guest')

@section('title', 'Link No Longer Works')
@section('icon', 'fa-link-slash')
@section('heading', 'This link no longer works')
@section('subheading', 'It has expired, was already used, or a newer link was sent.')

@section('content')
    <div class="space-y-5 text-sm text-slate-300">
        <p>Only the newest link works. Check your inbox for a later email and open the link in that one.</p>
        <p>No newer email? Request a new link, then use only that one.</p>

        <a href="{{ route('password.request') }}" class="w-full py-3.5 px-4 bg-linear-to-r from-vermillion-600 to-vermillion-500 hover:from-vermillion-700 hover:to-vermillion-600 text-white font-bold text-sm rounded-xl shadow-lg shadow-vermillion-600/25 transition flex items-center justify-center gap-2">
            <span>Request a new link</span>
            <i class="fa-solid fa-paper-plane text-xs"></i>
        </a>
    </div>
@endsection
