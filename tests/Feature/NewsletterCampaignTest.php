<?php

namespace Tests\Feature;

use App\Jobs\SendNewsletterDelivery;
use App\Models\NewsletterCampaign;
use App\Models\NewsletterSubscriber;
use App\Models\Recipe;
use App\Models\User;
use App\Services\NewsletterCampaigns;
use App\Services\NewsletterDeliveryService;
use App\Services\NewsletterSubscriptions;
use App\Support\AppPermissions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Spatie\Permission\Models\Permission;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class NewsletterCampaignTest extends TestCase
{
    use RefreshDatabase;

    public function test_approval_is_independent_and_requires_explicit_release_before_queueing(): void
    {
        Queue::fake();
        [$campaign, $author, $reviewer] = $this->draft();
        $campaigns = app(NewsletterCampaigns::class);
        $campaigns->transition($author, $campaign, 'review');

        try {
            $campaigns->transition($author, $campaign, 'approved');
            $this->fail('The composer was able to approve their campaign.');
        } catch (HttpException $exception) {
            $this->assertSame(403, $exception->getStatusCode());
        }

        $campaigns->transition($reviewer, $campaign, 'approved');
        $this->assertSame('Fresh cooking', $campaign->fresh()->approved_snapshot['en']['copy']['subject']);
        $this->assertSame(0, app(NewsletterDeliveryService::class)->dispatchDue());
        Queue::assertNothingPushed();
        $this->actingAs(User::factory()->contributor()->create())->get('/admin/editorial/newsletter-campaigns')->assertForbidden();
        $this->actingAs($reviewer)->get('/admin/editorial/newsletter-campaigns')->assertOk();
    }

    public function test_localized_delivery_is_idempotent_and_rechecks_subscription_at_send_time(): void
    {
        Queue::fake();
        [$campaign, $author, $reviewer] = $this->draft();
        $campaigns = app(NewsletterCampaigns::class);
        $deliveries = app(NewsletterDeliveryService::class);
        $subscriptions = app(NewsletterSubscriptions::class);
        $active = $this->subscriber('active@example.test', 'confirmed');
        $optedOut = $this->subscriber('optout@example.test', 'confirmed');
        $this->subscriber('pending@example.test', 'pending');

        $campaigns->transition($author, $campaign, 'review');
        $campaigns->transition($reviewer, $campaign, 'approved');
        $this->enableLiveWithLocalTransport();
        $campaigns->authorizeRelease($reviewer, $campaign->fresh(), $campaign->fresh()->send_key);
        $this->assertSame(2, $deliveries->dispatchDue());
        $this->assertSame(0, $deliveries->dispatchDue());
        Queue::assertPushed(SendNewsletterDelivery::class, 2);

        $subscriptions->unsubscribe($subscriptions->issueToken($optedOut, 'unsubscribe'));
        $activeDelivery = $campaign->deliveries()->where('newsletter_subscriber_id', $active->id)->sole();
        $optedOutDelivery = $campaign->deliveries()->where('newsletter_subscriber_id', $optedOut->id)->sole();
        $deliveries->deliver($activeDelivery->id);
        $deliveries->deliver($activeDelivery->id);
        $deliveries->deliver($optedOutDelivery->id);

        $this->assertSame('sent', $activeDelivery->fresh()->status);
        $this->assertSame(1, $activeDelivery->fresh()->attempts);
        $this->assertSame('skipped', $optedOutDelivery->fresh()->status);
        $message = Mail::mailer()->getSymfonyTransport()->messages()->sole()->getOriginalMessage();
        $this->assertSame('Εποχική μαγειρική', $message->getSubject());
        $this->assertStringContainsString('https://kitchen.example/el/newsletter/unsubscribe/', $message->getHtmlBody());
        $this->assertStringContainsString('https://kitchen.example/el/newsletter/unsubscribe/', $message->getTextBody());
        $this->assertSame(0, $deliveries->dispatchDue());
        $this->assertSame('sent', $campaign->fresh()->status);
    }

    public function test_withdrawn_content_pauses_an_authorized_campaign_before_mail_dispatch(): void
    {
        Queue::fake();
        [$campaign, $author, $reviewer, $recipe] = $this->draft();
        $this->subscriber('reader@example.test', 'confirmed');
        $campaigns = app(NewsletterCampaigns::class);
        $campaigns->transition($author, $campaign, 'review');
        $campaigns->transition($reviewer, $campaign, 'approved');
        $this->enableLiveWithLocalTransport();
        $campaigns->authorizeRelease($reviewer, $campaign->fresh(), $campaign->fresh()->send_key);

        $recipe->delete();
        $this->assertSame(0, app(NewsletterDeliveryService::class)->dispatchDue());
        $this->assertSame('paused', $campaign->fresh()->status);
        Queue::assertNothingPushed();
    }

    public function test_ambiguous_provider_failure_is_not_retried_and_preserves_the_unsubscribe_grant(): void
    {
        Queue::fake();
        [$campaign, $author, $reviewer] = $this->draft();
        $subscriber = $this->subscriber('reader@example.test', 'confirmed');
        $campaigns = app(NewsletterCampaigns::class);
        $campaigns->transition($author, $campaign, 'review');
        $campaigns->transition($reviewer, $campaign, 'approved');
        $this->enableLiveWithLocalTransport();
        $campaigns->authorizeRelease($reviewer, $campaign->fresh(), $campaign->fresh()->send_key);
        $deliveries = app(NewsletterDeliveryService::class);
        $deliveries->dispatchDue();
        $delivery = $campaign->deliveries()->sole();

        Event::listen(MessageSending::class, fn () => throw new RuntimeException('Simulated ambiguous failure'));
        $deliveries->deliver($delivery->id);
        $deliveries->deliver($delivery->id);

        $this->assertSame('uncertain', $delivery->fresh()->status);
        $this->assertSame(1, $delivery->fresh()->attempts);
        $this->assertTrue($subscriber->tokens()->where('purpose', 'unsubscribe')->whereNull('used_at')->exists());
    }

    private function draft(): array
    {
        config(['app.url' => 'https://kitchen.example']);
        $author = $this->staff();
        $reviewer = $this->staff();
        $recipe = Recipe::factory()->published()->create();
        $campaign = app(NewsletterCampaigns::class)->save($author, new NewsletterCampaign, [
            'name' => 'Seasonal edition',
            'items' => [['type' => 'recipe_id', 'id' => $recipe->id]],
            'copy' => ['en' => ['subject' => 'Fresh cooking', 'preheader' => 'New recipes'], 'el' => ['subject' => 'Εποχική μαγειρική', 'preheader' => 'Νέες συνταγές']],
        ]);

        return [$campaign, $author, $reviewer, $recipe];
    }

    private function staff(): User
    {
        $user = User::factory()->admin()->create();
        foreach ([AppPermissions::NEWSLETTER_COMPOSE, AppPermissions::NEWSLETTER_APPROVE, AppPermissions::NEWSLETTER_RELEASE] as $permission) {
            $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
        }

        return $user;
    }

    private function subscriber(string $email, string $status): NewsletterSubscriber
    {
        return NewsletterSubscriber::forceCreate([
            'email' => $email, 'email_fingerprint' => hash('sha256', $email), 'locale' => 'el',
            'status' => $status, 'source' => 'test', 'notice_version' => 'test-v1',
            'confirmed_at' => $status === 'confirmed' ? now()->subMinute() : null,
        ]);
    }

    private function enableLiveWithLocalTransport(): void
    {
        config(['newsletter.live_enabled' => true, 'newsletter.sender_details' => 'My Kitchen sandbox', 'queue.default' => 'database', 'mail.default' => 'array']);
    }
}
