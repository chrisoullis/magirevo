<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class NewsletterSubscriber extends Model
{
    protected $fillable = ['email', 'email_fingerprint', 'locale', 'source', 'notice_version'];

    protected $hidden = ['email', 'email_fingerprint'];

    protected function casts(): array
    {
        return [
            'confirmed_at' => 'immutable_datetime',
            'unsubscribed_at' => 'immutable_datetime',
        ];
    }

    public function tokens(): HasMany
    {
        return $this->hasMany(NewsletterConsentToken::class);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(NewsletterDelivery::class);
    }
}
