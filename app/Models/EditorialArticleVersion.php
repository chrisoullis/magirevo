<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EditorialArticleVersion extends Model
{
    public $timestamps = false;

    protected $fillable = ['editorial_article_id', 'approved_by', 'edit_version', 'snapshot', 'created_at'];

    protected function casts(): array
    {
        return [
            'snapshot' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function article(): BelongsTo
    {
        return $this->belongsTo(EditorialArticle::class, 'editorial_article_id');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
