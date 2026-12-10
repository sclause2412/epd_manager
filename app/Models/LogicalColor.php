<?php

declare(strict_types=1);

namespace App\Models;

use Database\Factories\LogicalColorFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $id
 * @property string $name
 * @property string $reference_hex
 */
#[Fillable(['name', 'reference_hex'])]
final class LogicalColor extends Model
{
    /** @use HasFactory<LogicalColorFactory> */
    use HasFactory, HasUlids;
}
