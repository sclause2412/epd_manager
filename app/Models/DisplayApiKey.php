<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;

/** @property CarbonInterface|null $last_successful_use_at */
#[Fillable(['name', 'description', 'encrypted_key', 'key_hash', 'active'])]
#[Hidden(['encrypted_key', 'key_hash'])]
final class DisplayApiKey extends Model
{
    use HasUlids;

    /**
     * @return BelongsToMany<Content, $this, Pivot, 'pivot'>
     */
    public function contents(): BelongsToMany
    {
        return $this->belongsToMany(Content::class, 'content_display_api_key');
    }

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
            'last_successful_use_at' => 'datetime',
        ];
    }
}
