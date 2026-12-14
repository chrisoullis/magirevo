<?php

namespace App\Http\Controllers;

use App\Models\NewsletterCampaign;
use App\Services\NewsletterCampaigns;
use App\Support\AppPermissions;
use Illuminate\Http\Response;

class NewsletterCampaignPreviewController
{
    public function __invoke(string $locale, NewsletterCampaign $campaign, NewsletterCampaigns $campaigns): Response
    {
        abort_unless(auth()->user()?->isStaff() && auth()->user()->can(AppPermissions::NEWSLETTER_COMPOSE), 403);
        $available = ! $campaign->approved_snapshot || $campaigns->approvedReferencesAreCurrent($campaign);
        $snapshot = $available ? ($campaign->approved_snapshot ?? $campaigns->snapshot($campaign)) : $campaigns->snapshot($campaign);

        return response()->view('newsletter.mail.html', [
            'edition' => $snapshot[$locale], 'language' => $locale, 'sandbox' => true, 'unsubscribe' => null,
        ], 200, ['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow, noarchive', 'Referrer-Policy' => 'no-referrer']);
    }
}
