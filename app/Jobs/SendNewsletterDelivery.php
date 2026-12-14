<?php

namespace App\Jobs;

use App\Services\NewsletterDeliveryService;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\RateLimited;

class SendNewsletterDelivery implements ShouldQueue
{
    use Queueable;

    public int $timeout = 45;

    public function __construct(public int $deliveryId) {}

    public function middleware(): array
    {
        return [new RateLimited('newsletter-delivery')];
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addMinutes(15);
    }

    public function handle(NewsletterDeliveryService $deliveries): void
    {
        $deliveries->deliver($this->deliveryId);
    }
}
