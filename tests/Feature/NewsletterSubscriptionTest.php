<?php

namespace Tests\Feature;

use App\Jobs\RequestNewsletterSubscription;
use App\Models\NewsletterSubscriber;
use App\Notifications\ConfirmNewsletterSubscription;
use App\Services\NewsletterSubscriptions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class NewsletterSubscriptionTest extends TestCase
{
    use RefreshDatabase;

    public function test_bilingual_double_opt_in_preferences_and_unsubscribe(): void
    {
        $this->enableAcquisition();
        config(['analytics.enabled' => true, 'analytics.product_enabled' => true]);
        Notification::fake();
        $result = ['email' => ' Reader@Example.test ', 'consent' => '1'];

        $this->get('/el/articles')->assertOk()->assertSee(__('newsletter.title', [], 'el'));
        $this->withHeader('Host', 'external.example')->post('/el/newsletter', $result)
            ->assertRedirect('/el/articles#newsletter')->assertSessionHas('status', __('newsletter.requested', [], 'el'));

        $subscriber = NewsletterSubscriber::query()->sole();
        $this->assertSame('reader@example.test', $subscriber->email);
        $this->assertSame('pending', $subscriber->status);
        $url = null;
        Notification::assertSentOnDemand(ConfirmNewsletterSubscription::class, function ($notification, $channels, $notifiable) use (&$url): bool {
            $url = $notification->toMail($notifiable)->actionUrl;

            return $notification->locale === 'el' && $notifiable->routeNotificationFor('mail') === 'reader@example.test';
        });
        $this->assertStringStartsWith('https://kitchen.example/el/newsletter/confirm/', $url);
        $path = parse_url($url, PHP_URL_PATH);
        $this->assertDatabaseMissing('newsletter_consent_tokens', ['token_hash' => basename($path)]);
        $this->get($path)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer');
        $this->assertSame('pending', $subscriber->fresh()->status);
        $this->post($path)->assertSessionHas('status', __('newsletter.confirmed', [], 'el'));
        $this->post($path)->assertSessionHas('status', __('newsletter.invalid', [], 'el'));

        $this->post('/en/newsletter', ['email' => 'reader@example.test', 'consent' => '1'])->assertRedirect();
        Notification::assertSentOnDemandOnce(ConfirmNewsletterSubscription::class);
        $this->assertDatabaseCount('newsletter_subscribers', 1);

        $token = app(NewsletterSubscriptions::class)->issueToken($subscriber, 'unsubscribe');
        $this->post('/el/newsletter/preferences/'.$token, ['language' => 'en'])->assertRedirect();
        $this->assertSame('en', $subscriber->fresh()->locale);
        $this->post('/en/newsletter/unsubscribe/'.$token)->assertSessionHas('status', __('newsletter.unsubscribed'));
        $this->assertSame('unsubscribed', $subscriber->fresh()->status);
        $this->assertNull($subscriber->fresh()->email);
        $this->assertDatabaseCount('analytics_events', 0);
        $this->assertDatabaseHas('analytics_daily_metrics', ['metric_code' => 'newsletter_unsubscribed', 'subject_type' => 'feature', 'subject_id' => 0, 'locale' => '']);
        $this->assertStringNotContainsString('reader@example.test', DB::table('analytics_receipts')->get()->toJson());
        $this->post('/en/newsletter', ['email' => 'reader@example.test', 'consent' => '1'])->assertRedirect();
        $this->assertSame('pending', $subscriber->fresh()->status);
    }

    public function test_acquisition_is_closed_by_default_and_rejects_missing_consent_bots_and_excess_requests(): void
    {
        Queue::fake();
        $email = ['email' => 'reader@example.test'];
        $this->post('/en/newsletter', ['email' => 'disabled@example.test', 'consent' => '1'])->assertNotFound();
        $this->enableAcquisition();
        $this->post('/en/newsletter', $email)->assertSessionHasErrorsIn('newsletter', 'consent');
        $this->post('/en/newsletter', [...$email, 'consent' => '1', 'website' => 'bot'])->assertRedirect();
        Queue::assertNothingPushed();
        $this->post('/en/newsletter', [...$email, 'consent' => '1'])->assertRedirect();
        $this->post('/el/newsletter', [...$email, 'consent' => '1'])->assertTooManyRequests();
        Queue::assertPushed(RequestNewsletterSubscription::class, 1);
    }

    public function test_expired_confirmation_and_csrf_protected_opt_out(): void
    {
        $this->enableAcquisition();
        $subscriber = NewsletterSubscriber::forceCreate([
            'email' => 'expiring@example.test', 'email_fingerprint' => hash('sha256', 'fixture'),
            'locale' => 'en', 'status' => 'pending', 'source' => 'testing', 'notice_version' => 'local-example-v1',
        ]);
        $subscriptions = app(NewsletterSubscriptions::class);
        $confirm = $subscriptions->issueToken($subscriber, 'confirm');
        $this->travel(61)->minutes();
        $this->post('/en/newsletter/confirm/'.$confirm)->assertSessionHas('status', __('newsletter.invalid'));
        $this->assertSame('pending', $subscriber->fresh()->status);

        $subscriber->forceFill(['status' => 'confirmed', 'confirmed_at' => now()])->save();
        $unsubscribe = $subscriptions->issueToken($subscriber, 'unsubscribe');
        $this->app->instance('env', 'local');
        $this->post('/en/newsletter/unsubscribe/'.$unsubscribe)->assertStatus(419);
        $this->assertSame('confirmed', $subscriber->fresh()->status);
        $this->withSession(['_token' => 'form-csrf-token'])->post('/en/newsletter/unsubscribe/'.$unsubscribe, ['_token' => 'form-csrf-token'])
            ->assertSessionHas('status', __('newsletter.unsubscribed'));
        $this->assertSame('unsubscribed', $subscriber->fresh()->status);
    }

    public function test_retention_preserves_suppression_and_previous_opt_outs(): void
    {
        $old = now()->subDays(30);
        $makeSubscriber = fn (string $id, array $attributes): NewsletterSubscriber => NewsletterSubscriber::forceCreate([
            'email_fingerprint' => hash('sha256', $id), 'locale' => 'en', 'source' => 'testing',
            'notice_version' => 'local-example-v1', 'status' => 'pending', 'created_at' => $old, 'updated_at' => $old,
            ...$attributes,
        ]);

        $abandoned = $makeSubscriber('abandoned', ['email' => 'abandoned@example.test']);
        $resubscribing = $makeSubscriber('resubscribing', ['email' => 'resubscribing@example.test', 'unsubscribed_at' => $old]);
        $suppressed = $makeSubscriber('suppressed', ['status' => 'suppressed']);
        $abandoned->tokens()->create(['purpose' => 'confirm', 'token_hash' => hash('sha256', 'expired'), 'expires_at' => $old]);

        $this->artisan('newsletter:purge')->assertExitCode(0);
        $this->assertDatabaseHas('newsletter_subscribers', ['id' => $abandoned->id]);
        config(['newsletter.retention_enabled' => true]);
        $this->artisan('newsletter:purge')->assertExitCode(0);
        $this->assertDatabaseMissing('newsletter_subscribers', ['id' => $abandoned->id]);
        $this->assertDatabaseMissing('newsletter_consent_tokens', ['newsletter_subscriber_id' => $abandoned->id]);
        $this->assertDatabaseHas('newsletter_subscribers', ['id' => $resubscribing->id]);
        $this->assertDatabaseHas('newsletter_subscribers', ['id' => $suppressed->id, 'status' => 'suppressed']);
    }

    private function enableAcquisition(): void
    {
        config([
            'newsletter.acquisition_enabled' => true,
            'newsletter.notice_version' => 'local-example-v1',
            'newsletter.privacy_url' => 'https://kitchen.example/privacy',
            'newsletter.fingerprint_key' => str_repeat('secret', 8),
            'app.url' => 'https://kitchen.example',
        ]);
    }
}
