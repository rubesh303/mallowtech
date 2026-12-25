<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#17243a">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Customer portal · {{ $customer->merchant->name }}</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
    <div class="auth-shell customer-portal" data-customer-portal
        data-account-url="{{ url('/api/customer/account') }}"
        data-subscribe-url="{{ url('/api/customer/subscription') }}"
        data-change-plan-url="{{ url('/api/customer/subscription/change-plan') }}">
        <header class="auth-topbar">
            <a class="brand" href="{{ route('customer.dashboard') }}">
                <span class="brand-mark" aria-hidden="true">M</span>
                <span class="brand-copy"><strong>mallow</strong><small>CUSTOMER PORTAL</small></span>
            </a>
            <form class="portal-logout" method="post" action="{{ route('customer.logout') }}">
                @csrf
                <button class="secondary-button" type="submit">Sign out</button>
            </form>
        </header>

        <main class="customer-main">
            <section class="customer-welcome">
                <p class="eyebrow">{{ $customer->merchant->name }} · CUSTOMER PORTAL</p>
                <h1>Welcome, {{ $customer->name }}</h1>
                <p>{{ $customer->email }} <span aria-hidden="true">·</span> Manage your plan and keep track of usage.</p>
            </section>

            <div class="customer-portal-grid">
                <section class="customer-portal-card">
                    <div class="customer-section-heading">
                        <div>
                            <p class="eyebrow">YOUR SUBSCRIPTION</p>
                            <h2>{{ $subscription ? 'Current plan' : 'Choose a plan' }}</h2>
                        </div>
                        @if ($subscription)
                            <span class="subscription-status"><i></i> Active</span>
                        @endif
                    </div>

                    @if ($subscription && $currentPlanPeriod)
                        <div class="current-plan">
                            <strong>{{ $currentPlanPeriod->plan_name }}</strong>
                            <span>{{ $subscription->billing_cycle === 'ten_minutes' ? 'Every 10 minutes' : ucfirst($subscription->billing_cycle) }} billing · ₹{{ number_format($currentPlanPeriod->base_price_cents / 100, 2) }} base</span>
                        </div>
                        <dl class="subscription-facts">
                            <div><dt>Included units</dt><dd>{{ number_format($currentPlanPeriod->included_units) }}</dd></div>
                            <div><dt>Usage this cycle</dt><dd id="portal-usage">Loading…</dd></div>
                            <div>
                                <dt>Cycle ends</dt>
                                <dd>
                                    @if ($subscription->billing_cycle === 'ten_minutes')
                                        {{ $subscription->current_period_end->format('M j, Y g:i:s A T') }}
                                    @else
                                        {{ $subscription->current_period_end->format('M j, Y') }}
                                    @endif
                                </dd>
                            </div>
                        </dl>
                        <form class="portal-plan-form" id="change-plan-form">
                            <label for="portal-plan-id">Change plan</label>
                            <select id="portal-plan-id" name="plan_id" required>
                                <option value="">Choose a plan</option>
                                @foreach ($plans as $plan)
                                    <option value="{{ $plan->id }}" @selected($currentPlanPeriod->plan_id === $plan->id)>
                                        {{ $plan->name }} — ₹{{ number_format($plan->base_price_cents / 100, 2) }} / {{ $plan->billing_cycle === 'ten_minutes' ? '10 min' : $plan->billing_cycle }}
                                    </option>
                                @endforeach
                            </select>
                            <p class="portal-hint">Choose another plan at any time. Same-cycle changes take effect now and are prorated on the cycle-end invoice. Changing billing cycles closes and invoices the current cycle immediately, then starts the new cycle.</p>
                            <button class="primary-button" type="submit" @disabled($plans->count() < 2)>Update plan <span aria-hidden="true">→</span></button>
                        </form>
                    @else
                        <p class="portal-description">Select a plan to start your subscription. You can change to another plan during the billing cycle.</p>
                        <form class="portal-plan-form" id="subscribe-form">
                            <label for="portal-plan-id">Available plans</label>
                            <select id="portal-plan-id" name="plan_id" required>
                                <option value="">Choose a plan</option>
                                @foreach ($plans as $plan)
                                    <option value="{{ $plan->id }}">
                                        {{ $plan->name }} — ₹{{ number_format($plan->base_price_cents / 100, 2) }} / {{ $plan->billing_cycle === 'ten_minutes' ? '10 min' : $plan->billing_cycle }}
                                        · {{ number_format($plan->included_units) }} units included
                                    </option>
                                @endforeach
                            </select>
                            @if ($plans->isEmpty())
                                <p class="portal-hint">There are no plans available yet. Please contact {{ $customer->merchant->name }}.</p>
                            @endif
                            <button class="primary-button" type="submit" @disabled($plans->isEmpty())>Subscribe <span aria-hidden="true">→</span></button>
                        </form>
                    @endif
                    <p class="portal-feedback" id="portal-feedback" role="status" aria-live="polite" hidden></p>
                </section>

                <aside class="customer-portal-card portal-help-card">
                    <p class="eyebrow">HOW BILLING WORKS</p>
                    <h2>Clear, usage-based billing</h2>
                    <p>Your subscription includes the units shown in your plan. Additional usage is billed at your plan’s overage rate.</p>
                    <p>The base plan charge is prorated for the time each plan is active during this billing cycle. Usage is recorded automatically when you use the service.</p>
                </aside>
            </div>

            <div class="customer-data-grid">
                <section class="customer-portal-card">
                    <div class="customer-section-heading">
                        <div>
                            <p class="eyebrow">METERED USAGE</p>
                            <h2>Daily usage</h2>
                        </div>
                        <span class="portal-data-caption">Last 30 days</span>
                    </div>
                    <p class="portal-data-description">Usage totals update after the queued aggregation job processes new events.</p>
                    <div class="portal-table-scroll">
                        <table class="portal-data-table">
                            <thead><tr><th scope="col">Date</th><th scope="col">Units</th></tr></thead>
                            <tbody id="customer-daily-usage">
                                <tr><td colspan="2" class="portal-empty-row">Loading usage…</td></tr>
                            </tbody>
                        </table>
                    </div>
                </section>

                <section class="customer-portal-card">
                    <div class="customer-section-heading">
                        <div>
                            <p class="eyebrow">BILLING</p>
                            <h2>Invoice history</h2>
                        </div>
                        <span class="portal-data-caption">Latest 12</span>
                    </div>
                    <div class="invoice-history" id="customer-invoices" aria-live="polite">
                        <p class="portal-empty-row">Loading invoices…</p>
                    </div>
                </section>
            </div>
        </main>
    </div>
</body>
</html>
