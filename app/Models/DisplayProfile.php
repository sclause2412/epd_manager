<?php

declare(strict_types=1);

namespace App\Models;

use App\Support\LogicalColors;
use Database\Factories\DisplayProfileFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * @property string $id
 * @property int $width
 * @property int $height
 * @property list<string> $colors
 * @property string $identity
 */
#[Fillable(['width', 'height', 'colors'])]
final class DisplayProfile extends Model
{
    /** @use HasFactory<DisplayProfileFactory> */
    use HasFactory, HasUlids;

    protected static function booted(): void
    {
        self::saving(function (DisplayProfile $profile): void {
            Validator::make($profile->only(['width', 'height', 'colors']), [
                'width' => ['required', 'integer', 'min:1', 'max:4000'],
                'height' => ['required', 'integer', 'min:1', 'max:4000'],
                'colors' => ['required', 'array', 'list', 'min:1'],
                'colors.*' => ['required', 'string', Rule::in(array_keys(LogicalColors::REFERENCE_HEX))],
            ])->validate();
            $profile->identity = hash('sha256', json_encode(
                [$profile->width, $profile->height, $profile->colors],
                JSON_THROW_ON_ERROR,
            ));
        });
    }

    protected function casts(): array
    {
        return [
            'width' => 'integer',
            'height' => 'integer',
            'colors' => 'array',
        ];
    }
}
