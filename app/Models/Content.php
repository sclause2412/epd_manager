<?php

declare(strict_types=1);

namespace App\Models;

use App\Services\Display\DisplayVariantCache;
use Carbon\CarbonInterface;
use Database\Factories\ContentFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * @property array<string, mixed>|null $layout
 * @property array<string, mixed>|null $data_source
 * @property CarbonInterface|null $last_changed_at
 * @property string|null $base_render_path
 * @property string|null $base_render_hash
 * @property string|null $base_render_input_hash
 * @property CarbonInterface|null $base_rendered_at
 * @property string|null $base_render_status
 * @property string|null $base_render_request_id
 * @property list<string>|null $base_render_warnings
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

    /** @var list<string> */
    private array $displayVariantPaths = [];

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

    /**
     * @return HasMany<DisplayVariant, $this>
     */
    public function displayVariants(): HasMany
    {
        return $this->hasMany(DisplayVariant::class);
    }

    protected static function booted(): void
    {
        self::creating(function (Content $content): void {
            $contentId = DB::table('content_identifiers')->insertGetId(['created_at' => now()]);
            throw_if($contentId < 1, RuntimeException::class, 'A valid content identifier could not be allocated.');
            $content->content_id = $contentId;
        });
        self::updated(function (Content $content): void {
            if ($content->wasChanged('active') && ! $content->active) {
                DB::transaction(function () use ($content): void {
                    $locked = self::query()->lockForUpdate()->find($content->id);
                    if ($locked !== null) {
                        DisplayVariantCache::invalidate($content->id);
                    }
                });
            }
        });
        self::deleting(function (Content $content): void {
            $paths = $content->displayVariants()->get(['path'])
                ->map(static fn (DisplayVariant $variant): string => $variant->path)
                ->all();
            $content->displayVariantPaths = array_values($paths);
        });
        self::deleted(function (Content $content): void {
            DisplayVariantCache::removeUnreferencedFiles($content->displayVariantPaths);
            DB::afterCommit(function () use ($content): void {
                report_unless(Storage::disk()->deleteDirectory('display-variants/'.$content->id), new RuntimeException('The content display variants could not be removed.'));
                if (is_string($content->base_render_path)) {
                    report_unless(Storage::disk()->delete([
                        $content->base_render_path,
                        $content->base_render_path.'.layers.json',
                    ]), new RuntimeException('The content base rendering and display layers could not be removed.'));
                }
            });
        });
    }

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'content_id' => 'integer',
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
            'base_rendered_at' => 'datetime',
            'base_render_warnings' => 'array',
        ];
    }
}
