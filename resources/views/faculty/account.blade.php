@extends('layouts.faculty')

@section('title', 'My Account')

@section('content')
@php($input = 'w-full px-4 py-2.5 bg-[#090c21]/90 border border-slate-800 rounded-xl text-white text-sm focus:outline-none focus:border-cyan-500 focus:ring-1 focus:ring-cyan-500 transition')
@php($label = 'block text-xs font-semibold text-slate-300 uppercase tracking-wider mb-2')

<section class="max-w-2xl mx-auto p-6 sm:p-8 rounded-3xl glass-card border border-slate-800/80 shadow-2xl">
    <div class="flex items-center justify-between border-b border-slate-800/80 pb-3.5 mb-6">
        <span class="text-[11px] font-bold text-slate-400 uppercase tracking-wider flex items-center gap-2">
            <i class="fa-solid fa-user-gear text-cyan-400"></i> My Account
        </span>
        <a href="{{ route('faculty.dashboard') }}" class="text-xs text-slate-400 hover:text-cyan-400 transition">
            <i class="fa-solid fa-arrow-left text-[10px] mr-1"></i> Back to dashboard
        </a>
    </div>

    <form method="POST" action="{{ route('faculty.account.update') }}" class="space-y-5">
        @csrf
        @method('PUT')

        <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
            <div>
                <label for="first_name" class="{{ $label }}">First Name</label>
                <input id="first_name" name="first_name" value="{{ old('first_name', $user->first_name) }}" required class="{{ $input }}">
            </div>
            <div>
                <label for="middle_name" class="{{ $label }}">Middle Name</label>
                <input id="middle_name" name="middle_name" value="{{ old('middle_name', $user->middle_name) }}" class="{{ $input }}">
            </div>
            <div>
                <label for="last_name" class="{{ $label }}">Last Name</label>
                <input id="last_name" name="last_name" value="{{ old('last_name', $user->last_name) }}" required class="{{ $input }}">
            </div>
        </div>

        <div>
            <label for="email" class="{{ $label }}">Email</label>
            <input id="email" type="email" name="email" value="{{ old('email', $user->email) }}" required class="{{ $input }}">
        </div>

        <div class="pt-4 border-t border-slate-800/80 grid grid-cols-1 sm:grid-cols-2 gap-4">
            <p class="sm:col-span-2 text-xs text-slate-400">Leave the password fields empty to keep your current password. A new password signs you out on your other devices.</p>
            <div>
                <label for="password" class="{{ $label }}">New Password</label>
                <div class="relative">
                    <input id="password" type="password" name="password" minlength="8" autocomplete="new-password" class="{{ $input }} pr-11">
                    @include('partials.password-toggle', ['for' => 'password'])
                </div>
            </div>
            <div>
                <label for="password_confirmation" class="{{ $label }}">Confirm New Password</label>
                <div class="relative">
                    <input id="password_confirmation" type="password" name="password_confirmation" minlength="8" autocomplete="new-password" class="{{ $input }} pr-11">
                    @include('partials.password-toggle', ['for' => 'password_confirmation'])
                </div>
            </div>
        </div>

        <div>
            <label for="current_password" class="{{ $label }}">Current Password</label>
            <div class="relative">
                <input id="current_password" type="password" name="current_password" autocomplete="current-password" class="{{ $input }} pr-11">
                @include('partials.password-toggle', ['for' => 'current_password'])
            </div>
            <p class="mt-1 text-[11px] text-slate-500">Required to change your email or password.</p>
        </div>

        <button type="submit" class="w-full py-3 px-4 bg-linear-to-r from-vermillion-600 to-vermillion-500 hover:from-vermillion-700 hover:to-vermillion-600 text-white font-bold text-sm rounded-xl shadow-lg shadow-vermillion-600/25 transition cursor-pointer">
            Save Changes
        </button>
    </form>
</section>
@endsection
