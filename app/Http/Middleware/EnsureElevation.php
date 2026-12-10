<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\ElevationService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnsureElevation
{
    public function __construct(private ElevationService $elevationService) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User) {
            $user = $user->fresh();
        }

        if (! $user instanceof User || $this->elevationService->activeUntil($user, $request->session()) === null) {
            $request->session()->put('url.intended', $request->fullUrl());

            return to_route('elevation.confirm');
        }

        return $next($request);
    }
}
