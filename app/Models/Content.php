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
 * @property string|null $finished_render_path
 * @property string|null $finished_render_hash
 * @property string|null $finished_render_input_hash
 * @property CarbonInterface|null $finished_rendered_at
 * @property CarbonInterface|null $finished_render_checked_at
 * @property string|null $finished_render_status
 * @property string|null $finished_render_request_id
 * @property list<string>|null $finished_render_warnings
 * @property array<string, mixed>|null $finished_render_snapshot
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

    private ?string $finishedRenderPath = null;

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

    public function overviewPreviewPath(): string
    {
        return 'overview-previews/'.$this->id.'.png';
    }

    protected static function booted(): void
    {
        self::creating(function (Content $content): void {
            $contentId = DB::table('content_identifiers')->insertGetId(['created_at' => now()]);
            throw_if($contentId < 1, RuntimeException::class, 'A valid content identifier could not be allocated.');
            $content->content_id = $contentId;
        });
        self::updating(function (Content $content): void {
            if ($content->isDirty('active')) {
                $generation = $content->getOriginal('activation_generation') ?? 0;
                throw_unless(is_int($generation) && $generation >= 0 && $generation < PHP_INT_MAX, RuntimeException::class, 'The content activation generation is invalid.');
                $content->activation_generation = $generation + 1;
            }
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
            $path = self::query()->whereKey($content->id)->value('finished_render_path');
            throw_unless($path === null || is_string($path), RuntimeException::class, 'The finished content rendering path is invalid.');
            $content->finishedRenderPath = $path;
            $paths = $content->displayVariants()->get(['path'])
                ->map(static fn (DisplayVariant $variant): string => $variant->path)
                ->all();
            $content->displayVariantPaths = array_values($paths);
        });
        self::deleted(function (Content $content): void {
            DisplayVariantCache::removeUnreferencedFiles($content->displayVariantPaths);
            DB::afterCommit(function () use ($content): void {
                report_unless(Storage::disk()->deleteDirectory('display-variants/'.$content->id), new RuntimeException('The content display variants could not be removed.'));
                if ($content->finishedRenderPath !== null) {
                    report_unless(Storage::disk()->delete($content->finishedRenderPath), new RuntimeException('The finished content rendering could not be removed.'));
                }
                report_unless(Storage::disk()->delete($content->overviewPreviewPath()), new RuntimeException('The overview preview could not be removed.'));
            });
        });
    }

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'activation_generation' => 'integer',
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
            'finished_rendered_at' => 'datetime',
            'finished_render_checked_at' => 'datetime',
            'finished_render_warnings' => 'array',
            'finished_render_snapshot' => 'array',
        ];
    }
}
