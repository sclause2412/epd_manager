<?php

declare(strict_types=1);

use App\Support\TagNormalizer;

test('tag names are normalized to lowercase ASCII slugs', function (): void {
    expect(TagNormalizer::normalize('  Höhen Straße!  '))->toBe('hoehen-strasse')
        ->and(TagNormalizer::normalize('Über  Technik'))->toBe('ueber-technik');
});

test('overlong normalized tags are rejected', function (): void {
    TagNormalizer::normalize('abcdefghijklmnopqrstuvwxyz');
})->throws(InvalidArgumentException::class);
