<?php

declare(strict_types=1);

use App\Http\Middleware\EnsureElevation;
use App\Models\User;
use App\Services\ElevationService;
use Illuminate\Http\Request;
use Illuminate\Session\SessionManager;
use Livewire\Livewire;
use PragmaRX\Google2FA\Google2FA;

test('admins and setup users can see and activate elevation', function (array $permissions): void {
    $google2fa = resolve(Google2FA::class);
    $secret = $google2fa->generateSecretKey();
    $user = User::factory()->create($permissions);
    $user->forceFill([
        'two_factor_secret' => encrypt($secret),
        'two_factor_confirmed_at' => now(),
    ])->save();
    $this->withSession([]);

    Livewire::actingAs($user)
        ->test('elevation-control')
        ->assertSee('Elevate session')
        ->call('openElevationModal')
        ->set('code', $google2fa->getCurrentOtp($secret))
        ->call('activateElevation')
        ->assertHasNoErrors()
        ->assertSet('isElevated', true);
})->with([
    'admin' => [['permission_admin' => true]],
    'setup' => [['permission_setup' => true]],
]);

test('users without admin or setup permission cannot see or activate elevation', function (array $permissions): void {
    $google2fa = resolve(Google2FA::class);
    $secret = $google2fa->generateSecretKey();
    $user = User::factory()->create($permissions);
    $user->forceFill([
        'two_factor_secret' => encrypt($secret),
        'two_factor_confirmed_at' => now(),
    ])->save();
    $this->withSession([]);

    $component = Livewire::actingAs($user)
        ->test('elevation-control')
        ->assertDontSee('Elevate session');

    $component->call('openElevationModal')->assertForbidden();

    $session = resolve(SessionManager::class)->driver();
    expect(resolve(ElevationService::class)->activate($user, $google2fa->getCurrentOtp($secret), $session))->toBeFalse();

    Livewire::actingAs($user)
        ->test('elevation-control')
        ->set('code', $google2fa->getCurrentOtp($secret))
        ->call('activateElevation')
        ->assertForbidden();

    expect(resolve(SessionManager::class)->driver()->has('security.elevation'))->toBeFalse();
})->with([
    'no permissions' => [[]],
    'create' => [['permission_create' => true]],
    'edit' => [['permission_edit' => true]],
    'delete' => [['permission_delete' => true]],
    'all other permissions' => [['permission_create' => true, 'permission_edit' => true, 'permission_delete' => true]],
]);

test('permission changes are checked before activation even when the modal is open', function (): void {
    $google2fa = resolve(Google2FA::class);
    $secret = $google2fa->generateSecretKey();
    $user = User::factory()->create(['permission_setup' => true]);
    $user->forceFill([
        'two_factor_secret' => encrypt($secret),
        'two_factor_confirmed_at' => now(),
    ])->save();
    $this->withSession([]);

    $component = Livewire::actingAs($user)
        ->test('elevation-control')
        ->call('openElevationModal')
        ->assertSet('showElevationModal', true);

    $polledComponent = Livewire::actingAs($user)
        ->test('elevation-control')
        ->call('openElevationModal');

    User::query()->whereKey($user->id)->update(['permission_setup' => false]);

    $polledComponent->call('refreshElevationStatus')
        ->assertSet('showElevationModal', false)
        ->assertDontSee('Elevate session');

    $component->set('code', $google2fa->getCurrentOtp($secret))
        ->call('activateElevation')
        ->assertForbidden();

    expect(resolve(SessionManager::class)->driver()->has('security.elevation'))->toBeFalse();
});

test('elevation remains active until both admin and setup permissions are removed', function (): void {
    $google2fa = resolve(Google2FA::class);
    $secret = $google2fa->generateSecretKey();
    $user = User::factory()->create(['permission_admin' => true, 'permission_setup' => true]);
    $user->forceFill([
        'two_factor_secret' => encrypt($secret),
        'two_factor_confirmed_at' => now(),
    ])->save();
    $session = resolve(SessionManager::class)->driver();
    $session->start();
    $service = resolve(ElevationService::class);
    expect($service->activate($user, $google2fa->getCurrentOtp($secret), $session))->toBeTrue();
    $request = Request::create('/elevation-check');
    $request->setLaravelSession($session);
    $request->setUserResolver(fn (): User => $user);
    $middleware = resolve(EnsureElevation::class);

    User::query()->whereKey($user->id)->update(['permission_admin' => false]);
    expect($middleware->handle($request, fn () => response()->noContent())->getStatusCode())->toBe(204);

    User::query()->whereKey($user->id)->update(['permission_setup' => false]);
    $response = $middleware->handle($request, fn () => response()->noContent());
    expect($response->isRedirect(route('elevation.confirm')))->toBeTrue();
    expect($session->get('url.intended'))->toBe($request->fullUrl());
    expect($session->has('security.elevation'))->toBeFalse();

    Livewire::actingAs($user->fresh())
        ->test('elevation-control')
        ->assertDontSee('Elevate session')
        ->assertSet('isElevated', false);
});

