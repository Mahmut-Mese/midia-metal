<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Service extends Model
{
    protected $fillable = ['title', 'slug', 'icon', 'image', 'excerpt', 'content', 'features', 'videos', 'active', 'order'];

    protected $casts = ['features' => 'array', 'videos' => 'array', 'active' => 'boolean'];
}
