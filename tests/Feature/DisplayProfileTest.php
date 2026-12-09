<?php

declare(strict_types=1);

use App\Models\DisplayProfile;
use App\Models\User;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;

test('administrators manage ordered logical display colors', function (): void {
    $admin = User::factory()->create(['permission_admin' => true]);
    $page = Livewire::actingAs($admin)->test('pages::display-profiles.index')
        ->set('width', 640)
        ->set('height', 384)
        ->set('colors', ['white', 'black', 'yellow'])
        ->call('save')
        ->assertHasNoErrors();
    $profile = DisplayProfile::query()->sole();

    expect($profile->width)->toBe(640)
        ->and($profile->height)->toBe(384)
        ->and($profile->colors)->toBe(['white', 'black', 'yellow']);

    $page->call('edit', $profile->id)
        ->call('moveColor', 2, -1)
        ->call('removeColor', 2)
        ->call('addColor')
        ->call('save')
        ->assertHasNoErrors();

    expect($profile->refresh()->colors)->toBe(['white', 'yellow', 'black']);

    $page->call('delete', $profile->id)->assertHasNoErrors();

    $this->assertModelMissing($profile);
});

test('display profile management requires an active administrator for every action', function (): void {
    $profile = DisplayProfile::factory()->create();
    $admin = User::factory()->create(['permission_admin' => true]);
    $editor = User::factory()->create(['permission_edit' => true]);
    $inactiveAdmin = User::factory()->create(['permission_admin' => true, 'is_active' => false]);

    expect(Gate::forUser($admin)->allows('manage-display-profiles'))->toBeTrue()
        ->and(Gate::forUser($editor)->allows('manage-display-profiles'))->toBeFalse()
        ->and(Gate::forUser($inactiveAdmin)->allows('manage-display-profiles'))->toBeFalse();
    $this->get(route('display-profiles.index'))->assertRedirect(route('login'));
    $this->actingAs($editor)->get(route('display-profiles.index'))->assertForbidden();

    $page = Livewire::actingAs($admin)->test('pages::display-profiles.index')->assertOk();
    $admin->update(['permission_admin' => false]);
    $page->call('delete', $profile->id)->assertForbidden();

    $this->assertModelExists($profile);
});

test('display profiles reject invalid dimensions and nonlogical colors', function (array $changes, string $field): void {
    $admin = User::factory()->create(['permission_admin' => true]);
    $page = Livewire::actingAs($admin)->test('pages::display-profiles.index');
    foreach ($changes as $property => $value) {
        $page->set($property, $value);
    }

    $page->call('save')->assertHasErrors($field);

    $this->assertDatabaseCount('display_profiles', 0);
})->with([
    'zero width' => [['width' => 0], 'width'],
    'oversized height' => [['height' => 4001], 'height'],
    'empty palette' => [['colors' => []], 'colors'],
    'arbitrary HEX' => [['colors' => ['white', '#000000']], 'colors.1'],
    'unknown logical color' => [['colors' => ['white', 'blue']], 'colors.1'],
]);

test('identical profiles are rejected but palette order and background remain significant', function (): void {
    $admin = User::factory()->create(['permission_admin' => true]);
    $profile = DisplayProfile::factory()->create();
    $page = Livewire::actingAs($admin)->test('pages::display-profiles.index')
        ->call('save')
        ->assertHasErrors('colors')
        ->assertSee('A profile with these dimensions and ordered colors already exists.');

    $page->set('colors', ['black', 'white', 'red'])
        ->call('save')
        ->assertHasNoErrors()
        ->call('edit', $profile->id)
        ->call('save')
        ->assertHasNoErrors();

    $this->assertDatabaseCount('display_profiles', 2);
});
