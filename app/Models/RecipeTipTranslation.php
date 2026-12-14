<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class RecipeTipTranslation extends Model
{
    public $timestamps = false;

    protected $fillable = ['locale', 'heading', 'body'];
}
