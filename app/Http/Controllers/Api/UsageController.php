<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Models\UsageEvent;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class UsageController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $customer = Customer::query()->findOrFail(Auth::guard('customer')->id());
        $data = $request->validate([
            'merchant_id' => ['prohibited'],
            'customer_id' => ['prohibited'],
            'idempotency_key' => ['required', 'string', 'max:128'],
            'occurred_at' => ['required', 'date', 'before_or_equal:now'],
            'quantity' => ['required', 'integer', 'min:1'],
        ]);

        $merchantId = (int) $customer->merchant_id;
        $occurredAt = CarbonImmutable::parse($data['occurred_at']);

        $existing = UsageEvent::query()
            ->where('merchant_id', $merchantId)
            ->where('idempotency_key', $data['idempotency_key'])
            ->first();
        if ($existing) {
            return $this->duplicateResponse($existing, $data, $occurredAt, (int) $customer->id);
        }

        return DB::transaction(function () use ($customer, $merchantId, $data, $occurredAt): JsonResponse {
            $subscription = Subscription::query()
                ->where('merchant_id', $merchantId)
                ->where('customer_id', $customer->id)
                ->where('status', 'active')
                ->where('current_period_start', '<=', $occurredAt)
                ->where('current_period_end', '>', $occurredAt)
                ->lockForUpdate()
                ->first();

            if (!$subscription) {
                return response()->json(['message' => 'No active subscription covers this usage timestamp.'], 422);
            }

            $invoiceExists = Invoice::query()
                ->where('subscription_id', $subscription->id)
                ->where('period_start', $subscription->current_period_start)
                ->where('period_end', $subscription->current_period_end)
                ->exists();
            if ($invoiceExists) {
                return response()->json(['message' => 'This billing cycle has already been invoiced.'], 422);
            }

            $period = $subscription->periods()
                ->where('starts_at', '<=', $occurredAt)
                ->where(function ($query) use ($occurredAt) {
                    $query->whereNull('ends_at')->orWhere('ends_at', '>', $occurredAt);
                })
                ->first();
            if (!$period) {
                return response()->json(['message' => 'No subscription plan covers this usage timestamp.'], 422);
            }

            $now = now();
            $inserted = DB::table('usage_events')->insertOrIgnore([
                'merchant_id' => $merchantId,
                'customer_id' => $customer->id,
                'subscription_period_id' => $period->id,
                'idempotency_key' => $data['idempotency_key'],
                'occurred_at' => $occurredAt,
                'quantity' => $data['quantity'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if (!$inserted) {
                $existing = UsageEvent::query()
                    ->where('merchant_id', $merchantId)
                    ->where('idempotency_key', $data['idempotency_key'])
                    ->firstOrFail();

                return $this->duplicateResponse($existing, $data, $occurredAt, (int) $customer->id);
            }

            return response()->json([
                'id' => DB::table('usage_events')->where('merchant_id', $merchantId)
                    ->where('idempotency_key', $data['idempotency_key'])->value('id'),
                'accepted' => true,
            ], 201);
        });
    }

    private function duplicateResponse(
        UsageEvent $event,
        array $data,
        CarbonImmutable $occurredAt,
        int $customerId,
    ): JsonResponse
    {
        $sameRequest = (int) $event->customer_id === $customerId
            && (int) $event->quantity === (int) $data['quantity']
            && $event->occurred_at->equalTo($occurredAt);

        if (!$sameRequest) {
            return response()->json(['message' => 'Idempotency key was already used for a different usage event.'], 409);
        }

        return response()->json(['id' => $event->id, 'accepted' => true, 'duplicate' => true], 200);
    }
}
