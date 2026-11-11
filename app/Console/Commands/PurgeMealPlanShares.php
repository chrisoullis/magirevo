<?php

namespace App\Console\Commands;

use App\Models\MealPlanShare;
use Illuminate\Console\Command;

class PurgeMealPlanShares extends Command
{
    protected $signature = 'sharing:purge-expired-week-snapshots';

    protected $description = 'Remove expired or revoked read-only meal plan snapshots after the retention window';

    public function handle(): int
    {
        $cutoff = now()->subDays(config('sharing.week_retention_days', 30));
        $deleted = MealPlanShare::query()
            ->where(fn ($query) => $query->where('expires_at', '<', $cutoff)->orWhere('revoked_at', '<', $cutoff))
            ->delete();

        $this->info("Removed {$deleted} expired meal plan snapshots.");

        return self::SUCCESS;
    }
}
