<?php

namespace Tests\Feature;

use App\Jobs\AggregateUsage;
use App\Models\Customer;
use App\Models\CustomerApiToken;
use App\Models\Invoice;
use App\Models\Merchant;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\UsageDaily;
use App\Models\UsageEvent;
use App\Models\User;
use App\Services\InvoiceGenerator;
use App\Services\SubscriptionManager;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class UsageBillingTest extends TestCase
{
    use RefreshDatabase;

    public function test_usage_endpoint_is_idempotent_and_rejects_key_reuse_with_different_data(): void
    {
        Carbon::setTestNow('2026-12-22 10:00:00');
        try {
            $merchant = Merchant::query()->create(['name' => 'Tenant']);
            $customer = Customer::query()->create([
                'merchant_id' => $merchant->id,
                'name' => 'Customer',
                'email' => 'customer@example.test',
                'password' => 'customer-password',
            ]);
            $plan = Plan::query()->create([
                'merchant_id' => $merchant->id,
                'name' => 'Monthly',
                'base_price_cents' => 1000,
                'billing_cycle' => 'monthly',
                'included_units' => 100,
                'overage_rate_cents' => 5,
            ]);
            $subscription = Subscription::query()->create([
                'merchant_id' => $merchant->id,
                'customer_id' => $customer->id,
                'billing_cycle' => 'monthly',
                'status' => 'active',
                'current_period_start' => '2026-12-01 00:00:00',
                'current_period_end' => '2027-01-01 00:00:00',
            ]);
            $period = $subscription->periods()->create([
                'merchant_id' => $merchant->id,
                'customer_id' => $customer->id,
                'plan_id' => $plan->id,
                'plan_name' => $plan->name,
                'base_price_cents' => $plan->base_price_cents,
                'included_units' => $plan->included_units,
                'overage_rate_cents' => $plan->overage_rate_cents,
                'starts_at' => '2026-12-01 00:00:00',
            ]);
            $payload = [
                'idempotency_key' => 'request-123',
                'occurred_at' => '2026-12-22 09:00:00',
                'quantity' => 4,
            ];

            $otherMerchant = Merchant::query()->create(['name' => 'Other Tenant']);
            $this->postJson("/api/merchants/{$otherMerchant->id}/customers/login", [
                'email' => 'customer@example.test',
                'password' => 'customer-password',
            ])->assertUnauthorized();

            $login = $this->postJson("/api/merchants/{$merchant->id}/customers/login", [
                'email' => 'customer@example.test',
                'password' => 'customer-password',
                'device_name' => 'Postman',
            ])->assertOk()->assertJsonPath('token_type', 'Bearer');
            $token = $login->json('access_token');
            $headers = ['Authorization' => 'Bearer '.$token];
            $this->assertDatabaseHas('customer_api_tokens', [
                'customer_id' => $customer->id,
                'name' => 'Postman',
                'token_hash' => hash('sha256', $token),
            ]);

            $this->postJson('/api/usage', array_merge($payload, ['customer_id' => $customer->id]), $headers)
                ->assertUnprocessable();
            $this->postJson('/api/usage', $payload, $headers)->assertCreated()->assertJson(['accepted' => true]);
            $this->postJson('/api/usage', $payload, $headers)->assertOk()->assertJson(['duplicate' => true]);
            $this->postJson('/api/usage', array_merge($payload, ['quantity' => 5]), $headers)->assertStatus(409);

            $this->assertSame(1, UsageEvent::query()->count());
            $this->assertSame($period->id, UsageEvent::query()->first()->subscription_period_id);

            $this->deleteJson('/api/customer/token', [], $headers)->assertOk()->assertJson(['revoked' => true]);
            $this->postJson('/api/usage', $payload, $headers)->assertUnauthorized();

            $expiredLogin = $this->postJson("/api/merchants/{$merchant->id}/customers/login", [
                'email' => 'customer@example.test',
                'password' => 'customer-password',
            ])->assertOk();
            $expiredToken = $expiredLogin->json('access_token');
            CustomerApiToken::query()
                ->where('token_hash', hash('sha256', $expiredToken))
                ->firstOrFail()
                ->update(['expires_at' => now()->subSecond()]);
            $this->postJson('/api/usage', $payload, ['Authorization' => 'Bearer '.$expiredToken])
                ->assertUnauthorized();
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_customer_registration_is_scoped_to_merchant_and_email_is_unique_per_merchant(): void
    {
        $owner = User::factory()->create();
        $otherOwner = User::factory()->create();
        $firstMerchant = Merchant::query()->create(['name' => 'First Tenant', 'owner_user_id' => $owner->id]);
        $secondMerchant = Merchant::query()->create(['name' => 'Second Tenant', 'owner_user_id' => $otherOwner->id]);

        $this->actingAs($owner, 'web');
        $this->postJson("/api/merchants/{$firstMerchant->id}/customers", [
            'name' => 'Customer One',
            'email' => 'person@example.test',
            'merchant_id' => $secondMerchant->id,
        ])
            ->assertCreated()
            ->assertJsonPath('merchant_id', $firstMerchant->id);

        $this->actingAs($otherOwner, 'web')->postJson("/api/merchants/{$secondMerchant->id}/customers", [
            'name' => 'Customer Two',
            'email' => 'person@example.test',
        ])->assertCreated()->assertJsonPath('merchant_id', $secondMerchant->id);

        $this->actingAs($owner, 'web')->postJson("/api/merchants/{$firstMerchant->id}/customers", [
            'name' => 'Duplicate',
            'email' => 'person@example.test',
        ])->assertUnprocessable();

        $this->assertSame(2, Customer::query()->count());
    }

    public function test_customer_and_plan_lists_are_limited_to_the_requested_merchant(): void
    {
        $owner = User::factory()->create();
        $firstMerchant = Merchant::query()->create(['name' => 'First Tenant', 'owner_user_id' => $owner->id]);
        $secondMerchant = Merchant::query()->create(['name' => 'Second Tenant']);

        foreach ([$firstMerchant, $secondMerchant] as $index => $merchant) {
            Plan::query()->create([
                'merchant_id' => $merchant->id,
                'name' => "Plan {$index}",
                'base_price_cents' => 1000,
                'billing_cycle' => 'monthly',
                'included_units' => 100,
                'overage_rate_cents' => 5,
            ]);
            Customer::query()->create([
                'merchant_id' => $merchant->id,
                'name' => "Customer {$index}",
                'email' => "customer{$index}@example.test",
            ]);
        }

        $this->actingAs($owner, 'web');
        $this->getJson("/api/merchants/{$firstMerchant->id}/plans")
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.name', 'Plan 0');
        $this->getJson("/api/merchants/{$firstMerchant->id}/customers")
            ->assertOk()
            ->assertJsonCount(1)
            ->assertJsonPath('0.name', 'Customer 0');
    }

    public function test_subscription_creation_requires_the_customer_and_plan_from_the_same_merchant(): void
    {
        $owner = User::factory()->create();
        $merchant = Merchant::query()->create(['name' => 'Tenant', 'owner_user_id' => $owner->id]);
        $otherMerchant = Merchant::query()->create(['name' => 'Other Tenant']);
        $customer = Customer::query()->create([
            'merchant_id' => $merchant->id,
            'name' => 'Customer',
            'email' => 'customer@example.test',
        ]);
        $plan = Plan::query()->create([
            'merchant_id' => $merchant->id,
            'name' => 'Growth',
            'base_price_cents' => 1000,
            'billing_cycle' => 'monthly',
            'included_units' => 100,
            'overage_rate_cents' => 5,
        ]);
        $otherCustomer = Customer::query()->create([
            'merchant_id' => $otherMerchant->id,
            'name' => 'Other Customer',
            'email' => 'other@example.test',
        ]);
        $otherPlan = Plan::query()->create([
            'merchant_id' => $otherMerchant->id,
            'name' => 'Other Plan',
            'base_price_cents' => 1000,
            'billing_cycle' => 'monthly',
            'included_units' => 100,
            'overage_rate_cents' => 5,
        ]);

        $this->actingAs($owner, 'web');
        $this->postJson("/api/merchants/{$merchant->id}/subscriptions", [
            'customer_id' => $customer->id,
            'plan_id' => $plan->id,
        ])->assertCreated()->assertJsonPath('merchant_id', $merchant->id);

        $this->postJson("/api/merchants/{$merchant->id}/subscriptions", [
            'customer_id' => $otherCustomer->id,
            'plan_id' => $otherPlan->id,
        ])->assertUnprocessable();
        $this->postJson("/api/merchants/{$merchant->id}/subscriptions", [
            'customer_id' => $customer->id,
            'plan_id' => $plan->id,
        ])->assertStatus(422);
    }

    public function test_daily_and_weekly_plans_use_calendar_billing_boundaries(): void
    {
        Carbon::setTestNow('2026-12-24 15:30:00');
        CarbonImmutable::setTestNow('2026-12-24 15:30:00');
        try {
            $owner = User::factory()->create();
            $merchant = Merchant::query()->create(['owner_user_id' => $owner->id, 'name' => 'Tenant']);
            $dailyCustomer = $merchant->customers()->create(['name' => 'Daily', 'email' => 'daily@example.test']);
            $weeklyCustomer = $merchant->customers()->create(['name' => 'Weekly', 'email' => 'weekly@example.test']);
            $this->actingAs($owner, 'web');

            $dailyPlanId = $this->postJson("/api/merchants/{$merchant->id}/plans", [
                'name' => 'Daily plan',
                'base_price_cents' => 1000,
                'billing_cycle' => 'daily',
                'included_units' => 100,
                'overage_rate_cents' => 5,
            ])->assertCreated()->json('id');
            $weeklyPlanId = $this->postJson("/api/merchants/{$merchant->id}/plans", [
                'name' => 'Weekly plan',
                'base_price_cents' => 2000,
                'billing_cycle' => 'weekly',
                'included_units' => 200,
                'overage_rate_cents' => 5,
            ])->assertCreated()->json('id');
            $this->postJson("/api/merchants/{$merchant->id}/subscriptions", [
                'customer_id' => $dailyCustomer->id,
                'plan_id' => $dailyPlanId,
            ])->assertCreated();
            $this->postJson("/api/merchants/{$merchant->id}/subscriptions", [
                'customer_id' => $weeklyCustomer->id,
                'plan_id' => $weeklyPlanId,
            ])->assertCreated();

            $dailySubscription = Subscription::query()->where('customer_id', $dailyCustomer->id)->sole();
            $weeklySubscription = Subscription::query()->where('customer_id', $weeklyCustomer->id)->sole();
            $this->assertSame('2026-12-24 00:00:00', $dailySubscription->current_period_start->format('Y-m-d H:i:s'));
            $this->assertSame('2026-12-25 00:00:00', $dailySubscription->current_period_end->format('Y-m-d H:i:s'));
            $this->assertSame('2026-12-21 00:00:00', $weeklySubscription->current_period_start->format('Y-m-d H:i:s'));
            $this->assertSame('2026-12-28 00:00:00', $weeklySubscription->current_period_end->format('Y-m-d H:i:s'));

            $this->postJson("/api/merchants/{$merchant->id}/plans", [
                'name' => 'Unsupported plan',
                'base_price_cents' => 1000,
                'billing_cycle' => 'quarterly',
                'included_units' => 100,
                'overage_rate_cents' => 5,
            ])->assertUnprocessable();
        } finally {
            Carbon::setTestNow();
            CarbonImmutable::setTestNow();
        }
    }

    public function test_daily_invoice_prorates_a_midday_subscription_and_rolls_to_the_next_day(): void
    {
        Carbon::setTestNow('2026-12-24 12:00:00');
        CarbonImmutable::setTestNow('2026-12-24 12:00:00');
        try {
            $merchant = Merchant::query()->create(['name' => 'Tenant']);
            $customer = $merchant->customers()->create(['name' => 'Customer', 'email' => 'daily@example.test']);
            $plan = $merchant->plans()->create([
                'name' => 'Daily',
                'base_price_cents' => 2400,
                'billing_cycle' => 'daily',
                'included_units' => 24,
                'overage_rate_cents' => 100,
            ]);
            $subscription = app(SubscriptionManager::class)->subscribe($customer, $plan);
            $period = $subscription->periods->sole();
            UsageDaily::query()->create([
                'merchant_id' => $merchant->id,
                'customer_id' => $customer->id,
                'subscription_period_id' => $period->id,
                'usage_date' => '2026-12-24',
                'units' => 15,
            ]);

            Carbon::setTestNow('2026-12-25 00:00:00');
            CarbonImmutable::setTestNow('2026-12-25 00:00:00');
            $invoice = app(InvoiceGenerator::class)->generateDue($subscription->fresh());

            $this->assertSame(1200, (int) $invoice->base_amount_cents);
            $this->assertSame(300, (int) $invoice->overage_amount_cents);
            $this->assertSame('2026-12-25 00:00:00', $subscription->fresh()->current_period_start->format('Y-m-d H:i:s'));
            $this->assertSame('2026-12-26 00:00:00', $subscription->fresh()->current_period_end->format('Y-m-d H:i:s'));
        } finally {
            Carbon::setTestNow();
            CarbonImmutable::setTestNow();
        }
    }

    public function test_ten_minute_test_cycle_invoices_aggregated_usage_for_customer_portal(): void
    {
        $this->withoutVite();
        Carbon::setTestNow('2026-12-24 19:00:00');
        CarbonImmutable::setTestNow('2026-12-24 19:00:00');
        try {
            $owner = User::factory()->create();
            $merchant = Merchant::query()->create(['owner_user_id' => $owner->id, 'name' => 'Tenant']);
            $customer = $merchant->customers()->create([
                'name' => 'Customer',
                'email' => 'test-cycle@example.test',
                'password' => 'customer-password',
            ]);
            $this->actingAs($owner, 'web');

            $planId = $this->postJson("/api/merchants/{$merchant->id}/plans", [
                'name' => 'Ten-minute test',
                'base_price_cents' => 1000,
                'billing_cycle' => 'ten_minutes',
                'included_units' => 5,
                'overage_rate_cents' => 100,
            ])->assertCreated()->json('id');
            $this->postJson("/api/merchants/{$merchant->id}/subscriptions", [
                'customer_id' => $customer->id,
                'plan_id' => $planId,
            ])->assertCreated();
            $this->actingAs($customer, 'customer')
                ->get(route('customer.dashboard'))
                ->assertOk()
                ->assertSee('Dec 24, 2026 7:10:00 PM UTC');
            $this->actingAs($owner, 'web');

            $token = $this->postJson("/api/merchants/{$merchant->id}/customers/login", [
                'email' => 'test-cycle@example.test',
                'password' => 'customer-password',
                'device_name' => 'Billing cycle test',
            ])->assertOk()->json('access_token');
            $this->postJson('/api/usage', [
                'idempotency_key' => 'ten-minute-cycle-usage',
                'occurred_at' => '2026-12-24 19:00:00',
                'quantity' => 8,
            ], ['Authorization' => 'Bearer '.$token])->assertCreated();
            $this->assertSame(0, Invoice::query()->count());

            Carbon::setTestNow('2026-12-24 19:10:00');
            CarbonImmutable::setTestNow('2026-12-24 19:10:00');
            AggregateUsage::dispatchSync();

            $invoice = Invoice::query()->sole();
            $this->assertSame(1300, (int) $invoice->total_amount_cents);
            $this->assertSame(300, (int) $invoice->overage_amount_cents);
            $this->assertNotNull(UsageEvent::query()->sole()->aggregated_at);

            $this->actingAs($customer, 'customer')
                ->getJson('/api/customer/account')
                ->assertOk()
                ->assertJsonPath('subscription.usage_units', 0)
                ->assertJsonPath('daily_usage.0.units', 8)
                ->assertJsonCount(1, 'invoices')
                ->assertJsonPath('invoices.0.total_amount_cents', 1300);
        } finally {
            Carbon::setTestNow();
            CarbonImmutable::setTestNow();
        }
    }

    public function test_aggregation_batches_events_into_daily_usage_without_double_counting(): void
    {
        $owner = User::factory()->create();
        $merchant = Merchant::query()->create(['name' => 'Tenant', 'owner_user_id' => $owner->id]);
        $customer = Customer::query()->create([
            'merchant_id' => $merchant->id,
            'name' => 'Customer',
            'email' => 'customer@example.test',
        ]);
        $plan = Plan::query()->create([
            'merchant_id' => $merchant->id,
            'name' => 'Monthly',
            'base_price_cents' => 1000,
            'billing_cycle' => 'monthly',
            'included_units' => 100,
            'overage_rate_cents' => 5,
        ]);
        $subscription = Subscription::query()->create([
            'merchant_id' => $merchant->id,
            'customer_id' => $customer->id,
            'billing_cycle' => 'monthly',
            'status' => 'active',
            'current_period_start' => '2026-12-01 00:00:00',
            'current_period_end' => '2027-01-01 00:00:00',
        ]);
        $period = $subscription->periods()->create([
            'merchant_id' => $merchant->id,
            'customer_id' => $customer->id,
            'plan_id' => $plan->id,
            'plan_name' => $plan->name,
            'base_price_cents' => $plan->base_price_cents,
            'included_units' => $plan->included_units,
            'overage_rate_cents' => $plan->overage_rate_cents,
            'starts_at' => '2026-12-01 00:00:00',
        ]);

        foreach ([3, 7, 11] as $index => $quantity) {
            UsageEvent::query()->create([
                'merchant_id' => $merchant->id,
                'customer_id' => $customer->id,
                'subscription_period_id' => $period->id,
                'idempotency_key' => 'aggregate-'.$index,
                'occurred_at' => '2026-12-12 09:00:00',
                'quantity' => $quantity,
            ]);
        }

        AggregateUsage::dispatchSync();
        AggregateUsage::dispatchSync();

        $daily = UsageDaily::query()->sole();
        $this->assertSame(21, (int) $daily->units);
        $this->assertSame(3, UsageEvent::query()->whereNotNull('aggregated_at')->count());
    }

    public function test_invoice_prorates_a_mid_cycle_subscription_and_charges_overage(): void
    {
        Carbon::setTestNow('2027-02-01 00:00:00');
        CarbonImmutable::setTestNow('2027-02-01 00:00:00');
        try {
            $merchant = Merchant::query()->create(['name' => 'Tenant']);
            $customer = Customer::query()->create([
                'merchant_id' => $merchant->id,
                'name' => 'Customer',
                'email' => 'customer@example.test',
            ]);
            $plan = Plan::query()->create([
                'merchant_id' => $merchant->id,
                'name' => 'Monthly',
                'base_price_cents' => 3100,
                'billing_cycle' => 'monthly',
                'included_units' => 310,
                'overage_rate_cents' => 25,
            ]);
            $subscription = Subscription::query()->create([
                'merchant_id' => $merchant->id,
                'customer_id' => $customer->id,
                'billing_cycle' => 'monthly',
                'status' => 'active',
                'current_period_start' => '2027-01-01 00:00:00',
                'current_period_end' => '2027-02-01 00:00:00',
            ]);
            $period = $subscription->periods()->create([
                'merchant_id' => $merchant->id,
                'customer_id' => $customer->id,
                'plan_id' => $plan->id,
                'plan_name' => $plan->name,
                'base_price_cents' => $plan->base_price_cents,
                'included_units' => $plan->included_units,
                'overage_rate_cents' => $plan->overage_rate_cents,
                'starts_at' => '2027-01-16 00:00:00',
            ]);
            UsageEvent::query()->create([
                'merchant_id' => $merchant->id,
                'customer_id' => $customer->id,
                'subscription_period_id' => $period->id,
                'idempotency_key' => 'invoice-usage',
                'occurred_at' => '2027-01-31 12:00:00',
                'quantity' => 200,
            ]);

            $this->assertNull(app(InvoiceGenerator::class)->generateDue($subscription->fresh()));
            AggregateUsage::dispatchSync();
            $invoice = Invoice::query()->sole();

            $this->assertSame(1600, (int) $invoice->base_amount_cents);
            $this->assertSame(1000, (int) $invoice->overage_amount_cents);
            $this->assertSame(2600, (int) $invoice->total_amount_cents);
            $this->assertSame('2027-02-01 00:00:00', $subscription->fresh()->current_period_start->format('Y-m-d H:i:s'));
            $this->assertSame(1, $invoice->lines()->count());
        } finally {
            Carbon::setTestNow();
            CarbonImmutable::setTestNow();
        }
    }

    public function test_dashboard_returns_top_usage_projected_overage_and_churn_risk(): void
    {
        Carbon::setTestNow('2026-12-15 12:00:00');
        CarbonImmutable::setTestNow('2026-12-15 12:00:00');
        try {
            $owner = User::factory()->create();
            $merchant = Merchant::query()->create(['owner_user_id' => $owner->id, 'name' => 'Tenant']);
            $customer = Customer::query()->create([
                'merchant_id' => $merchant->id,
                'name' => 'At Risk',
                'email' => 'risk@example.test',
            ]);
            $plan = Plan::query()->create([
                'merchant_id' => $merchant->id,
                'name' => 'Monthly',
                'base_price_cents' => 1000,
                'billing_cycle' => 'monthly',
                'included_units' => 10,
                'overage_rate_cents' => 3,
            ]);
            $subscription = Subscription::query()->create([
                'merchant_id' => $merchant->id,
                'customer_id' => $customer->id,
                'billing_cycle' => 'monthly',
                'status' => 'active',
                'current_period_start' => '2026-12-01 00:00:00',
                'current_period_end' => '2027-01-01 00:00:00',
            ]);
            $period = $subscription->periods()->create([
                'merchant_id' => $merchant->id,
                'customer_id' => $customer->id,
                'plan_id' => $plan->id,
                'plan_name' => $plan->name,
                'base_price_cents' => $plan->base_price_cents,
                'included_units' => $plan->included_units,
                'overage_rate_cents' => $plan->overage_rate_cents,
                'starts_at' => '2026-12-01 00:00:00',
            ]);
            $previousPeriod = $subscription->periods()->create([
                'merchant_id' => $merchant->id,
                'customer_id' => $customer->id,
                'plan_id' => $plan->id,
                'plan_name' => $plan->name,
                'base_price_cents' => $plan->base_price_cents,
                'included_units' => $plan->included_units,
                'overage_rate_cents' => $plan->overage_rate_cents,
                'starts_at' => '2026-11-01 00:00:00',
                'ends_at' => '2026-12-01 00:00:00',
            ]);
            UsageDaily::query()->create([
                'merchant_id' => $merchant->id,
                'customer_id' => $customer->id,
                'subscription_period_id' => $period->id,
                'usage_date' => '2026-12-15',
                'units' => 40,
            ]);
            UsageDaily::query()->create([
                'merchant_id' => $merchant->id,
                'customer_id' => $customer->id,
                'subscription_period_id' => $previousPeriod->id,
                'usage_date' => '2026-11-10',
                'units' => 100,
            ]);

            $this->actingAs($owner, 'web');
            $this->getJson("/api/merchants/{$merchant->id}/dashboard")
                ->assertOk()
                ->assertJsonPath('month_to_date_top_customers.0.customer_id', $customer->id)
                ->assertJsonPath('month_to_date_top_customers.0.units', 40)
                ->assertJsonPath('current_cycle_usage_units', 40)
                ->assertJsonPath('current_cycle_included_units', 10)
                ->assertJsonPath('active_plan_summary', 'Monthly — monthly')
                ->assertJsonPath('top_cycle_customers.0.allowance_percent', 400)
                ->assertJsonPath('projected_overage_revenue_cents', 228)
                ->assertJsonPath('daily_usage_trend.29.units', 40)
                ->assertJsonPath('churn_risk_customers.0.customer_id', $customer->id)
                ->assertJsonPath('churn_risk_customers.0.previous_period_units', 100);
        } finally {
            Carbon::setTestNow();
            CarbonImmutable::setTestNow();
        }
    }
}