test('a valid authenticator code enables elevation for thirty minutes', function (): void {
    $this->travelTo('2026-01-15 12:00:00');

    $google2fa = resolve(Google2FA::class);
    $secret = $google2fa->generateSecretKey();
    $user = User::factory()->create(['permission_admin' => true]);
    $user->forceFill([
        'two_factor_secret' => encrypt($secret),
        'two_factor_confirmed_at' => now(),
    ])->save();
    $expectedExpiry = now()->addMinutes(30)->timestamp;

    $this->withSession([]);

    Livewire::actingAs($user)
        ->test('elevation-control')
        ->set('code', $google2fa->getCurrentOtp($secret))
        ->call('activateElevation')
        ->assertHasNoErrors()
        ->assertSet('isElevated', true)
        ->assertSet('expiresAt', $expectedExpiry);

    $session = resolve(SessionManager::class)->driver();
    expect($session->get('security.elevation.user_id'))->toBe($user->id);
    expect($session->get('security.elevation.expires_at'))->toBe($expectedExpiry);
});

test('an invalid authenticator code does not enable elevation', function (): void {
    $google2fa = resolve(Google2FA::class);
    $secret = $google2fa->generateSecretKey();
    $validCode = $google2fa->getCurrentOtp($secret);
    $invalidCode = ((int) $validCode[0] + 1) % 10 .substr($validCode, 1);
    $user = User::factory()->create(['permission_admin' => true]);
    $user->forceFill([
        'two_factor_secret' => encrypt($secret),
        'two_factor_confirmed_at' => now(),
    ])->save();

    $this->withSession([]);

    $component = Livewire::actingAs($user)
        ->test('elevation-control')
        ->set('code', $invalidCode)
        ->call('activateElevation')
        ->assertHasErrors(['code'])
        ->assertSee('The authenticator code is invalid.')
        ->assertDontSee('This authenticator code has already been used.');

    expect(substr_count($component->html(), 'The authenticator code is invalid.'))->toBe(1);
    expect(resolve(SessionManager::class)->driver()->has('security.elevation'))->toBeFalse();
});

test('recovery codes cannot activate elevation', function (): void {
    $google2fa = resolve(Google2FA::class);
    $secret = $google2fa->generateSecretKey();
    $user = User::factory()->create(['permission_admin' => true]);
    $user->forceFill([
        'two_factor_secret' => encrypt($secret),
        'two_factor_confirmed_at' => now(),
    ])->save();

    $this->withSession([]);

    Livewire::actingAs($user)
        ->test('elevation-control')
        ->set('code', '12345678')
        ->call('activateElevation')
        ->assertHasErrors(['code']);

    expect(resolve(SessionManager::class)->driver()->has('security.elevation'))->toBeFalse();
});

test('middleware accepts active elevation and rejects it after expiry', function (): void {
    $google2fa = resolve(Google2FA::class);
    $secret = $google2fa->generateSecretKey();
    $user = User::factory()->create(['permission_admin' => true]);
    $user->forceFill([
        'two_factor_secret' => encrypt($secret),
        'two_factor_confirmed_at' => now(),
    ])->save();

    $session = resolve(SessionManager::class)->driver();
    $session->start();
    resolve(ElevationService::class)->activate($user, $google2fa->getCurrentOtp($secret), $session);
    $request = Request::create('/elevation-check');
    $request->setLaravelSession($session);
    $request->setUserResolver(fn (): User => $user);
    $middleware = resolve(EnsureElevation::class);

    expect($middleware->handle($request, fn () => response()->noContent())->getStatusCode())->toBe(204);

    $this->travel(30)->minutes();

    $response = $middleware->handle($request, fn () => response()->noContent());
    expect($response->isRedirect(route('elevation.confirm')))->toBeTrue();
    expect($session->get('url.intended'))->toBe($request->fullUrl());
    expect($session->has('security.elevation'))->toBeFalse();
});

test('users can manually deactivate elevation', function (): void {
    $google2fa = resolve(Google2FA::class);
    $secret = $google2fa->generateSecretKey();
    $user = User::factory()->create(['permission_admin' => true]);
    $user->forceFill([
        'two_factor_secret' => encrypt($secret),
        'two_factor_confirmed_at' => now(),
    ])->save();

    $this->withSession([]);

    $component = Livewire::actingAs($user)->test('elevation-control');
    $component
        ->set('code', $google2fa->getCurrentOtp($secret))
        ->call('activateElevation')
        ->call('deactivate')
        ->assertSet('isElevated', false);

    expect(resolve(SessionManager::class)->driver()->has('security.elevation'))->toBeFalse();
});

