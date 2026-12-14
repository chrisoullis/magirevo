<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class NewsletterCampaign extends Model
{
    protected $fillable = ['author_id', 'name', 'copy', 'scheduled_at'];

    protected function casts(): array
    {
        return [
            'copy' => 'array',
            'approved_snapshot' => 'array',
            'scheduled_at' => 'immutable_datetime',
            'authorized_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
        ];
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function items(): HasMany
    {
        return $this->hasMany(NewsletterCampaignItem::class);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(NewsletterDelivery::class);
    }
}
