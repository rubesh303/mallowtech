<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#17243a">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $mode === 'register' ? 'Create merchant account' : 'Merchant sign in' }} · Mallow Billing</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
    <div class="auth-shell">
        <header class="auth-topbar">
            <a class="brand" href="{{ route('home') }}">
                <span class="brand-mark" aria-hidden="true">M</span>
                <span class="brand-copy"><strong>mallow</strong><small>SUBSCRIPTION BILLING</small></span>
            </a>
            <a class="auth-back-link" href="{{ route('home') }}">Back to home</a>
        </header>
        <main class="auth-card-wrap">
            <section class="auth-card">
                <p class="eyebrow">MERCHANT WORKSPACE</p>
                <h1>{{ $mode === 'register' ? 'Create your account' : 'Welcome back' }}</h1>
                <p class="auth-description">{{ $mode === 'register' ? 'Set up your business workspace to manage plans, customers, and billing.' : 'Sign in to manage your subscriptions and usage.' }}</p>

                <form class="auth-form" method="post" action="{{ $mode === 'register' ? route('merchant.register.submit') : route('merchant.login.submit') }}">
                    @csrf
                    @if ($mode === 'register')
                        <label for="merchant-name">Business name</label>
                        <input id="merchant-name" name="merchant_name" value="{{ old('merchant_name') }}" maxlength="255" autocomplete="organization" required>
                        @error('merchant_name')<p class="field-error">{{ $message }}</p>@enderror
                        <label for="name">Your name</label>
                        <input id="name" name="name" value="{{ old('name') }}" maxlength="255" autocomplete="name" required>
                        @error('name')<p class="field-error">{{ $message }}</p>@enderror
                    @endif
                    <label for="email">Email address</label>
                    <input id="email" name="email" type="email" value="{{ old('email') }}" maxlength="255" autocomplete="email" required>
                    @error('email')<p class="field-error">{{ $message }}</p>@enderror
                    <label for="password">Password</label>
                    <input id="password" name="password" type="password" autocomplete="{{ $mode === 'register' ? 'new-password' : 'current-password' }}" required>
                    @error('password')<p class="field-error">{{ $message }}</p>@enderror
                    @if ($mode === 'register')
                        <label for="password-confirmation">Confirm password</label>
                        <input id="password-confirmation" name="password_confirmation" type="password" autocomplete="new-password" required>
                    @endif
                    <button class="primary-button auth-submit" type="submit">{{ $mode === 'register' ? 'Create workspace' : 'Sign in' }} <span aria-hidden="true">→</span></button>
                </form>

                <p class="auth-switch">
                    @if ($mode === 'register')
                        Already have an account? <a href="{{ route('merchant.login') }}">Sign in</a>
                    @else
                        New to Mallow Billing? <a href="{{ route('merchant.register') }}">Create an account</a>
                    @endif
                </p>
            </section>
        </main>
    </div>
</body>
</html>
