<?php

namespace App\Filament\Resources\Editorial\Pages;

use App\Filament\Resources\Editorial\EditorialArticleResource;
use Filament\Resources\Pages\ListRecords;

class ListEditorialArticles extends ListRecords
{
    protected static string $resource = EditorialArticleResource::class;
}
