<?php

declare(strict_types=1);

use App\Models\User;

test('guests are redirected to the login page', function (): void {
    $response = $this->get(route('dashboard'));
    $response->assertRedirect(route('login'));
});

test('authenticated users can visit the dashboard', function (): void {
    $user = User::factory()->create();
    $this->actingAs($user);

    $response = $this->get(route('dashboard'));
    $response->assertOk();
});

test('elevation appears once in the main sidebar above the account menu', function (): void {
    $user = User::factory()->create(['permission_admin' => true]);

    $response = $this->actingAs($user)->get(route('dashboard'));

    $response->assertOk()->assertSeeInOrder([
        'wire:click="openElevationModal"',
        'data-test="sidebar-menu-button"',
    ], false);
    expect(substr_count($response->getContent(), 'wire:click="openElevationModal"'))->toBe(1);
});
