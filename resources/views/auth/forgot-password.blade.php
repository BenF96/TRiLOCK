@extends('layouts.guest')

@section('title', 'Forgot Password')
@section('icon', 'fa-key')
@section('heading', 'Forgot your password?')
@section('subheading', 'Enter your administrator or faculty email and we\'ll send you a link to reset it.')

@section('content')
    <form method="POST" action="{{ route('password.email') }}" class="space-y-5">
        @csrf

        <div>
            <label for="email" class="block text-xs font-semibold text-slate-300 uppercase tracking-wider mb-2">Account Email</label>
            <div class="relative group">
                <span class="absolute inset-y-0 left-0 flex items-center pl-4 text-slate-500 group-focus-within:text-cyan-400 transition">
                    <i class="fa-regular fa-envelope text-sm"></i>
                </span>
                <input type="email" name="email" id="email" value="{{ old('email') }}" placeholder="you@domain.com" required autofocus
                       class="w-full pl-11 pr-4 py-3 bg-[#090c21]/90 border border-slate-800 rounded-xl text-white placeholder-slate-500 text-sm focus:outline-none focus:border-cyan-500 focus:ring-1 focus:ring-cyan-500 transition">
            </div>
        </div>

        <button type="submit" class="w-full py-3.5 px-4 bg-linear-to-r from-vermillion-600 to-vermillion-500 hover:from-vermillion-700 hover:to-vermillion-600 text-white font-bold text-sm rounded-xl shadow-lg shadow-vermillion-600/25 transition flex items-center justify-center gap-2 cursor-pointer">
            <span>Send Reset Link</span>
            <i class="fa-solid fa-paper-plane text-xs"></i>
        </button>
    </form>
@endsection
