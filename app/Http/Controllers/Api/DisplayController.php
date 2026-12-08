<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Exceptions\BaseRenderSizeExceeded;
use App\Exceptions\DisplayDimensionsIncompatible;
use App\Exceptions\DisplayRenderSizeExceeded;
use App\Http\Controllers\Controller;
use App\Jobs\RenderDisplayVariant;
use App\Models\Content;
// use App\Models\DisplayApiKey;
use App\Models\DisplayVariant;
use App\Services\Display\DisplayVariantCache;
use App\Services\Rendering\BaseRenderProblems;
use App\Support\ContentDimensionValidator;
use App\Support\LogicalColors;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Builder;
// use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;
use Throwable;

final class DisplayController extends Controller
{
    public function index(Request $request, DisplayVariantCache $cache, BaseRenderProblems $problems): JsonResponse
    {
        if (! $this->hasValidApiKey($request)) {
            return $this->jsonError('Forbidden', 403);
        }

        $contentId = $this->parameter($request, ['CONTENT_ID', 'content_id']);
        $widthValue = $this->parameter($request, ['WIDTH', 'width', 'display_width']);
        $heightValue = $this->parameter($request, ['HEIGHT', 'height', 'display_height']);
        $colorsValue = $this->parameter($request, ['COLORS', 'colors', 'color_config', 'display_colors']);
        $versionValue = $this->parameter($request, ['VERSION', 'version']);
        $version = 1;
        if ($this->hasParameter($request, ['VERSION', 'version'])) {
            if (! is_string($versionValue) || ! preg_match('/^[12]$/', $versionValue)) {
                return $this->jsonError('Bad Request', 400);
            }
            $version = (int) $versionValue;
        }
        if ($contentId === null || ! preg_match('/^(0|[1-9][0-9]*)$/', $contentId)
            || strlen($contentId) > strlen((string) PHP_INT_MAX)
            || (strlen($contentId) === strlen((string) PHP_INT_MAX) && strcmp($contentId, (string) PHP_INT_MAX) > 0)
            || $widthValue === null || ! preg_match('/^[1-9][0-9]*$/', $widthValue)
            || $heightValue === null || ! preg_match('/^[1-9][0-9]*$/', $heightValue)
            || strlen($widthValue) > 4 || strlen($heightValue) > 4
            || (int) $widthValue > 4000 || (int) $heightValue > 4000 || $colorsValue === null
        ) {
            return $this->jsonError('Bad Request', 400);
        }
        $names = array_map(fn (string $name): string => strtolower(trim($name)), explode('|', $colorsValue));
        if (count($names) > 255 || in_array('', $names, true) || count(array_unique($names)) !== count($names)) {
            return $this->jsonError('Bad Request', 400);
        }
        $content = Content::query()->where('content_id', $contentId)->where('active', true)
            // Restore assigned active key authorization before final deployment.
            // ->whereHas('displayApiKeys', fn (Builder $query) => $query->whereKey($key->id)->where('active', true))
            ->first();
        if ($content === null) {
            return $this->jsonError('Not Found', 404);
        }
        $width = (int) $widthValue;
        $height = (int) $heightValue;
        if (! ContentDimensionValidator::isCompatible(
            $content->base_width, $content->base_height,
            $content->allowed_width_min, $content->allowed_width_max,
            $content->allowed_height_min, $content->allowed_height_max,
            $content->aspect_ratio, (float) $content->aspect_ratio_tolerance,
            $width, $height, $content->rotation,
        )) {
            return $this->jsonError('Bad Request', 400);
        }
        $colors = [];
        foreach ($names as $name) {
            $colors[] = LogicalColors::REFERENCE_HEX[$name] ?? null;
            if (! isset(LogicalColors::REFERENCE_HEX[$name])) {
                $logKey = hash('sha256', $content->id.':'.$name);
                if (Cache::add('unknown-display-color:'.$logKey, true, 3600)) {
                    Log::warning('Unknown display color.', ['content_id' => $content->id, 'color' => $name]);
                }
            }
        }
        $requestKey = DisplayVariantCache::requestKey($content->id, $width, $height, $names, $colors, $version);
        try {
            $variant = $cache->generate($content, $width, $height, $names, $colors, $version);
            if ($cache->checkedBase()) {
                $problems->resolve($content->id);
            }
            $problems->resolveVariant($content->id, $requestKey);
        } catch (LockTimeoutException) {
            return $this->jsonError('Internal Server Error', 500);
        } catch (DisplayDimensionsIncompatible $exception) {
            report($exception);

            return $this->jsonError('Bad Request', 400);
        } catch (Throwable $exception) {
            report($exception);
            if ($exception instanceof BaseRenderSizeExceeded) {
                $problems->record($content->id, true, 1);
            } elseif ($exception instanceof DisplayRenderSizeExceeded) {
                $problems->recordVariant($content->id, $requestKey, true, 1);
            }
            dispatch(new RenderDisplayVariant($content->id, $width, $height, $names, $colors, $version));

            return $this->jsonError('Internal Server Error', 500);
        }
        if (! Content::query()->whereKey($content->id)->where('active', true)
            // ->whereHas('displayApiKeys', fn (Builder $query) => $query->whereKey($key->id)->where('active', true))
            ->exists()) {
            return $this->jsonError('Not Found', 404);
        }
        // $key->last_successful_use_at = now();
        // $key->save();

        return response()->json([
            'hash' => $variant->body_hash,
            'response_id' => $variant->response_id,
            'width' => $variant->width,
            'height' => $variant->height,
            'format' => 'EPD2',
            'version' => $variant->version,
            'size' => $variant->size,
            'url' => route('api.display.image', absolute: false),
        ]);
    }

