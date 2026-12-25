<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#17243a">
    <title>Mallow Billing · Subscription billing</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
    <div class="auth-shell">
        <header class="auth-topbar">
            <a class="brand" href="{{ route('home') }}">
                <span class="brand-mark" aria-hidden="true">M</span>
                <span class="brand-copy"><strong>mallow</strong><small>SUBSCRIPTION BILLING</small></span>
            </a>
            <nav class="auth-nav" aria-label="Account">
                <a href="{{ route('merchant.login') }}">Merchant sign in</a>
                <a class="primary-button" href="{{ route('merchant.register') }}">Create a merchant account <span aria-hidden="true">→</span></a>
            </nav>
        </header>

        <main class="landing-main">
            <section class="landing-hero">
                <p class="eyebrow">SUBSCRIPTIONS, USAGE &amp; BILLING</p>
                <h1>Usage-based billing,<br>made clear.</h1>
                <p>Manage plans and customers, meter product usage, and keep every billing cycle on track.</p>
                <div class="landing-actions">
                    <a class="primary-button" href="{{ route('merchant.register') }}">Register your business <span aria-hidden="true">→</span></a>
                    <a class="secondary-button" href="{{ route('merchant.login') }}">Merchant sign in</a>
                </div>
            </section>

            @if ($merchants->isNotEmpty())
                <section class="merchant-directory" aria-labelledby="merchant-directory-heading">
                    <div>
                        <p class="eyebrow">CUSTOMER PORTAL</p>
                        <h2 id="merchant-directory-heading">Already a customer?</h2>
                        <p>Choose your merchant to access your subscription.</p>
                    </div>
                    <ul>
                        @foreach ($merchants as $merchant)
                            <li>
                                <strong>{{ $merchant->name }}</strong>
                                <span>
                                    <a href="{{ route('customer.login', $merchant) }}">Sign in</a>
                                    <a href="{{ route('customer.register', $merchant) }}">Create account</a>
                                </span>
                            </li>
                        @endforeach
                    </ul>
                </section>
            @endif
        </main>
    </div>
</body>
</html>
