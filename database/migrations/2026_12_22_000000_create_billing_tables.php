<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $createTable = static function (string $name, \Closure $definition): void {
            if (!Schema::hasTable($name)) {
                Schema::create($name, $definition);
            }
        };

        $createTable('merchants', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->timestamps();
        });

        $createTable('plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->unsignedBigInteger('base_price_cents');
            $table->string('billing_cycle', 16);
            $table->unsignedBigInteger('included_units');
            $table->unsignedBigInteger('overage_rate_cents');
            $table->timestamps();
            $table->index(['merchant_id', 'billing_cycle']);
        });

        $createTable('customers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->string('name');
            $table->string('email');
            $table->timestamps();
            $table->unique(['merchant_id', 'email']);
            $table->index(['merchant_id', 'name']);
        });

        $createTable('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('billing_cycle', 16);
            $table->string('status', 16)->default('active');
            $table->dateTime('current_period_start');
            $table->dateTime('current_period_end');
            $table->timestamps();
            $table->index(['merchant_id', 'status', 'current_period_end']);
            $table->index(['customer_id', 'status']);
        });

        $createTable('subscription_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subscription_id')->constrained()->cascadeOnDelete();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained()->restrictOnDelete();
            $table->string('plan_name');
            $table->unsignedBigInteger('base_price_cents');
            $table->unsignedBigInteger('included_units');
            $table->unsignedBigInteger('overage_rate_cents');
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
            $table->timestamps();
            $table->index(['subscription_id', 'starts_at', 'ends_at']);
            $table->index(['merchant_id', 'customer_id', 'starts_at']);
        });

        $createTable('usage_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscription_period_id')->constrained()->restrictOnDelete();
            $table->string('idempotency_key', 128);
            $table->dateTime('occurred_at');
            $table->unsignedBigInteger('quantity');
            $table->dateTime('aggregated_at')->nullable();
            $table->timestamps();
            $table->unique(['merchant_id', 'idempotency_key']);
            $table->index(['subscription_period_id', 'occurred_at']);
            $table->index(['merchant_id', 'occurred_at', 'customer_id']);
            $table->index(['aggregated_at', 'id']);
        });

        $createTable('usage_daily', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscription_period_id')->constrained()->restrictOnDelete();
            $table->date('usage_date');
            $table->unsignedBigInteger('units');
            $table->timestamps();
            $table->unique(['subscription_period_id', 'usage_date']);
            $table->index(['merchant_id', 'usage_date', 'customer_id']);
            $table->index(['subscription_period_id', 'usage_date']);
        });

        $createTable('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('merchant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscription_id')->constrained()->cascadeOnDelete();
            $table->dateTime('period_start');
            $table->dateTime('period_end');
            $table->unsignedBigInteger('base_amount_cents');
            $table->unsignedBigInteger('overage_amount_cents');
            $table->unsignedBigInteger('total_amount_cents');
            $table->string('status', 16)->default('issued');
            $table->timestamps();
            $table->unique(['subscription_id', 'period_start', 'period_end']);
            $table->index(['merchant_id', 'period_start']);
        });

        $createTable('invoice_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invoice_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subscription_period_id')->constrained()->restrictOnDelete();
            $table->string('plan_name');
            $table->unsignedBigInteger('base_amount_cents');
            $table->unsignedBigInteger('included_units');
            $table->unsignedBigInteger('usage_units');
            $table->unsignedBigInteger('overage_units');
            $table->unsignedBigInteger('overage_amount_cents');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invoice_lines');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('usage_daily');
        Schema::dropIfExists('usage_events');
        Schema::dropIfExists('subscription_periods');
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('customers');
        Schema::dropIfExists('plans');
        Schema::dropIfExists('merchants');
    }
};
