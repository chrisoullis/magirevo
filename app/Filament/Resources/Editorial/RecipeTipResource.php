<?php

namespace App\Filament\Resources\Editorial;

use App\Filament\Resources\Editorial\Pages\ListRecipeTips;
use App\Models\RecipeTip;

class RecipeTipResource extends EditorialContentResource
{
    protected static ?string $model = RecipeTip::class;

    public static function getPages(): array
    {
        return ['index' => ListRecipeTips::route('/')];
    }
}
