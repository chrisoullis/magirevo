<?php

namespace App\Services;

use App\Jobs\SendNewsletterDelivery;
use App\Mail\NewsletterEdition;
use App\Models\NewsletterCampaign;
use App\Models\NewsletterDelivery;
use App\Models\NewsletterSubscriber;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Throwable;

class NewsletterDeliveryService
{
    public function __construct(
        private NewsletterCampaigns $campaigns,
        private NewsletterConfiguration $configuration,
        private NewsletterSubscriptions $subscriptions,
        private AuditLogger $audit,
    ) {}

    public function dispatchDue(): int
    {
        if (! $this->configuration->canSendLive()) {
            return 0;
        }

        $remaining = 50;
        $ids = NewsletterCampaign::query()->whereIn('status', ['scheduled', 'sending'])
            ->whereNotNull('authorized_at')->whereNotNull('release_authorized_by')
            ->where('scheduled_at', '<=', now())->orderBy('scheduled_at')->limit(10)->pluck('id');

        foreach ($ids as $campaignId) {
            $jobs = $this->queueCampaign($campaignId, $remaining);
            $remaining -= count($jobs);

            foreach ($jobs as $id) {
                SendNewsletterDelivery::dispatch($id);
            }
        }

        return 50 - $remaining;
    }

    private function queueCampaign(int $campaignId, int $limit): array
    {
        return DB::transaction(function () use ($campaignId, $limit): array {
            $campaign = NewsletterCampaign::query()->lockForUpdate()->findOrFail($campaignId);
            if (! in_array($campaign->status, ['scheduled', 'sending'], true)) {
                return [];
            }

            if (! $this->campaigns->approvedReferencesAreCurrent($campaign)) {
                $campaign->forceFill(['status' => 'paused'])->save();
                $this->audit->record('newsletter.campaign_content_withdrawn', ['campaign_id' => $campaign->id]);

                return [];
            }

            $campaign->forceFill(['status' => 'sending'])->save();
            $campaign->deliveries()->where('status', 'sending')->where('attempted_at', '<=', now()->subMinutes(15))
                ->update(['status' => 'uncertain', 'updated_at' => now()]);

            $unscheduled = $this->campaigns->eligibleSubscribers($campaign)
                ->whereDoesntHave('deliveries', fn ($query) => $query->where('newsletter_campaign_id', $campaign->id));

            $queued = $campaign->deliveries()->where('status', 'queued')->where('updated_at', '<=', now()->subMinutes(5))
                ->orderBy('id')->limit($limit)->pluck('id')->all();
            if ($queued !== []) {
                $campaign->deliveries()->whereKey($queued)->update(['updated_at' => now()]);
            }

            foreach ($unscheduled->orderBy('id')->limit($limit - count($queued))->get(['id', 'locale']) as $subscriber) {
                $queued[] = $campaign->deliveries()->create([
                    'newsletter_subscriber_id' => $subscriber->id, 'locale' => $subscriber->locale,
                ])->id;
            }

            if ($queued === [] && ! $unscheduled->reorder()->exists()
                && ! $campaign->deliveries()->whereIn('status', ['queued', 'sending'])->exists()) {
                $campaign->forceFill(['status' => 'sent', 'sent_at' => now()])->save();
                app(AnalyticsTracker::class)->operational('newsletter_campaign_sent', 'email');
                $this->audit->record('newsletter.campaign_completed', ['campaign_id' => $campaign->id]);
            }

            return $queued;
        });
    }

    public function deliver(int $deliveryId): void
    {
        if (! $this->configuration->canSendLive()) {
            return;
        }

        // Persist the attempt before handing mail to the provider. A worker restart
        // cannot retry an ambiguous submission through SMTP.
        $claimed = NewsletterDelivery::query()->whereKey($deliveryId)->where('status', 'queued')
            ->whereHas('campaign', fn ($campaign) => $campaign->where('status', 'sending')
                ->whereNotNull('authorized_at')->whereNotNull('release_authorized_by'))
            ->update(['status' => 'sending', 'attempted_at' => now(), 'attempts' => DB::raw('attempts + 1')]);

        if (! $claimed) {
            return;
        }

        try {
            $token = DB::transaction(function () use ($deliveryId): ?string {
                $delivery = NewsletterDelivery::query()->findOrFail($deliveryId);
                $subscriber = NewsletterSubscriber::query()->lockForUpdate()->find($delivery->newsletter_subscriber_id);

                return $subscriber?->status === 'confirmed' ? $this->subscriptions->issueToken($subscriber, 'unsubscribe') : null;
            });

            DB::transaction(function () use ($deliveryId, $token): void {
                $delivery = NewsletterDelivery::query()->findOrFail($deliveryId);
                $campaign = NewsletterCampaign::query()->lockForUpdate()->findOrFail($delivery->newsletter_campaign_id);
                if ($delivery->refresh()->status !== 'sending') {
                    return;
                }

                if ($campaign->status !== 'sending' || ! $this->campaigns->approvedReferencesAreCurrent($campaign)) {
                    $paused = in_array($campaign->status, ['paused', 'sending'], true);
                    if ($paused) {
                        $campaign->forceFill(['status' => 'paused'])->save();
                    }
                    $delivery->forceFill(['status' => $paused ? 'queued' : 'skipped'])->save();

                    return;
                }

                $subscriber = NewsletterSubscriber::query()->lockForUpdate()->find($delivery->newsletter_subscriber_id);
                if (! $token || ! $subscriber || $subscriber->status !== 'confirmed' || ! $subscriber->email
                    || ! $subscriber->confirmed_at || $subscriber->confirmed_at->gt($campaign->authorized_at)) {
                    $delivery->forceFill(['status' => 'skipped'])->save();
                    app(AnalyticsTracker::class)->operational('newsletter_delivery_skipped', 'email');

                    return;
                }

                $locale = $subscriber->locale;
                $unsubscribe = $this->configuration->link('newsletter.unsubscribe', $locale, $token);
                $message = Mail::to($subscriber->email)->send(new NewsletterEdition($campaign->approved_snapshot[$locale], $locale, $unsubscribe));
                if (! $message) {
                    $delivery->forceFill(['status' => 'failed'])->save();
                    app(AnalyticsTracker::class)->operational('newsletter_delivery_failed', 'email');

                    return;
                }

                $delivery->forceFill([
                    'status' => 'sent', 'locale' => $locale, 'provider_message_id' => $message->getMessageId(),
                    'sent_at' => now(),
                ])->save();
                app(AnalyticsTracker::class)->operational('newsletter_delivery_submitted', 'email');
            });
        } catch (Throwable) {
            NewsletterDelivery::query()->whereKey($deliveryId)->where('status', 'sending')
                ->update(['status' => 'uncertain', 'updated_at' => now()]);
            app(AnalyticsTracker::class)->operational('newsletter_delivery_uncertain', 'email');
            $this->audit->record('newsletter.delivery_uncertain', ['delivery_id' => $deliveryId]);
        }
    }
}
