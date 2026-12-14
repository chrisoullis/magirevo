<?php

namespace App\Http\Controllers;

use App\Models\EditorialArticle;
use App\Models\RecipeTip;
use App\Support\AppPermissions;
use Illuminate\Http\Response;

class EditorialPreviewController
{
    public function __invoke(string $locale, string $kind, int $id): Response
    {
        abort_unless(auth()->user()?->isStaff() && auth()->user()->can(AppPermissions::EDITORIAL_EDIT), 403);

        $model = $kind === 'article' ? EditorialArticle::class : RecipeTip::class;
        $translation = $model::query()->findOrFail($id)->translate($locale, false);

        return response()->view('editorial.preview', compact('translation'), 200, [
            'Cache-Control' => 'private, no-store',
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow, noarchive',
        ]);
    }
}
