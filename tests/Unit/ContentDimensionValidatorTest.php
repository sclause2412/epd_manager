<?php

declare(strict_types=1);

use App\Support\ContentDimensionValidator;

test('aspect ratios are normalized', function (): void {
    expect(ContentDimensionValidator::normalizeAspectRatio('8:6'))->toBe('4:3')
        ->and(ContentDimensionValidator::normalizeAspectRatio('1.3333'))->toBe('4:3')
        ->and(ContentDimensionValidator::normalizeAspectRatio(null))->toBeNull();
});

test('logical content display compatibility uses base dimensions and ranges', function (): void {
    expect(ContentDimensionValidator::isCompatible(
        800,
        600,
        800,
        800,
        600,
        600,
        '4:3',
        0,
        800,
        600,
    ))->toBeTrue();

    expect(ContentDimensionValidator::isCompatible(
        800,
        600,
        800,
        800,
        600,
        600,
        null,
        0,
        600,
        800,
    ))->toBeFalse();
});

test('physical display dimensions are checked in content orientation', function (int $rotation, bool $compatible): void {
    expect(ContentDimensionValidator::isCompatible(480, 800, 480, 480, 800, 800, null, 0, 800, 480, $rotation))
        ->toBe($compatible);
})->with([
    'zero' => [0, false],
    'ninety' => [90, true],
    'one eighty' => [180, false],
    'two seventy' => [270, true],
]);

test('compatible height ranges use the selected width aspect ratio and tolerance', function (): void {
    expect(ContentDimensionValidator::calculateCompatibleHeightRange(1920, '16:9', 0))
        ->toBe(['minimum' => 1080, 'maximum' => 1080])
        ->and(ContentDimensionValidator::calculateCompatibleHeightRange(800, '4:3', 10))
        ->toBe(['minimum' => 546, 'maximum' => 666]);
});

test('maximum aspect tolerance permits every supported display height', function (): void {
    expect(ContentDimensionValidator::calculateCompatibleHeightRange(800, '4:3', 100))
        ->toBe(['minimum' => 300, 'maximum' => 4000]);
});

test('compatible height calculation rejects widths with no integer match', function (): void {
    expect(fn () => ContentDimensionValidator::calculateCompatibleHeightRange(1, '16:9', 0))
        ->toThrow(DomainException::class);
});

test('display validation reports actual aspect ratio and deviation', function (): void {
    $result = ContentDimensionValidator::evaluateDisplayCompatibility(
        800,
        600,
        1,
        4000,
        1,
        4000,
        '16:9',
        5,
        800,
        600,
    );

    expect($result['compatible'])->toBeFalse()
        ->and($result['aspectRatio'])->toBe('4:3')
        ->and(round($result['deviation'], 2))->toBe(25.0)
        ->and($result['reference'])->toBe('configured');
});

test('display validation uses base dimensions as the aspect ratio when none is configured', function (): void {
    $result = ContentDimensionValidator::evaluateDisplayCompatibility(
        800, 600, 1, 4000, 1, 4000, null, 0, 800, 600,
    );

    expect($result['compatible'])->toBeTrue()
        ->and($result['aspectRatio'])->toBe('4:3')
        ->and($result['deviation'])->toBe(0.0)
        ->and($result['reference'])->toBe('base');
});

test('display validation rejects a ratio that normalizes to zero', function (): void {
    expect(fn () => ContentDimensionValidator::evaluateDisplayCompatibility(
        800,
        600,
        1,
        4000,
        1,
        4000,
        '0.00001',
        0,
        800,
        600,
    ))->toThrow(InvalidArgumentException::class);
});
