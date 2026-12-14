<?php

namespace App\Filament\Resources\Editorial;

use App\Filament\Resources\Editorial\Pages\ListEditorialArticles;
use App\Models\EditorialArticle;

class EditorialArticleResource extends EditorialContentResource
{
    protected static ?string $model = EditorialArticle::class;

    public static function getPages(): array
    {
        return ['index' => ListEditorialArticles::route('/')];
    }
}
