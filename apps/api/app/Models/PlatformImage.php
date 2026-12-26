<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PlatformImage extends Model
{
    protected $table = 'platform_images';

    protected $primaryKey = 'slot';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    protected $fillable = ['slot', 'path', 'focus_x', 'focus_y', 'alt', 'updated_by', 'updated_at'];

    protected $casts = ['focus_x' => 'integer', 'focus_y' => 'integer', 'updated_at' => 'datetime'];
}
