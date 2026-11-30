<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Database\Factories\ContentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * @property array<string, mixed>|null $layout
 * @property array<string, mixed>|null $data_source
 * @property CarbonInterface|null $last_changed_at
 */
#[Fillable([
    'name',
    'description',
    'active',
    'base_width',
    'base_height',
    'allowed_width_min',
    'allowed_width_max',
    'allowed_height_min',
    'allowed_height_max',
    'aspect_ratio',
    'aspect_ratio_tolerance',
    'rotation',
    'rendering_mode',
    'schedule_interval',
    'language',
    'dithering',
    'data_source',
    'layout',
])]
final class Content extends Model
{
    /** @use HasFactory<ContentFactory> */
    use HasFactory, HasUlids;

    /**
     * @return BelongsToMany<User, $this, Pivot, 'pivot'>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'content_user')->withTimestamps();
    }

    /**
     * @return BelongsToMany<Tag, $this, Pivot, 'pivot'>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'content_tag');
    }

    /**
     * @return BelongsToMany<DisplayApiKey, $this, Pivot, 'pivot'>
     */
    public function displayApiKeys(): BelongsToMany
    {
        return $this->belongsToMany(DisplayApiKey::class, 'content_display_api_key');
    }

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'base_width' => 'integer',
            'base_height' => 'integer',
            'allowed_width_min' => 'integer',
            'allowed_width_max' => 'integer',
            'allowed_height_min' => 'integer',
            'allowed_height_max' => 'integer',
            'aspect_ratio_tolerance' => 'decimal:2',
            'rotation' => 'integer',
            'schedule_interval' => 'integer',
            'data_source' => 'array',
            'layout' => 'array',
            'last_changed_at' => 'datetime',
        ];
    }
}
