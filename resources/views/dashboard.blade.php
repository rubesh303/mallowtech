<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#17243a">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $selectedMerchant?->name ?? 'Merchant dashboard' }} · Mallow Billing</title>
    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body>
    <div class="app-shell" data-dashboard-root data-merchant-id="{{ $selectedMerchant?->id }}">
        <header class="topbar">
            <a class="brand" href="/" aria-label="Mallow Billing home">
                <span class="brand-mark" aria-hidden="true">M</span>
                <span class="brand-copy">
                    <strong>mallow</strong>
                    <small>SUBSCRIPTION BILLING</small>
                </span>
            </a>
            <div class="topbar-heading">
                <span class="topbar-title">Merchant dashboard</span>
                <span class="topbar-caption">Usage, plans &amp; recurring revenue</span>
            </div>
            @if ($selectedMerchant)
                <div class="merchant-switcher">
                    <label for="merchant-select">Workspace</label>
                    <select id="merchant-select" aria-label="Select merchant">
                        @foreach ($merchants as $merchant)
                            <option value="{{ $merchant->id }}" @selected($selectedMerchant->id === $merchant->id)>
                                {{ $merchant->name }}
                            </option>
                        @endforeach
                    </select>
                </div>
            @else
                <span class="topbar-note">MULTI-TENANT BILLING</span>
            @endif
            @if ($selectedMerchant)
                <form class="logout-form" method="post" action="{{ route('merchant.logout') }}">
                    @csrf
                    <button type="submit">Sign out</button>
                </form>
            @endif
        </header>

        <main class="dashboard-main">
            @if ($selectedMerchant)
                <div class="page-heading">
                    <div>
                        <p class="eyebrow">MERCHANT OVERVIEW</p>
                        <h1>{{ $selectedMerchant->name }}</h1>
                        <p class="page-subtitle">A clear view of usage and subscription health.</p>
                    </div>
                    <div class="page-heading-right">
                        <div class="updated-label" id="updated-at" aria-live="polite">
                            <span class="status-dot"></span>
                            <span>Loading live data</span>
                        </div>
                        <div class="quick-actions">
                            <button
                                class="secondary-button"
                                id="toggle-plan-form"
                                type="button"
                                aria-expanded="false"
                                aria-controls="plan-form-panel"
                            >+ Create plan</button>
                            <button
                                class="primary-button"
                                id="toggle-subscription-form"
                                type="button"
                                aria-expanded="false"
                                aria-controls="subscription-form-panel"
                            >Subscribe customer <span aria-hidden="true">→</span></button>
                        </div>
                        <div class="customer-portal-links">
                            <span>Customer access:</span>
                            <a href="{{ route('customer.register', $selectedMerchant) }}">Register</a>
                            <a href="{{ route('customer.login', $selectedMerchant) }}">Sign in</a>
                        </div>
                    </div>
                </div>

                <div class="dashboard-error" id="dashboard-error" role="alert" hidden></div>

                <div class="management-forms" id="management-forms" hidden>
                    <section class="panel management-panel" id="plan-form-panel" aria-labelledby="plan-form-heading" hidden>
                        <div class="management-panel-heading">
                            <div>
                                <p class="eyebrow">MERCHANT SETUP</p>
                                <h2 id="plan-form-heading">Create a plan</h2>
                            </div>
                            <span class="management-badge">Pricing in INR</span>
                        </div>
                        <form id="create-plan-form">
                            <div class="management-field-grid">
                                <div class="management-field">
                                    <label for="new-plan-name">Plan name</label>
                                    <input id="new-plan-name" name="name" type="text" maxlength="255" placeholder="e.g. Growth" required>
                                </div>
                                <div class="management-field">
                                    <label for="new-plan-cycle">Billing cycle</label>
                                    <select id="new-plan-cycle" name="billing_cycle" required>
                                        @if (app()->environment('local', 'testing'))
                                            <option value="ten_minutes">Every 10 minutes (test only)</option>
                                        @endif
                                        <option value="daily">Daily</option>
                                        <option value="weekly">Weekly</option>
                                        <option value="monthly">Monthly</option>
                                        <option value="yearly">Yearly</option>
                                    </select>
                                </div>
                                <div class="management-field">
                                    <label for="new-plan-price">Base price (₹)</label>
                                    <input id="new-plan-price" name="base_price" type="number" min="0" step="0.01" inputmode="decimal" placeholder="0.00" required>
                                </div>
                                <div class="management-field">
                                    <label for="new-plan-included">Included usage units</label>
                                    <input id="new-plan-included" name="included_units" type="number" min="0" step="1" inputmode="numeric" placeholder="e.g. 50000" required>
                                </div>
                                <div class="management-field">
                                    <label for="new-plan-overage">Overage rate (₹ / unit)</label>
                                    <input id="new-plan-overage" name="overage_rate" type="number" min="0" step="0.01" inputmode="decimal" placeholder="0.00" required>
                                </div>
                            </div>
                            <div class="management-form-footer">
                                <p class="management-feedback" id="plan-form-feedback" role="status" aria-live="polite" hidden></p>
                                <button class="primary-button management-submit" type="submit">Save plan <span aria-hidden="true">→</span></button>
                            </div>
                        </form>
                    </section>

                    <section class="panel management-panel" id="subscription-form-panel" aria-labelledby="subscription-form-heading" hidden>
                        <div class="management-panel-heading">
                            <div>
                                <p class="eyebrow">SUBSCRIPTION SETUP</p>
                                <h2 id="subscription-form-heading">Subscribe a customer</h2>
                            </div>
                            <span class="management-badge">Starts this billing period</span>
                        </div>
                        <form id="create-subscription-form">
                            <div class="management-field-grid subscription-fields">
                                <div class="management-field">
                                    <label for="subscription-customer">Customer</label>
                                    <select id="subscription-customer" name="customer_id" required>
                                        <option value="">Loading customers…</option>
                                    </select>
                                </div>
                                <div class="management-field">
                                    <label for="subscription-plan">Plan</label>
                                    <select id="subscription-plan" name="plan_id" required>
                                        <option value="">Loading plans…</option>
                                    </select>
                                </div>
                            </div>
                            <p class="management-hint" id="subscription-form-hint">Choose a registered customer and one of this merchant’s plans.</p>
                            <div class="management-form-footer">
                                <p class="management-feedback" id="subscription-form-feedback" role="status" aria-live="polite" hidden></p>
                                <button class="primary-button management-submit" id="create-subscription-submit" type="submit">Create subscription <span aria-hidden="true">→</span></button>
                            </div>
                        </form>
                    </section>
                </div>

                <section class="metric-grid" aria-label="Current cycle summary">
                    <article class="metric-card metric-usage">
                        <div class="metric-topline">
                            <span class="metric-label">Current cycle usage</span>
                            <span class="metric-icon" aria-hidden="true">↗</span>
                        </div>
                        <strong class="metric-value" id="cycle-usage">—</strong>
                        <div class="usage-meter" aria-hidden="true"><span id="usage-meter-fill"></span></div>
                        <span class="metric-footnote" id="usage-percent">Included allowance</span>
                    </article>
                    <article class="metric-card metric-revenue">
                        <div class="metric-topline">
                            <span class="metric-label">Projected overage revenue</span>
                            <span class="metric-icon" aria-hidden="true">₹</span>
                        </div>
                        <strong class="metric-value" id="projected-revenue">—</strong>
                        <span class="metric-footnote">Forecast for active billing cycles</span>
                    </article>
                    <article class="metric-card metric-plan">
                        <div class="metric-topline">
                            <span class="metric-label">Most popular active plan</span>
                            <span class="metric-icon" aria-hidden="true">◇</span>
                        </div>
                        <strong class="metric-value metric-value-plan" id="active-plan">—</strong>
                        <span class="metric-footnote">Across active subscriptions</span>
                    </article>
                </section>

                <div class="content-grid">
                    <div class="main-column">
                        <section class="panel customers-panel" aria-labelledby="customers-heading">
                            <div class="panel-heading">
                                <div>
                                    <p class="eyebrow">CUSTOMER ACTIVITY</p>
                                    <h2 id="customers-heading">Top customers by usage</h2>
                                </div>
                                <div class="customer-panel-actions">
                                    <span class="period-chip">This cycle</span>
                                    <button
                                        class="add-customer-button"
                                        id="toggle-customer-form"
                                        type="button"
                                        aria-expanded="false"
                                        aria-controls="customer-registration"
                                    >+ Add customer</button>
                                </div>
                            </div>
                            <div class="customer-registration" id="customer-registration" hidden>
                                <form id="customer-registration-form">
                                    <div class="customer-registration-fields">
                                        <div class="customer-field">
                                            <label for="new-customer-name">Customer name</label>
                                            <input id="new-customer-name" name="name" type="text" maxlength="255" autocomplete="name" required>
                                        </div>
                                        <div class="customer-field">
                                            <label for="new-customer-email">Email address</label>
                                            <input id="new-customer-email" name="email" type="email" maxlength="255" autocomplete="email" required>
                                        </div>
                                    </div>
                                    <div class="customer-registration-footer">
                                        <p class="customer-feedback" id="customer-registration-feedback" role="status" aria-live="polite" hidden></p>
                                        <button class="primary-button customer-submit-button" type="submit">Register customer <span aria-hidden="true">→</span></button>
                                    </div>
                                </form>
                            </div>
                            <div class="table-wrap">
                                <table>
                                    <thead>
                                        <tr>
                                            <th scope="col">Customer</th>
                                            <th scope="col">Usage</th>
                                            <th scope="col">Allowance used</th>
                                        </tr>
                                    </thead>
                                    <tbody id="top-customers">
                                        <tr><td colspan="3" class="table-message">Loading customer usage…</td></tr>
                                    </tbody>
                                </table>
                            </div>
                            <p class="panel-footnote">Top 5 by usage, highest first</p>
                        </section>

                        <section class="panel trend-panel" aria-labelledby="trend-heading">
                            <div class="panel-heading">
                                <div>
                                    <p class="eyebrow">USAGE ANALYTICS</p>
                                    <h2 id="trend-heading">Daily usage trend</h2>
                                </div>
                                <span class="period-chip">Last 30 days</span>
                            </div>
                            <div class="chart-legend">
                                <span><i></i> Units per day</span>
                                <span id="trend-total">—</span>
                            </div>
                            <div class="chart-wrap">
                                <svg id="usage-chart" viewBox="0 0 720 220" role="img" aria-label="Daily usage over the last 30 days"></svg>
                            </div>
                            <div class="chart-dates">
                                <span id="trend-start">—</span>
                                <span>Daily total usage</span>
                                <span id="trend-end">—</span>
                            </div>
                        </section>
                    </div>

                    <aside class="side-column">
                        <section class="panel risk-panel" aria-labelledby="risk-heading">
                            <div class="panel-heading">
                                <div>
                                    <p class="eyebrow">RETENTION WATCH</p>
                                    <h2 id="risk-heading">Churn risk</h2>
                                </div>
                                <span class="risk-count" id="risk-count">0</span>
                            </div>
                            <p class="panel-description">Customers whose usage dropped more than 50% month over month.</p>
                            <ul class="risk-list" id="churn-risk">
                                <li class="list-message">Checking customer trends…</li>
                            </ul>
                        </section>

                        <section class="panel system-panel" aria-labelledby="system-heading">
                            <div class="panel-heading">
                                <div>
                                    <p class="eyebrow">PLATFORM</p>
                                    <h2 id="system-heading">System status</h2>
                                </div>
                                <span class="system-status"><i></i> Operational</span>
                            </div>
                            <ul class="system-list">
                                <li><span class="system-bullet"></span><span>Plan pricing cache <strong>10 min TTL</strong></span></li>
                                <li><span class="system-bullet"></span><span>Usage aggregation <strong>queued · 1k events/batch</strong></span></li>
                                <li><span class="system-bullet"></span><span>Usage endpoint <strong>rate-limited</strong></span></li>
                                <li><span class="system-bullet"></span><span>API rate limit <strong>120 req/min per IP</strong></span></li>
                            </ul>
                            <p class="system-note">Dashboard metrics refresh as queued usage is aggregated.</p>
                        </section>
                    </aside>
                </div>
                <footer class="dashboard-footer">
                    <span>Billing amounts shown in INR</span>
                    <span>Usage data is eventually consistent</span>
                </footer>
            @else
                <p class="dashboard-error" role="alert">This account does not have an owned merchant workspace.</p>
            @endif
        </main>
    </div>
</body>
</html>
