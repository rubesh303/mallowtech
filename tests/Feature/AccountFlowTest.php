<?php

namespace Tests\Feature;

use App\Jobs\AggregateUsage;
use App\Jobs\GenerateDueInvoices;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Merchant;
use App\Models\Subscription;
use App\Models\UsageDaily;
use App\Models\UsageEvent;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AccountFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_merchant_can_register_and_access_an_owned_dashboard(): void
    {
        $this->withoutVite();
        $this->get(route('merchant.register'))->assertOk();

        $this->post(route('merchant.register.submit'), [
            'merchant_name' => 'Acme Billing',
            'name' => 'Avery Owner',
            'email' => 'owner@example.test',
            'password' => 'merchant-password',
            'password_confirmation' => 'merchant-password',
        ])->assertRedirect(route('merchant.dashboard'));

        $owner = User::query()->where('email', 'owner@example.test')->firstOrFail();
        $merchant = Merchant::query()->where('owner_user_id', $owner->id)->firstOrFail();
        $this->assertSame('Acme Billing', $merchant->name);
        $this->assertAuthenticatedAs($owner, 'web');
        $this->get(route('merchant.dashboard'))
            ->assertOk()
            ->assertSee('Acme Billing')
            ->assertSee('<option value="ten_minutes">Every 10 minutes (test only)</option>', false)
            ->assertSee('<option value="daily">Daily</option>', false)
            ->assertSee('<option value="weekly">Weekly</option>', false);

        $this->post(route('merchant.logout'))->assertRedirect(route('home'));
        $this->post(route('merchant.login.submit'), [
            'email' => 'owner@example.test',
            'password' => 'merchant-password',
        ])->assertRedirect(route('merchant.dashboard'));
        $this->assertAuthenticatedAs($owner, 'web');
    }

    public function test_customer_can_activate_a_merchant_created_account_and_sign_in_to_the_portal(): void
    {
        $this->withoutVite();
        $owner = User::factory()->create();
        $merchant = Merchant::query()->create([
            'owner_user_id' => $owner->id,
            'name' => 'Northwind',
        ]);
        $customer = $merchant->customers()->create([
            'name' => 'Invited Customer',
            'email' => 'customer@example.test',
        ]);

        $this->get(route('customer.register', $merchant))->assertOk()->assertSee('Northwind');
        $this->post(route('customer.register.submit', $merchant), [
            'name' => 'Portal Customer',
            'email' => 'customer@example.test',
            'password' => 'customer-password',
            'password_confirmation' => 'customer-password',
        ])->assertRedirect(route('customer.dashboard'));

        $customer->refresh();
        $this->assertSame('Portal Customer', $customer->name);
        $this->assertTrue(Hash::check('customer-password', $customer->password));
        $this->assertAuthenticatedAs($customer, 'customer');
        $this->get(route('customer.dashboard'))
            ->assertOk()
            ->assertSee('Portal Customer')
            ->assertSee('Daily usage')
            ->assertSee('Invoice history');
    }

    public function test_customer_sign_in_is_scoped_to_the_selected_merchant(): void
    {
        $firstOwner = User::factory()->create();
        $secondOwner = User::factory()->create();
        $firstMerchant = Merchant::query()->create(['owner_user_id' => $firstOwner->id, 'name' => 'First']);
        $secondMerchant = Merchant::query()->create(['owner_user_id' => $secondOwner->id, 'name' => 'Second']);
        $customer = $firstMerchant->customers()->create([
            'name' => 'Customer',
            'email' => 'shared@example.test',
            'password' => 'customer-password',
        ]);

        $this->from(route('customer.login', $secondMerchant))
            ->post(route('customer.login.submit', $secondMerchant), [
                'email' => 'shared@example.test',
                'password' => 'customer-password',
            ])
            ->assertRedirect(route('customer.login', $secondMerchant))
            ->assertSessionHasErrors('email');
        $this->assertGuest('customer');

        $this->post(route('customer.login.submit', $firstMerchant), [
            'email' => 'shared@example.test',
            'password' => 'customer-password',
        ])->assertRedirect(route('customer.dashboard'));
        $this->assertAuthenticatedAs($customer, 'customer');
    }

    public function test_customer_portal_returns_own_daily_usage_and_invoice_breakdown(): void
    {
        Carbon::setTestNow('2026-12-22 12:00:00');
        CarbonImmutable::setTestNow('2026-12-22 12:00:00');
        try {
            $merchant = Merchant::query()->create(['name' => 'Tenant']);
            $customer = $merchant->customers()->create([
                'name' => 'Customer',
                'email' => 'customer@example.test',
                'password' => 'customer-password',
            ]);
            $plan = $merchant->plans()->create([
                'name' => 'Monthly',
                'base_price_cents' => 2000,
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
            UsageDaily::query()->create([
                'merchant_id' => $merchant->id,
                'customer_id' => $customer->id,
                'subscription_period_id' => $period->id,
                'usage_date' => '2026-12-22',
                'units' => 125,
            ]);
            $invoice = Invoice::query()->create([
                'merchant_id' => $merchant->id,
                'customer_id' => $customer->id,
                'subscription_id' => $subscription->id,
                'period_start' => '2026-11-01 00:00:00',
                'period_end' => '2026-12-01 00:00:00',
                'base_amount_cents' => 2000,
                'overage_amount_cents' => 125,
                'total_amount_cents' => 2125,
                'status' => 'issued',
            ]);
            $invoice->lines()->create([
                'subscription_period_id' => $period->id,
                'plan_name' => 'Monthly',
                'base_amount_cents' => 2000,
                'included_units' => 100,
                'usage_units' => 125,
                'overage_units' => 25,
                'overage_amount_cents' => 125,
            ]);
            $sampleInvoice = Invoice::query()->create([
                'merchant_id' => $merchant->id,
                'customer_id' => $customer->id,
                'subscription_id' => $subscription->id,
                'period_start' => '2026-10-01 00:00:00',
                'period_end' => '2026-11-01 00:00:00',
                'base_amount_cents' => 1000,
                'overage_amount_cents' => 50,
                'total_amount_cents' => 1050,
                'status' => 'sample',
                'is_sample' => true,
            ]);
            $sampleInvoice->lines()->create([
                'subscription_period_id' => $period->id,
                'plan_name' => 'Sample plan',
                'base_amount_cents' => 1000,
                'included_units' => 100,
                'usage_units' => 110,
                'overage_units' => 10,
                'overage_amount_cents' => 50,
            ]);

            $otherMerchant = Merchant::query()->create(['name' => 'Other']);
            $otherCustomer = $otherMerchant->customers()->create([
                'name' => 'Other customer',
                'email' => 'other@example.test',
            ]);
            $otherSubscription = Subscription::query()->create([
                'merchant_id' => $otherMerchant->id,
                'customer_id' => $otherCustomer->id,
                'billing_cycle' => 'monthly',
                'status' => 'active',
                'current_period_start' => '2026-12-01 00:00:00',
                'current_period_end' => '2027-01-01 00:00:00',
            ]);
            Invoice::query()->create([
                'merchant_id' => $otherMerchant->id,
                'customer_id' => $otherCustomer->id,
                'subscription_id' => $otherSubscription->id,
                'period_start' => '2026-11-01 00:00:00',
                'period_end' => '2026-12-01 00:00:00',
                'base_amount_cents' => 9999,
                'overage_amount_cents' => 0,
                'total_amount_cents' => 9999,
                'status' => 'issued',
            ]);

            $this->actingAs($customer, 'customer')
                ->getJson('/api/customer/account')
                ->assertOk()
                ->assertJsonPath('subscription.usage_units', 125)
                ->assertJsonPath('daily_usage.0.date', '2026-12-22')
                ->assertJsonPath('daily_usage.0.units', 125)
                ->assertJsonCount(2, 'invoices')
                ->assertJsonPath('invoices.0.id', $invoice->id)
                ->assertJsonPath('invoices.0.total_amount_cents', 2125)
                ->assertJsonPath('invoices.0.lines.0.overage_units', 25)
                ->assertJsonPath('invoices.1.id', $sampleInvoice->id)
                ->assertJsonPath('invoices.1.is_sample', true);
        } finally {
            Carbon::setTestNow();
            CarbonImmutable::setTestNow();
        }
    }

    public function test_customer_subscription_and_plan_change_use_merchant_plans_and_meter_api_calls(): void
    {
        $this->withoutVite();
        Carbon::setTestNow('2026-12-12 10:00:00');
        CarbonImmutable::setTestNow('2026-12-12 10:00:00');
        try {
            $setNow = static function (string $time): void {
                Carbon::setTestNow($time);
                CarbonImmutable::setTestNow($time);
            };
            $merchant = Merchant::query()->create(['name' => 'Tenant']);
            $customer = $merchant->customers()->create([
                'name' => 'Customer',
                'email' => 'customer@example.test',
                'password' => 'customer-password',
            ]);
            $monthlyPlan = $merchant->plans()->create([
                'name' => 'Starter',
                'base_price_cents' => 1000,
                'billing_cycle' => 'monthly',
                'included_units' => 100,
                'overage_rate_cents' => 5,
            ]);
            $newPlan = $merchant->plans()->create([
                'name' => 'Growth',
                'base_price_cents' => 2000,
                'billing_cycle' => 'monthly',
                'included_units' => 300,
                'overage_rate_cents' => 3,
            ]);
            $yearlyPlan = $merchant->plans()->create([
                'name' => 'Annual',
                'base_price_cents' => 10000,
                'billing_cycle' => 'yearly',
                'included_units' => 1000,
                'overage_rate_cents' => 1,
            ]);
            $this->actingAs($customer, 'customer');

            $this->postJson('/api/customer/subscription', ['plan_id' => $monthlyPlan->id])
                ->assertCreated()
                ->assertJsonPath('subscription.billing_cycle', 'monthly');
            $this->assertSame(1, UsageEvent::query()->count());
            $this->get(route('customer.dashboard'))
                ->assertOk()
                ->assertSee('Change plan')
                ->assertSee('Update plan')
                ->assertSee('Growth')
                ->assertSee('Annual');

            $setNow('2026-12-12 10:05:00');
            $this->withHeader('Idempotency-Key', 'account-request')
                ->getJson('/api/customer/account')->assertOk()
                ->assertJsonPath('subscription.plan_name', 'Starter');
            $this->assertSame(2, UsageEvent::query()->count());
            $this->withHeader('Idempotency-Key', 'account-request')
                ->getJson('/api/customer/account')->assertOk();
            $this->assertSame(2, UsageEvent::query()->count());
            $this->flushHeaders();

            $setNow('2026-12-12 10:30:00');
            $this->postJson('/api/customer/subscription/change-plan', ['plan_id' => $newPlan->id])
                ->assertOk();

            $subscription = Subscription::query()->sole();
            $oldPeriod = $subscription->periods()->where('plan_id', $monthlyPlan->id)->firstOrFail();
            $newPeriod = $subscription->periods()->whereNull('ends_at')->firstOrFail();
            $this->assertSame($newPlan->id, $newPeriod->plan_id);
            $this->assertSame('2026-12-12 10:30:00', $oldPeriod->ends_at->format('Y-m-d H:i:s'));
            $this->assertSame('2026-12-12 10:30:00', $newPeriod->starts_at->format('Y-m-d H:i:s'));
            $this->assertSame('2026-12-01 00:00:00', $subscription->current_period_start->format('Y-m-d H:i:s'));
            $this->assertSame('2027-01-01 00:00:00', $subscription->current_period_end->format('Y-m-d H:i:s'));
            $this->assertSame(3, UsageEvent::query()->count());
            $this->assertSame(
                $newPeriod->id,
                UsageEvent::query()->latest('id')->value('subscription_period_id'),
            );

            $setNow('2026-12-12 12:00:00');
            $this->postJson('/api/customer/subscription/change-plan', ['plan_id' => $yearlyPlan->id])
                ->assertOk()
                ->assertJsonPath('subscription.billing_cycle', 'yearly');

            $subscription->refresh();
            $this->assertSame($yearlyPlan->id, $subscription->periods()->whereNull('ends_at')->value('plan_id'));
            $this->assertSame('2026-01-01 00:00:00', $subscription->current_period_start->format('Y-m-d H:i:s'));
            $this->assertSame('2027-01-01 00:00:00', $subscription->current_period_end->format('Y-m-d H:i:s'));

            $pendingInvoice = Invoice::query()->where('status', 'pending')->sole();
            $this->assertSame('2026-12-01 00:00:00', $pendingInvoice->period_start);
            $this->assertSame('2026-12-12 12:00:00', $pendingInvoice->period_end);
            $this->assertSame('2027-01-01 00:00:00', $pendingInvoice->proration_period_end);
            $this->getJson('/api/customer/account')->assertOk()->assertJsonCount(0, 'invoices');

            AggregateUsage::dispatchSync();
            GenerateDueInvoices::dispatchSync();

            $pendingInvoice->refresh();
            $this->assertSame('issued', $pendingInvoice->status);
            $this->assertSame(18, $pendingInvoice->total_amount_cents);
            $this->assertSame(2, $pendingInvoice->lines()->count());
        } finally {
            Carbon::setTestNow();
            CarbonImmutable::setTestNow();
        }
    }
}
