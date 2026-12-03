<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\WithoutIncrementing;
use Illuminate\Database\Eloquent\Attributes\WithoutTimestamps;
use Illuminate\Database\Eloquent\Model;

/** @property CarbonInterface $last_accessed_at */
#[Fillable(['id', 'content_id', 'response_id', 'body_hash', 'path', 'width', 'height', 'version', 'size', 'last_accessed_at'])]
#[WithoutIncrementing]
#[WithoutTimestamps]
final class DisplayVariant extends Model
{
    protected $keyType = 'string';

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
