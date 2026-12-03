<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property list<string> $recipients
 * @property bool $critical
 * @property int $attempts
 * @property CarbonInterface|null $last_notified_at
 * @property CarbonInterface|null $resolved_at
 */
#[Fillable(['content_id', 'content_name', 'critical', 'attempts', 'recipients', 'last_notified_at', 'resolved_at', 'stage', 'variant_key'])]
final class BaseRenderProblem extends Model
{
    use HasUlids;

    protected function casts(): array
    {
        return [
            'recipients' => 'array',
            'critical' => 'boolean',
            'attempts' => 'integer',
            'last_notified_at' => 'datetime',
            'resolved_at' => 'datetime',
        ];
    }
}
