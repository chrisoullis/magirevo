<?php

namespace App\Services;

use App\Models\NewsletterConsentToken;
use App\Models\NewsletterSubscriber;
use App\Notifications\ConfirmNewsletterSubscription;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

class NewsletterSubscriptions
{
    public function __construct(private NewsletterConfiguration $configuration) {}

    public function request(#[\SensitiveParameter] string $email, string $locale): void
    {
        if (! $this->configuration->canAcquire()) {
            return;
        }

        $email = strtolower(trim($email));
        $fingerprint = $this->fingerprint($email);

        DB::transaction(function () use ($email, $fingerprint, $locale): void {
            $subscriber = NewsletterSubscriber::query()->firstOrCreate(['email_fingerprint' => $fingerprint], [
                'email' => $email, 'locale' => $locale, 'source' => 'website', 'notice_version' => config('newsletter.notice_version'),
            ]);
            $subscriber = NewsletterSubscriber::query()->lockForUpdate()->findOrFail($subscriber->id);
            if (in_array($subscriber->status, ['confirmed', 'suppressed'], true)
                || $subscriber->tokens()->where('purpose', 'confirm')->whereNull('used_at')->where('created_at', '>', now()->subMinutes(15))->exists()) {
                return;
            }

            $subscriber->forceFill([
                'status' => 'pending', 'email' => $email, 'locale' => $locale,
                'notice_version' => config('newsletter.notice_version'),
            ])->save();
            $subscriber->tokens()->where('purpose', 'confirm')->whereNull('used_at')->update(['used_at' => now()]);
            $token = $this->issueToken($subscriber, 'confirm');
            $url = $this->configuration->link('newsletter.confirm', $locale, $token);
            Notification::route('mail', $email)->notify((new ConfirmNewsletterSubscription($url))->locale($locale));
        });
    }

    public function fingerprint(#[\SensitiveParameter] string $email): string
    {
        $key = (string) config('newsletter.fingerprint_key');
        if (strlen($key) < 32) {
            throw new \LogicException('Newsletter fingerprint key is missing.');
        }

        return hash_hmac('sha256', strtolower(trim($email)), $key);
    }

    public function issueToken(NewsletterSubscriber $subscriber, string $purpose): string
    {
        $token = bin2hex(random_bytes(32));
        $subscriber->tokens()->create([
            'purpose' => $purpose,
            'token_hash' => hash('sha256', $token),
            'expires_at' => $purpose === 'confirm' ? now()->addMinutes(config('newsletter.confirmation_minutes')) : now()->addYears(10),
        ]);

        return $token;
    }

    public function findToken(#[\SensitiveParameter] string $token, string $purpose): ?NewsletterConsentToken
    {
        return NewsletterConsentToken::query()->where('token_hash', hash('sha256', $token))
            ->where('purpose', $purpose)->whereNull('used_at')->where('expires_at', '>', now())->first();
    }

    public function confirm(#[\SensitiveParameter] string $token): bool
    {
        if (! config('newsletter.acquisition_enabled')) {
            return false;
        }

        return $this->withToken($token, 'confirm', function (NewsletterSubscriber $subscriber): bool {
            if ($subscriber->status !== 'pending' || ! $subscriber->email
                || $subscriber->notice_version !== config('newsletter.notice_version')) {
                return false;
            }

            $subscriber->forceFill(['status' => 'confirmed', 'confirmed_at' => now(), 'unsubscribed_at' => null])->save();
            $subscriber->tokens()->whereNull('used_at')->update(['used_at' => now()]);
            app(AnalyticsTracker::class)->operational('newsletter_subscription_confirmed', 'email');

            return true;
        });
    }

    public function unsubscribe(#[\SensitiveParameter] string $token): bool
    {
        return $this->withToken($token, 'unsubscribe', function (NewsletterSubscriber $subscriber): bool {
            $this->suppressLocked($subscriber, 'unsubscribed');
            app(AnalyticsTracker::class)->operational('newsletter_unsubscribed', 'email');

            return true;
        });
    }

    public function preferences(#[\SensitiveParameter] string $token, string $locale): bool
    {
        return $this->withToken($token, 'unsubscribe', function (NewsletterSubscriber $subscriber) use ($locale): bool {
            if ($subscriber->status !== 'confirmed') {
                return false;
            }

            $subscriber->update(['locale' => $locale]);

            return true;
        });
    }

    public function suppress(NewsletterSubscriber $subscriber): void
    {
        DB::transaction(fn () => $this->suppressLocked(
            NewsletterSubscriber::query()->lockForUpdate()->findOrFail($subscriber->id), 'suppressed',
        ));
    }

    private function suppressLocked(NewsletterSubscriber $subscriber, string $state): void
    {
        $subscriber->forceFill(['status' => $state, 'email' => null, 'unsubscribed_at' => now()])->save();
        $subscriber->tokens()->whereNull('used_at')->update(['used_at' => now()]);
    }

    private function withToken(#[\SensitiveParameter] string $token, string $purpose, \Closure $action): bool
    {
        $grant = $this->findToken($token, $purpose);
        if (! $grant) {
            return false;
        }

        return DB::transaction(function () use ($grant, $token, $purpose, $action): bool {
            $subscriber = NewsletterSubscriber::query()->lockForUpdate()->find($grant->newsletter_subscriber_id);

            return $subscriber && ($liveGrant = $this->findToken($token, $purpose)) && $action($subscriber, $liveGrant);
        });
    }
}
