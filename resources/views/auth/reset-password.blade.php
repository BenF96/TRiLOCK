@extends('layouts.guest')

@section('title', 'Reset Password')
@section('icon', 'fa-lock')
@section('heading', 'Choose a new password')
@section('subheading', 'Use at least 8 characters.')

@section('content')
    <form method="POST" action="{{ route('password.update') }}" class="space-y-5">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">

        <div>
            <label for="email" class="block text-xs font-semibold text-slate-300 uppercase tracking-wider mb-2">Account Email</label>
            <input type="email" name="email" id="email" value="{{ old('email', $email) }}" required
                   class="w-full px-4 py-3 bg-[#090c21]/90 border border-slate-800 rounded-xl text-white placeholder-slate-500 text-sm focus:outline-none focus:border-cyan-500 focus:ring-1 focus:ring-cyan-500 transition">
        </div>

        <div>
            <label for="password" class="block text-xs font-semibold text-slate-300 uppercase tracking-wider mb-2">New Password</label>
            <div class="relative">
                <input type="password" name="password" id="password" placeholder="••••••••" required minlength="8" autocomplete="new-password" autofocus
                       class="w-full pl-4 pr-11 py-3 bg-[#090c21]/90 border border-slate-800 rounded-xl text-white placeholder-slate-500 text-sm focus:outline-none focus:border-cyan-500 focus:ring-1 focus:ring-cyan-500 transition">
                @include('partials.password-toggle', ['for' => 'password'])
            </div>
        </div>

        <div>
            <label for="password_confirmation" class="block text-xs font-semibold text-slate-300 uppercase tracking-wider mb-2">Confirm New Password</label>
            <div class="relative">
                <input type="password" name="password_confirmation" id="password_confirmation" placeholder="••••••••" required minlength="8" autocomplete="new-password"
                       class="w-full pl-4 pr-11 py-3 bg-[#090c21]/90 border border-slate-800 rounded-xl text-white placeholder-slate-500 text-sm focus:outline-none focus:border-cyan-500 focus:ring-1 focus:ring-cyan-500 transition">
                @include('partials.password-toggle', ['for' => 'password_confirmation'])
            </div>
        </div>

        <button type="submit" class="w-full py-3.5 px-4 bg-linear-to-r from-vermillion-600 to-vermillion-500 hover:from-vermillion-700 hover:to-vermillion-600 text-white font-bold text-sm rounded-xl shadow-lg shadow-vermillion-600/25 transition flex items-center justify-center gap-2 cursor-pointer">
            <span>Reset Password</span>
            <i class="fa-solid fa-check text-xs"></i>
        </button>
    </form>
@endsection