test('a reused authenticator code is rejected with guidance to wait for a new code', function (): void {
    $timestamp = 1900000;
    $google2fa = Mockery::mock(Google2FA::class)->makePartial();
    $google2fa->shouldReceive('getTimestamp')->andReturnUsing(function () use (&$timestamp): int {
        return $timestamp;
    });
    $this->app->instance(Google2FA::class, $google2fa);
    $secret = 'JBSWY3DPEHPK3PXP';
    $code = $google2fa->getCurrentOtp($secret);
    $user = User::factory()->create(['permission_admin' => true]);
    $user->forceFill([
        'two_factor_secret' => encrypt($secret),
        'two_factor_confirmed_at' => now(),
    ])->save();

    $this->withSession([]);

    $component = Livewire::actingAs($user)->test('elevation-control');
    $component
        ->call('openElevationModal')
        ->assertDontSee('This authenticator code has already been used.')
        ->set('code', $code)
        ->call('activateElevation')
        ->assertSet('isElevated', true)
        ->call('deactivate')
        ->call('openElevationModal')
        ->set('code', $code)
        ->call('activateElevation')
        ->assertSet('isElevated', false)
        ->assertHasErrors(['code'])
        ->assertSee('This authenticator code has already been used. Please wait for a new code and try again.');

    expect(substr_count($component->html(), 'This authenticator code has already been used.'))->toBe(1);

    $timestamp++;

    $component
        ->set('code', $google2fa->getCurrentOtp($secret))
        ->call('activateElevation')
        ->assertHasNoErrors()
        ->assertSet('isElevated', true);
});

test('logging out removes active elevation', function (): void {
    $google2fa = resolve(Google2FA::class);
    $secret = $google2fa->generateSecretKey();
    $user = User::factory()->create(['permission_admin' => true]);
    $user->forceFill([
        'two_factor_secret' => encrypt($secret),
        'two_factor_confirmed_at' => now(),
    ])->save();

    $this->withSession([]);

    Livewire::actingAs($user)
        ->test('elevation-control')
        ->set('code', $google2fa->getCurrentOtp($secret))
        ->call('activateElevation')
        ->assertSet('isElevated', true);

    $this->post(route('logout'))->assertRedirect('/');

    expect(resolve(SessionManager::class)->driver()->has('security.elevation'))->toBeFalse();
});

test('eligible users can open and cancel the elevation prompt', function (): void {
    $user = User::factory()->create(['permission_admin' => true]);
    $user->forceFill([
        'two_factor_secret' => encrypt(resolve(Google2FA::class)->generateSecretKey()),
        'two_factor_confirmed_at' => now(),
    ])->save();

    $this->withSession([]);

    Livewire::actingAs($user)
        ->test('elevation-control')
        ->assertSet('canElevate', true)
        ->call('openElevationModal')
        ->assertSet('showElevationModal', true)
        ->assertNotDispatched('toast-show')
        ->call('closeElevationModal')
        ->assertSet('showElevationModal', false);
});

test('users without confirmed two-factor authentication are directed to security settings', function (): void {
    $user = User::factory()->create(['permission_admin' => true]);

    $this->withSession([]);

    Livewire::actingAs($user)
        ->test('elevation-control')
        ->assertSet('canElevate', false)
        ->assertSee('Elevate session')
        ->call('openElevationModal')
        ->assertNotDispatched('toast-show')
        ->assertRedirect(route('security.edit'))
        ->assertSet('showElevationModal', false);

    $this->get(route('security.edit'))->assertRedirect(route('password.confirm'));
    $this->get(route('password.confirm'))
        ->assertOk()
        ->assertSee('position="top end"', false)
        ->assertSee('<ui-toast-group', false)
        ->assertSee('expanded wire:ignore', false);
    $this->post(route('password.confirm.store'), ['password' => 'password'])
        ->assertRedirect(route('security.edit'));

    $this->get(route('security.edit'))
        ->assertOk()
        ->assertSee('position="top end"', false)
        ->assertSee('<ui-toast-group', false)
        ->assertSee('expanded wire:ignore', false)
        ->assertSee('Please enable two-factor authentication before elevating your session.');

    $this->get(route('security.edit'))
        ->assertOk()
        ->assertDontSee('Please enable two-factor authentication before elevating your session.');
});

test('elevation becomes available immediately after two-factor authentication is enabled', function (): void {
    $user = User::factory()->create(['permission_admin' => true]);

    $this->withSession([]);

    $component = Livewire::actingAs($user)
        ->test('elevation-control')
        ->assertSet('canElevate', false);

    User::query()->whereKey($user->id)->update([
        'two_factor_secret' => encrypt(resolve(Google2FA::class)->generateSecretKey()),
        'two_factor_confirmed_at' => now(),
    ]);

    $component
        ->dispatch('two-factor-enabled')
        ->assertSet('canElevate', true)
        ->call('openElevationModal')
        ->assertSet('showElevationModal', true);
});

