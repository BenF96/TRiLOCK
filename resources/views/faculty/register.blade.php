@extends('layouts.guest')

@section('title', 'Faculty Registration')
@section('icon', 'fa-user-plus')
@section('heading', 'Faculty Registration')
@section('subheading', 'Create a faculty account. An administrator must approve it before you can sign in.')

@php
    $input = 'w-full px-4 py-3 bg-[#090c21]/90 border border-slate-800 rounded-xl text-white placeholder-slate-500 text-sm focus:outline-none focus:border-cyan-500 focus:ring-1 focus:ring-cyan-500 transition';
    $label = 'block text-xs font-semibold text-slate-300 uppercase tracking-wider mb-2';
@endphp

@section('content')
    <form method="POST" action="{{ route('faculty.register.store') }}" class="space-y-4">
        @csrf

        <div>
            <label for="employee_student_id" class="{{ $label }}">Employee ID</label>
            <input type="text" name="employee_student_id" id="employee_student_id" value="{{ old('employee_student_id') }}"
                   placeholder="e.g. FAC-2026-001" required autofocus maxlength="100" class="{{ $input }}">
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
                <label for="first_name" class="{{ $label }}">First Name</label>
                <input type="text" name="first_name" id="first_name" value="{{ old('first_name') }}" required maxlength="255" class="{{ $input }}">
            </div>
            <div>
                <label for="last_name" class="{{ $label }}">Last Name</label>
                <input type="text" name="last_name" id="last_name" value="{{ old('last_name') }}" required maxlength="255" class="{{ $input }}">
            </div>
        </div>

        <div>
            <label for="middle_name" class="{{ $label }}">Middle Name <span class="normal-case text-slate-500 font-normal">(optional)</span></label>
            <input type="text" name="middle_name" id="middle_name" value="{{ old('middle_name') }}" maxlength="255" class="{{ $input }}">
        </div>

        <div>
            <label for="email" class="{{ $label }}">Email Address</label>
            <input type="email" name="email" id="email" value="{{ old('email') }}" placeholder="you@domain.com" required maxlength="255" class="{{ $input }}">
        </div>

        <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
            <div>
                <label for="password" class="{{ $label }}">Password</label>
                <input type="password" name="password" id="password" required minlength="8" autocomplete="new-password" class="{{ $input }}">
            </div>
            <div>
                <label for="password_confirmation" class="{{ $label }}">Confirm Password</label>
                <input type="password" name="password_confirmation" id="password_confirmation" required minlength="8" autocomplete="new-password" class="{{ $input }}">
            </div>
        </div>
        <p class="text-[11px] text-slate-500 -mt-1">At least 8 characters, with letters and numbers.</p>

        <label class="flex items-start gap-2.5 text-xs text-slate-300 leading-relaxed cursor-pointer">
            <input type="checkbox" name="accept_terms" value="1" {{ old('accept_terms') ? 'checked' : '' }} required
                   class="mt-0.5 w-4 h-4 rounded border-slate-700 bg-slate-900 accent-cyan-500">
            <span>
                I agree to the <a href="{{ route('legal.terms') }}" target="_blank" class="text-cyan-400 hover:text-cyan-300 underline">Terms &amp; Conditions</a>
                and the <a href="{{ route('legal.privacy') }}" target="_blank" class="text-cyan-400 hover:text-cyan-300 underline">Privacy Policy</a>,
                including the recording of door access attempts and camera snapshots.
            </span>
        </label>

        <button type="submit" class="w-full py-3.5 px-4 bg-linear-to-r from-vermillion-600 to-vermillion-500 hover:from-vermillion-700 hover:to-vermillion-600 text-white font-bold text-sm rounded-xl shadow-lg shadow-vermillion-600/25 transition flex items-center justify-center gap-2 cursor-pointer">
            <span>Submit Registration</span>
            <i class="fa-solid fa-paper-plane text-xs"></i>
        </button>
    </form>
@endsection
