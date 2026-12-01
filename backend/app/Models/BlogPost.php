<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class BlogPost extends Model
{
    protected $fillable = ['title', 'slug', 'image', 'excerpt', 'content', 'author', 'category', 'videos', 'active', 'published_at'];

    protected $casts = ['videos' => 'array', 'active' => 'boolean', 'published_at' => 'datetime'];
}
