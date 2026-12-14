<?php

namespace App\Filament\Resources\Editorial\Pages;

use App\Filament\Resources\Editorial\NewsletterCampaignResource;
use Filament\Resources\Pages\ListRecords;

class ListNewsletterCampaigns extends ListRecords
{
    protected static string $resource = NewsletterCampaignResource::class;
}