    public function show(Request $request, DisplayVariantCache $cache): Response|JsonResponse
    {
        if (! $this->hasValidApiKey($request)) {
            return $this->jsonError('Forbidden', 403);
        }

        $responseId = $this->parameter($request, ['RESPONSE_ID', 'response_id']);
        if ($responseId === null || ! preg_match('/^[a-f0-9]{64}$/', $responseId)) {
            return $this->jsonError('Not Found', 404);
        }
        $variant = DisplayVariant::query()->where('response_id', $responseId)
            ->whereHas('content', fn (Builder $query) => $query->where('active', true))
            ->first();
        if ($variant === null) {
            return $this->jsonError('Not Found', 404);
        }

        return DB::transaction(function () use ($request, $cache, $variant): Response|JsonResponse {
            $content = Content::query()->whereKey($variant->content_id)->where('active', true)
                // ->whereHas('displayApiKeys', fn (Builder $query) => $query->whereKey($key->id)->where('active', true))
                ->lockForUpdate()->first();
            $variant = DisplayVariant::query()->whereKey($variant->id)->where('response_id', $variant->response_id)->first();
            if ($content === null || $variant === null) {
                return $this->jsonError('Not Found', 404);
            }
            try {
                $body = $cache->body($variant);
            } catch (RuntimeException $exception) {
                report($exception);

                return $this->jsonError('Internal Server Error', 500);
            }
            $variant->last_accessed_at = now();
            $variant->save();
            // $key->last_successful_use_at = now();
            // $key->save();
            $etag = '"'.$variant->body_hash.'"';
            foreach (explode(',', (string) $request->header('If-None-Match', '')) as $candidate) {
                if (in_array(trim($candidate), ['*', $etag, $variant->body_hash], true)) {
                    return response('', 304)->header('ETag', $etag);
                }
            }

            return response($body, 200, [
                'Content-Type' => 'application/octet-stream',
                'Content-Length' => (string) strlen($body),
                'ETag' => $etag,
            ]);
        });
    }

    private function hasValidApiKey(Request $request): bool
    {
        $provided = $request->header('X-API-Key');
        if ($provided === null && $request->isMethod('POST')) {
            $provided = $request->input('API_KEY', $request->input('api_key'));
        }
        // TEMPORARY TEST ONLY: Remove this fixed key and restore database authentication
        // and content assignments before final deployment. This key is not a security measure.
        /*
        if (is_string($provided) && $provided !== '') {
            $key = DisplayApiKey::query()->where('key_hash', hash('sha256', $provided))->first();
            if ($key !== null && $key->active && hash_equals($key->key_hash, hash('sha256', $provided))) {
                return true;
            }
        }
        */
        if (is_string($provided) && hash_equals('00000000000000000000000000000000', $provided)) {
            return true;
        }

        $ipKey = 'display-auth:ip:'.hash('sha256', (string) $request->ip());
        // Restore the per-key limit along with database authentication.
        // $keyLimit = $key === null ? null : 'display-auth:key:'.$key->id;
        if (RateLimiter::tooManyAttempts($ipKey, 20)
            // || ($keyLimit !== null && RateLimiter::tooManyAttempts($keyLimit, 10))
        ) {
            if (Cache::add('display-auth:warning:'.$ipKey, true, 60)) {
                Log::notice('Display authentication rate limit exceeded.', ['ip' => $request->ip()]);
            }

            return false;
        }
        RateLimiter::hit($ipKey, 60);
        // if ($keyLimit !== null) {
        //     RateLimiter::hit($keyLimit, 60);
        // }
        Log::warning('Display authentication failed.', [
            'reason' => ! is_string($provided) || $provided === '' ? 'missing key' : 'unknown key',
        ]);

        return false;
    }

    /** @param list<string> $names */
    private function parameter(Request $request, array $names): ?string
    {
        foreach ($names as $name) {
            $value = $request->input($name);
            if (is_string($value) && $value !== '') {
                return $value;
            }
            if (is_int($value) || (is_float($value) && floor($value) === $value)) {
                return (string) $value;
            }
        }

        return null;
    }

    /** @param list<string> $names */
    private function hasParameter(Request $request, array $names): bool
    {
        foreach ($names as $name) {
            if ($request->exists($name)) {
                return true;
            }
        }

        return false;
    }

    private function jsonError(string $message, int $status): JsonResponse
    {
        return response()->json(['error' => $message], $status);
    }
}
