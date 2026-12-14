<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NewsletterCampaignItem extends Model
{
    public $timestamps = false;

    protected $fillable = ['newsletter_campaign_id', 'editorial_article_id', 'recipe_id', 'recipe_tip_id', 'sort_order'];

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(NewsletterCampaign::class, 'newsletter_campaign_id');
    }

    public function article(): BelongsTo
    {
        return $this->belongsTo(EditorialArticle::class, 'editorial_article_id');
    }

    public function recipe(): BelongsTo
    {
        return $this->belongsTo(Recipe::class);
    }

    public function tip(): BelongsTo
    {
        return $this->belongsTo(RecipeTip::class, 'recipe_tip_id');
    }
}
