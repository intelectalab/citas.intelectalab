<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BusinessType extends Model
{
    use HasUuids;

    public const GROUPS = ['Belleza y cuidado personal', 'Salud y bienestar', 'Mascotas'];

    public const OTHER_GROUP = 'Otro rubro';

    protected $table = 'business_types';

    protected $fillable = [
        'slug',
        'name',
        'short_name',
        'description',
        'icon',
        'color',
        'vocabulary',
        'modules_off',
        'default_rules',
        'dependents',
        'template',
        'sort_order',
        'status',
        'group',
    ];

    protected $casts = [
        'vocabulary'    => 'array',
        'modules_off'   => 'array',
        'default_rules' => 'array',
        'dependents'    => 'array',
        'template'      => 'array',
    ];

    protected $hidden = [
        'template',
        'factory',
    ];

    protected static function booted(): void
    {
        static::saved(fn (BusinessType $type) => \App\Support\BusinessTemplateVersions::record($type));
        static::saved(fn (BusinessType $type) => $type->wasChanged('color') ? \App\Support\RubroPalette::colorEdited($type) : null);
    }

    public static function groupPosition(?string $group): int
    {
        $at = array_search($group, self::GROUPS, true);

        return $at === false ? count(self::GROUPS) : $at;
    }

    public function tenants(): HasMany
    {
        return $this->hasMany(Tenant::class, 'business_type_id');
    }
}