test('opening elevation checks the latest two-factor status even before polling', function (): void {
    $user = User::factory()->create(['permission_admin' => true]);

    $this->withSession([]);

    $component = Livewire::actingAs($user)
        ->test('elevation-control')
        ->assertSet('canElevate', false);

    User::query()->whereKey($user->id)->update([
        'two_factor_secret' => encrypt(resolve(Google2FA::class)->generateSecretKey()),
        'two_factor_confirmed_at' => now(),
    ]);

    $component
        ->call('openElevationModal')
        ->assertSet('showElevationModal', true);
});

test('disabling two-factor authentication immediately clears active elevation', function (): void {
    $google2fa = resolve(Google2FA::class);
    $secret = $google2fa->generateSecretKey();
    $user = User::factory()->create(['permission_admin' => true]);
    $user->forceFill([
        'two_factor_secret' => encrypt($secret),
        'two_factor_confirmed_at' => now(),
    ])->save();

    $this->withSession([]);

    $component = Livewire::actingAs($user)
        ->test('elevation-control')
        ->set('code', $google2fa->getCurrentOtp($secret))
        ->call('activateElevation')
        ->assertSet('isElevated', true);

    User::query()->whereKey($user->id)->update([
        'two_factor_secret' => null,
        'two_factor_confirmed_at' => null,
    ]);

    $component
        ->dispatch('two-factor-disabled')
        ->assertSet('canElevate', false)
        ->assertSet('isElevated', false);

    expect(resolve(SessionManager::class)->driver()->has('security.elevation'))->toBeFalse();
});

test('elevation cannot be activated without confirmed two-factor authentication', function (): void {
    $user = User::factory()->create(['permission_admin' => true]);

    $this->withSession([]);

    Livewire::actingAs($user)
        ->test('elevation-control')
        ->set('code', '123456')
        ->call('activateElevation')
        ->assertHasErrors(['code'])
        ->assertSee('The authenticator code is invalid.');
});

test('elevation code verification is rate limited', function (): void {
    $google2fa = resolve(Google2FA::class);
    $secret = $google2fa->generateSecretKey();
    $validCode = $google2fa->getCurrentOtp($secret);
    $invalidCode = ((int) $validCode[0] + 1) % 10 .substr($validCode, 1);
    $user = User::factory()->create(['permission_admin' => true]);
    $user->forceFill([
        'two_factor_secret' => encrypt($secret),
        'two_factor_confirmed_at' => now(),
    ])->save();

    $this->withSession([]);

    $component = Livewire::actingAs($user)->test('elevation-control');

    foreach (range(1, 5) as $attempt) {
        $component->set('code', $invalidCode)->call('activateElevation');
    }

    $component
        ->set('code', $invalidCode)
        ->call('activateElevation')
        ->assertHasErrors(['code'])
        ->assertSee('Too many attempts.');

    expect(resolve(SessionManager::class)->driver()->has('security.elevation'))->toBeFalse();
});

test('elevation status clears when the authenticated user changes', function (): void {
    $google2fa = resolve(Google2FA::class);
    $secret = $google2fa->generateSecretKey();
    $user = User::factory()->create(['permission_admin' => true]);
    $user->forceFill([
        'two_factor_secret' => encrypt($secret),
        'two_factor_confirmed_at' => now(),
    ])->save();

    $this->actingAs($user);
    $session = resolve(SessionManager::class)->driver();
    $session->start();
    $service = resolve(ElevationService::class);
    $service->activate($user, $google2fa->getCurrentOtp($secret), $session);

    $otherUser = User::factory()->create(['permission_admin' => true]);
    $otherUser->forceFill([
        'two_factor_secret' => encrypt($google2fa->generateSecretKey()),
        'two_factor_confirmed_at' => now(),
    ])->save();
    $this->actingAs($otherUser);

    expect($service->activeUntil($otherUser, $session))->toBeNull();
    expect($session->has('security.elevation'))->toBeFalse();
});

test('elevation is bound to the session that activated it', function (): void {
    $google2fa = resolve(Google2FA::class);
    $secret = $google2fa->generateSecretKey();
    $user = User::factory()->create(['permission_admin' => true]);
    $user->forceFill([
        'two_factor_secret' => encrypt($secret),
        'two_factor_confirmed_at' => now(),
    ])->save();
    $this->actingAs($user);

    $session = resolve(SessionManager::class)->driver();
    $session->start();
    $service = resolve(ElevationService::class);
    $service->activate($user, $google2fa->getCurrentOtp($secret), $session);
    $session->setId('different-session-id');

    expect($service->activeUntil($user, $session))->toBeNull();
});
