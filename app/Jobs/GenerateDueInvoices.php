<?php

namespace App\Jobs;

use App\Models\Invoice;
use App\Models\Subscription;
use App\Services\InvoiceGenerator;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class GenerateDueInvoices implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 300;

    public function handle(InvoiceGenerator $generator): void
    {
        Invoice::query()
            ->where('status', 'pending')
            ->orderBy('id')
            ->chunkById(100, function ($invoices) use ($generator): void {
                foreach ($invoices as $invoice) {
                    $generator->generatePending($invoice);
                }
            });

        Subscription::query()
            ->where('status', 'active')
            ->where('current_period_end', '<=', now())
            ->orderBy('id')
            ->chunkById(100, function ($subscriptions) use ($generator): void {
                foreach ($subscriptions as $subscription) {
                    $generator->generateDue($subscription);
                }
            });
    }
}
