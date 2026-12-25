<?php

namespace App\Http\Middleware;

use App\Models\Invoice;
use App\Models\Subscription;
use App\Models\UsageEvent;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

class RecordCustomerApiUsage
{
    public function handle(Request $request, Closure $next): Response
    {
        $clientKey = $request->header('Idempotency-Key');
        if ($clientKey !== null && (trim($clientKey) === '' || strlen($clientKey) > 128)) {
            return response()->json(['message' => 'Idempotency-Key must contain 1 to 128 characters.'], 422);
        }

        return DB::transaction(function () use ($request, $next, $clientKey): Response {
            $response = $next($request);
            $customer = Auth::guard('customer')->user();

            if (!$response->isSuccessful() || !$customer) {
                return $response;
            }

            $occurredAt = CarbonImmutable::now();
            $subscription = Subscription::query()
                ->where('customer_id', $customer->id)
                ->where('status', 'active')
                ->where('current_period_start', '<=', $occurredAt)
                ->where('current_period_end', '>', $occurredAt)
                ->lockForUpdate()
                ->first();

            if (!$subscription || Invoice::query()
                ->where('subscription_id', $subscription->id)
                ->where('period_start', $subscription->current_period_start)
                ->where('period_end', $subscription->current_period_end)
                ->exists()) {
                return $response;
            }

            $period = $subscription->periods()
                ->where('starts_at', '<=', $occurredAt)
                ->where(function ($query) use ($occurredAt) {
                    $query->whereNull('ends_at')->orWhere('ends_at', '>', $occurredAt);
                })
                ->first();

            if (!$period) {
                throw new \LogicException("Active subscription {$subscription->id} has no current plan period.");
            }

            $key = $clientKey === null
                ? 'api:'.Str::uuid()
                : 'api:'.hash('sha256', $clientKey);

            UsageEvent::query()->firstOrCreate(
                ['merchant_id' => $customer->merchant_id, 'idempotency_key' => $key],
                [
                    'customer_id' => $customer->id,
                    'subscription_period_id' => $period->id,
                    'occurred_at' => $occurredAt,
                    'quantity' => 1,
                ],
            );

            return $response;
        });
    }
}
