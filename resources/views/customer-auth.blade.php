<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#17243a">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $mode === 'register' ? 'Create customer account' : 'Customer sign in' }} · {{ $merchant->name }}</title>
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
                <p class="eyebrow">{{ $merchant->name }}</p>
                <h1>{{ $mode === 'register' ? 'Create your customer account' : 'Customer sign in' }}</h1>
                <p class="auth-description">{{ $mode === 'register' ? 'Register to choose a plan and manage your subscription.' : 'Sign in to view your usage and manage your subscription.' }}</p>

                <form class="auth-form" method="post" action="{{ $mode === 'register' ? route('customer.register.submit', $merchant) : route('customer.login.submit', $merchant) }}">
                    @csrf
                    @if ($mode === 'register')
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
                    <button class="primary-button auth-submit" type="submit">{{ $mode === 'register' ? 'Create customer account' : 'Sign in' }} <span aria-hidden="true">→</span></button>
                </form>

                <p class="auth-switch">
                    @if ($mode === 'register')
                        Already registered? <a href="{{ route('customer.login', $merchant) }}">Sign in</a>
                    @else
                        Need an account? <a href="{{ route('customer.register', $merchant) }}">Register</a>
                    @endif
                </p>
            </section>
        </main>
    </div>
</body>
</html>
