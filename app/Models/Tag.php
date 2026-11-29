<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\TagNormalizer;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;

#[Fillable(['name'])]
final class Tag extends Model
{
    use HasUlids;

    /**
     * @return BelongsToMany<Content, $this, Pivot, 'pivot'>
     */
    public function contents(): BelongsToMany
    {
        return $this->belongsToMany(Content::class, 'content_tag');
    }

    protected static function booted(): void
    {
        self::saving(function (Tag $tag): void {
            $tag->name = TagNormalizer::normalize($tag->name);
        });
    }
}
