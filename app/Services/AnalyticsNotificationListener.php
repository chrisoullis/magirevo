<?php

namespace App\Services;

use App\Notifications\MealPlanShareLink;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Str;

class AnalyticsNotificationListener
{
    public function handle(NotificationSent $event): void
    {
        if ($event->channel === 'mail' && $event->notification instanceof MealPlanShareLink && $event->response !== null && Str::isUuid($event->notification->analyticsInteraction ?? '')) {
            app(AnalyticsTracker::class)->operational('weekly_plan_share_email_sent', 'email', $event->notification->analyticsInteraction);
        }
    }
}
