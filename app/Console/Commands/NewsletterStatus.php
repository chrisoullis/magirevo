<?php

namespace App\Console\Commands;

use App\Services\NewsletterConfiguration;
use Illuminate\Console\Command;

class NewsletterStatus extends Command
{
    protected $signature = 'newsletter:status';

    protected $description = 'Show newsletter configuration readiness without printing credentials or sending mail';

    public function handle(NewsletterConfiguration $configuration): int
    {
        $checks = [
            'Application URL suitable' => $configuration->baseUrl() !== null,
            'Mail transport configured without logging' => $configuration->mailIsPrivate(),
            'Acquisition ready and enabled' => $configuration->canAcquire(),
            'Mailtrap test recipient configured' => $configuration->sandboxRecipient() !== null,
            'Live release ready and enabled' => $configuration->canSendLive(),
            'Retention enabled' => config('newsletter.retention_enabled'),
        ];

        $this->table(['Check', 'Status'], collect($checks)->map(fn ($ready, $label): array => [$label, $ready ? 'Yes' : 'No'])->values()->all());

        return self::SUCCESS;
    }
}
