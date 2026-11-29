<?php

declare(strict_types=1);

use App\Models\User;
use Laravel\Fortify\Features;

beforeEach(function (): void {
    $this->skipUnlessFortifyHas(Features::registration());
});

test('registration screen can be rendered', function (): void {
    $response = $this->get(route('register'));

    $response->assertOk();
});

test('new users can register', function (): void {
    $response = $this->post(route('register.store'), [
        'name' => 'John Doe',
        'email' => 'test@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $response->assertSessionHasNoErrors()
        ->assertRedirect(route('dashboard', absolute: false));

    $this->assertAuthenticated();
});

test('the first registered user becomes an admin', function (): void {
    $this->post(route('register.store'), [
        'name' => 'First User',
        'email' => 'first@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertSessionHasNoErrors();

    $user = User::query()->where('email', 'first@example.com')->sole();

    expect($user->permission_admin)->toBeTrue()
        ->and($user->permission_create)->toBeFalse()
        ->and($user->permission_edit)->toBeFalse()
        ->and($user->permission_delete)->toBeFalse()
        ->and($user->permission_setup)->toBeFalse();
});

test('subsequent registered users do not become admins', function (): void {
    User::factory()->create(['permission_admin' => true]);

    $this->post(route('register.store'), [
        'name' => 'Second User',
        'email' => 'second@example.com',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertSessionHasNoErrors();

    expect(User::query()->where('email', 'second@example.com')->sole()->permission_admin)->toBeFalse();
});
