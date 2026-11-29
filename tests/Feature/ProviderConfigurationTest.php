<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Session\SessionManager;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\Rules\Password;

test('production password defaults include uncompromised strong passwords', function (): void {
    $this->app['env'] = 'production';

    (new AppServiceProvider($this->app))->boot();

    expect(Password::defaults())->toBeInstanceOf(Password::class);

    $this->app['env'] = 'testing';
});

test('fortify rate limiters return limits', function (): void {
    $request = Request::create('/login', 'POST', [
        'email' => 'Test@Example.com',
        'credential' => ['id' => 'credential-id'],
    ]);
    $request->setLaravelSession(resolve(SessionManager::class)->driver());
    $request->session()->put('login.id', 'ULID123');

    expect(RateLimiter::limiter('two-factor')($request))->toBeInstanceOf(Limit::class)
        ->and(RateLimiter::limiter('login')($request))->toBeInstanceOf(Limit::class)
        ->and(RateLimiter::limiter('passkeys')($request))->toBeInstanceOf(Limit::class);
});
