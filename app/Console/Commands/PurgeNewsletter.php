<?php

namespace App\Console\Commands;

use App\Models\NewsletterConsentToken;
use App\Models\NewsletterDelivery;
use App\Models\NewsletterSubscriber;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PurgeNewsletter extends Command
{
    protected $signature = 'newsletter:purge';

    protected $description = 'Apply the approved newsletter retention settings';

    public function handle(): int
    {
        if (! config('newsletter.retention_enabled')) {
            $this->info('Newsletter retention is disabled.');

            return self::SUCCESS;
        }

        $counts = DB::transaction(function (): array {
            $tokens = NewsletterConsentToken::query()->where('expires_at', '<=', now())->delete();
            $pending = NewsletterSubscriber::query()->where('status', 'pending')->whereNull('confirmed_at')->whereNull('unsubscribed_at')
                ->where('updated_at', '<', now()->subDays(max(2, (int) config('newsletter.pending_retention_days'))))->delete();
            $deliveries = NewsletterDelivery::query()->whereHas('campaign', fn ($query) => $query->whereIn('status', ['sent', 'cancelled']))
                ->where('updated_at', '<', now()->subDays(max(30, (int) config('newsletter.delivery_retention_days'))))->delete();

            return [$tokens, $pending, $deliveries];
        });

        $this->info(sprintf('Removed %d expired grants, %d abandoned signups and %d historical delivery rows.', ...$counts));

        return self::SUCCESS;
    }
}
