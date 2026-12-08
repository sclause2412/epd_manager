<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\WithoutIncrementing;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property CarbonInterface $last_accessed_at
 * @property string $path
 */
#[Fillable(['id', 'content_id', 'response_id', 'body_hash', 'path', 'width', 'height', 'version', 'size', 'last_accessed_at'])]
#[WithoutIncrementing]
#[WithoutTimestamps]
final class DisplayVariant extends Model
{
    protected $keyType = 'string';

    /**
     * @return BelongsTo<Content, $this>
     */
    public function content(): BelongsTo
    {
        return $this->belongsTo(Content::class);
    }

    protected function casts(): array
    {
        return [
            'width' => 'integer',
            'height' => 'integer',
            'version' => 'integer',
            'size' => 'integer',
            'last_accessed_at' => 'datetime',
        ];
    }
}
