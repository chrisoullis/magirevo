<?php

namespace App\Console\Commands;

use App\Services\NewsletterDeliveryService;
use Illuminate\Console\Command;

class DispatchNewsletter extends Command
{
    protected $signature = 'newsletter:dispatch';

    protected $description = 'Queue deliveries for due newsletter campaigns with explicit release authorization';

    public function handle(NewsletterDeliveryService $service): int
    {
        $this->info('Newsletter deliveries queued: '.$service->dispatchDue());

        return self::SUCCESS;
    }
}
