<?php

namespace App\Filament\Resources\Editorial\Pages;

use App\Filament\Resources\Editorial\NewsletterSubscriberResource;
use Filament\Resources\Pages\ListRecords;

class ListNewsletterSubscribers extends ListRecords
{
    protected static string $resource = NewsletterSubscriberResource::class;
}
