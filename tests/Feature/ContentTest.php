<?php

declare(strict_types=1);

use App\Models\Content;
use App\Models\User;
use App\Policies\ContentPolicy;
use Illuminate\Support\Facades\Schema;
use Livewire\Livewire;

test('create-only user can create content but sees no existing content access', function (): void {
    $user = User::factory()->create([
        'permission_create' => true,
    ]);
    expect($user->is_active)->toBeTrue()
        ->and($user->permission_create)->toBeTrue();
    expect((new ContentPolicy)->create($user))->toBeTrue();

    $this->actingAs($user)
        ->get('/contents')
        ->assertForbidden();

    Livewire::actingAs($user)
        ->test('pages::contents.create')
        ->set('name', 'Entrance display')
        ->set('baseWidth', 800)
        ->set('baseHeight', 480)
        ->call('save')
        ->assertRedirect();

    $content = Content::query()->sole();
    expect($content->name)->toBe('Entrance display')
        ->and($content->allowed_width_min)->toBe(800)
        ->and($content->allowed_height_max)->toBe(480)
        ->and($content->aspect_ratio)->toBe('5:3')
        ->and($content->users()->whereKey($user->id)->exists())->toBeTrue();
});

test('edit user can edit only assigned content', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $assigned = Content::factory()->create();
    $assigned->users()->attach($user);
    $other = Content::factory()->create();
    expect((new ContentPolicy)->update($user, $assigned))->toBeTrue()
        ->and((new ContentPolicy)->update($user, $other))->toBeFalse();

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $assigned])
        ->assertOk();

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $other])
        ->assertForbidden();
});

test('display validation checks a compatible display without changing content settings', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create([
        'base_width' => 800,
        'base_height' => 600,
        'allowed_width_min' => 800,
        'allowed_width_max' => 2000,
        'allowed_height_min' => 450,
        'allowed_height_max' => 1200,
        'aspect_ratio' => '16:9',
        'aspect_ratio_tolerance' => 5,
    ]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->assertSee(__('Check display compatibility'))
        ->assertSee(__('Display validation'))
        ->set('name', 'Unsaved name')
        ->set('allowedWidthMin', 900)
        ->set('displayCheckWidth', 1400)
        ->set('displayCheckHeight', 1000)
        ->call('checkDisplayCompatibility')
        ->assertHasNoErrors()
        ->assertSet('displayCheckResult.compatible', true)
        ->assertSet('displayCheckResult.aspectRatio', '7:5')
        ->assertSet('displayCheckResult.reference', 'base')
        ->assertSet('name', 'Unsaved name')
        ->assertSet('allowedWidthMin', 900)
        ->assertSee('Display OK')
        ->assertSee(__('Required aspect ratio'))
        ->assertSee(__('Accept tolerance'))
        ->assertDontSee('16:9')
        ->assertSee('4:3')
        ->assertSee('5.00%');

    expect($content->refresh()->name)->not->toBe('Unsaved name')
        ->and($content->allowed_width_min)->toBe(800);
});

test('display validation reports an incompatible display with its aspect ratio deviation', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create([
        'allowed_width_min' => 1,
        'allowed_width_max' => 4000,
        'allowed_height_min' => 1,
        'allowed_height_max' => 4000,
        'aspect_ratio' => '16:9',
        'aspect_ratio_tolerance' => 5,
    ]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->set('displayCheckWidth', 800)
        ->set('displayCheckHeight', 600)
        ->call('checkDisplayCompatibility')
        ->assertHasNoErrors()
        ->assertSet('displayCheckResult.compatible', false)
        ->assertSee('Display not OK')
        ->assertSee(__('Accept tolerance'))
        ->assertSee('5.00%')
        ->assertSee('4:3')
        ->assertSee('5:3')
        ->assertSee('20.00%');
});

test('display validation explains when a dimension exceeds its allowed range despite fitting ratio tolerance', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create([
        'base_width' => 800,
        'base_height' => 480,
        'allowed_width_min' => 800,
        'allowed_width_max' => 800,
        'allowed_height_min' => 480,
        'allowed_height_max' => 480,
        'aspect_ratio_tolerance' => 1,
    ]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->set('displayCheckWidth', 800)
        ->set('displayCheckHeight', 481)
        ->call('checkDisplayCompatibility')
        ->assertHasNoErrors()
        ->assertSet('displayCheckResult.compatible', false)
        ->assertSee('Display not OK')
        ->assertSee(__('Allowed display height'))
        ->assertSee('480 - 480 px')
        ->assertSee(__('Display height too high; max. :max px allowed.', ['max' => 480]))
        ->assertSee('0.21%');
});

test('editor updates and saves the aspect ratio from the base content dimensions', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create([
        'base_width' => 800,
        'base_height' => 600,
        'aspect_ratio' => '16:9',
    ]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->assertSee('4:3')
        ->set('baseWidth', 1000)
        ->set('baseHeight', 500)
        ->assertSee('2:1')
        ->call('save')
        ->assertRedirect();

    expect($content->refresh()->aspect_ratio)->toBe('2:1')
        ->and($content->base_width)->toBe(1000)
        ->and($content->base_height)->toBe(500);
});

test('contents do not store rendering modes or schedules', function (): void {
    expect(Schema::hasColumn('contents', 'rendering_mode'))->toBeFalse()
        ->and(Schema::hasColumn('contents', 'schedule_interval'))->toBeFalse();
});

test('admin can duplicate content as an independent new content', function (): void {
    $admin = User::factory()->create([
        'permission_admin' => true,
        'permission_create' => true,
    ]);
    $original = Content::factory()->create([
        'name' => 'Lobby',
        'base_width' => 800,
        'base_height' => 600,
        'layout' => ['elements' => [['x' => 10, 'y' => 20, 'width' => 100, 'height' => 50]]],
        'data_source' => ['weather' => ['location' => 'Vienna']],
    ]);

    Livewire::actingAs($admin)
        ->test('pages::contents.show', ['content' => $original])
        ->set('targetWidth', 400)
        ->set('targetHeight', 300)
        ->set('scaling', 'proportional')
        ->call('duplicate')
        ->assertRedirect();

    $duplicate = Content::query()->where('name', 'Lobby')->where('id', '!=', $original->id)->firstOrFail();
    expect($duplicate->id)->not->toBe($original->id)
        ->and($duplicate->base_width)->toBe(400)
        ->and($duplicate->base_height)->toBe(300)
        ->and($duplicate->aspect_ratio)->toBe('4:3')
        ->and($duplicate->layout)->toBe([
            'elements' => [['x' => 5, 'y' => 10, 'width' => 50, 'height' => 25]],
        ])
        ->and($duplicate->users()->whereKey($admin->id)->exists())->toBeTrue();
});

test('admin navigation exposes contents and setup links', function (): void {
    $admin = User::factory()->create([
        'permission_admin' => true,
        'permission_setup' => true,
    ]);

    $this->actingAs($admin)
        ->get('/dashboard')
        ->assertOk()
        ->assertSee(__('Contents'))
        ->assertSee(__('Setup'))
        ->assertSee(route('contents.index'))
        ->assertSee(route('setup'));

    $this->actingAs($admin)
        ->get(route('contents.index'))
        ->assertOk();

    $this->actingAs($admin)
        ->get(route('setup'))
        ->assertOk();
});
