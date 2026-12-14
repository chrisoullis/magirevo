<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EditorialArticleTranslation extends Model
{
    public $timestamps = false;

    protected $fillable = ['locale', 'title', 'slug', 'excerpt', 'body', 'seo_title', 'seo_description', 'hero_alt', 'hero_caption'];
}
