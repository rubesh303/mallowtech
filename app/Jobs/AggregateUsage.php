<?php

namespace App\Jobs;

use App\Models\UsageDaily;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AggregateUsage implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 300;

    public function handle(): void
    {
        $lock = Cache::lock('usage-aggregation', 600);
        if (!$lock->get()) {
            return;
        }

        try {
            $lastPendingId = DB::table('usage_events')->whereNull('aggregated_at')->max('id');
            if (!$lastPendingId) {
                $hasMore = false;
            } else {
                $batchCount = 0;
                while ($batchCount < 10) {
                    $processed = $this->aggregateBatch((int) $lastPendingId);
                    if ($processed === 0) {
                        break;
                    }
                    $batchCount++;
                }

                $hasMore = DB::table('usage_events')->whereNull('aggregated_at')->exists();
            }
        } finally {
            $lock->release();
        }

        if ($hasMore) {
            self::dispatch();
        } else {
            GenerateDueInvoices::dispatch();
        }
    }

    private function aggregateBatch(int $lastPendingId): int
    {
        return DB::transaction(function () use ($lastPendingId): int {
            $events = DB::table('usage_events')
                ->whereNull('aggregated_at')
                ->where('id', '<=', $lastPendingId)
                ->orderBy('id')
                ->limit(1000)
                ->lockForUpdate()
                ->get();

            if ($events->isEmpty()) {
                return 0;
            }

            $groups = $events->groupBy(fn ($event) => $event->subscription_period_id.'|'.substr($event->occurred_at, 0, 10));

            foreach ($groups as $group) {
                $first = $group->first();
                $periodId = (int) $first->subscription_period_id;
                $usageDate = substr($first->occurred_at, 0, 10);
                $units = (int) $group->sum('quantity');
                $daily = UsageDaily::query()
                    ->where('subscription_period_id', $periodId)
                    ->where('usage_date', $usageDate)
                    ->lockForUpdate()
                    ->first();

                if ($daily) {
                    $daily->increment('units', $units);
                } else {
                    UsageDaily::query()->create([
                        'merchant_id' => $first->merchant_id,
                        'customer_id' => $first->customer_id,
                        'subscription_period_id' => $periodId,
                        'usage_date' => $usageDate,
                        'units' => $units,
                    ]);
                }
            }

            DB::table('usage_events')
                ->whereIn('id', $events->pluck('id'))
                ->whereNull('aggregated_at')
                ->update(['aggregated_at' => now(), 'updated_at' => now()]);

            return $events->count();
        });
    }
}
