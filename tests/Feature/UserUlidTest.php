<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Support\Str;

test('users use ULID primary keys', function (): void {
    $user = User::factory()->create();

    expect($user->id)->toBeString()
        ->and(Str::isUlid($user->id))->toBeTrue()
        ->and(User::query()->findOrFail($user->id)->is($user))->toBeTrue();
});
