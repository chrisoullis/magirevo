<?php

namespace App\Jobs;

use App\Services\NewsletterSubscriptions;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use RuntimeException;
use Throwable;

class RequestNewsletterSubscription implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 30;

    public function __construct(#[\SensitiveParameter] private string $email, private string $locale) {}

    public function handle(NewsletterSubscriptions $subscriptions): void
    {
        try {
            $subscriptions->request($this->email, $this->locale);
        } catch (Throwable) {
            throw new RuntimeException('Newsletter confirmation delivery failed.');
        }
    }
}
