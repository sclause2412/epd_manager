<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\DisplayApiKey;
use App\Services\Epd2\ExampleImageRenderer;
use App\Services\Epd2\ImageProcessor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

final class DisplayController extends Controller
{
    public function __invoke(
        Request $request,
        ExampleImageRenderer $renderer,
        ImageProcessor $processor,
    ): Response|JsonResponse {
        return str_ends_with($request->path(), 'api/display/image')
            ? $this->image($request)
            : $this->current($request, $renderer, $processor);
    }

    private function current(
        Request $request,
        ExampleImageRenderer $renderer,
        ImageProcessor $processor,
    ): JsonResponse {
        if (! $this->hasValidApiKey($request)) {
            return $this->jsonError('Forbidden', 403);
        }

        $contentValue = $this->parameter($request, ['CONTENT_ID', 'content_id']);
        $widthValue = $this->parameter($request, ['WIDTH', 'width', 'display_width']);
        $heightValue = $this->parameter($request, ['HEIGHT', 'height', 'display_height']);
        $colorsValue = $this->parameter($request, ['COLORS', 'colors', 'color_config', 'display_colors']);

        if (
            $contentValue === null
            || ! preg_match('/^(0|[1-9][0-9]*)$/', $contentValue)
            || $widthValue === null
            || ! preg_match('/^[1-9][0-9]*$/', $widthValue)
            || $heightValue === null
            || ! preg_match('/^[1-9][0-9]*$/', $heightValue)
            || $colorsValue === null
        ) {
            return $this->jsonError('Bad Request', 400);
        }

        $contentId = (int) $contentValue;
        $width = (int) $widthValue;
        $height = (int) $heightValue;

        if (! in_array($contentId, [0, 1], true)) {
            return $this->jsonError('Not Found', 404);
        }

        if ($width > 4000 || $height > 4000) {
            return $this->jsonError('Bad Request', 400);
        }

        $colorNames = explode('|', $colorsValue);
        if (count($colorNames) > 255) {
            return $this->jsonError('Bad Request', 400);
        }

        $colors = [];
        foreach ($colorNames as $colorName) {
            $colorName = strtolower(trim($colorName));
            if ($colorName === '' || in_array($colorName, $colors, true)) {
                return $this->jsonError('Bad Request', 400);
            }

            if (! in_array($colorName, ['white', 'black', 'red', 'yellow'], true)) {
                return $this->jsonError('Bad Request', 400);
            }

            $colors[] = $colorName;
        }

        if (count($colors) === 1 && ! in_array($colors[0], ['black', 'red'], true)) {
            return $this->jsonError('Bad Request', 400);
        }

        $canonicalColors = implode('|', $colors);
        $canonical = 'content_id='.$contentId
            .'|width='.$width
            .'|height='.$height
            .'|colors='.$canonicalColors;
        $responseId = hash('sha256', $canonical);

        try {
            $cacheDirectory = Storage::disk('local')->path('epd2');
            throw_if(! is_dir($cacheDirectory) && ! mkdir($cacheDirectory, 0777, true) && ! is_dir($cacheDirectory), RuntimeException::class, 'Could not create image cache directory.');

            $today = date('Y-m-d');
            $colorKey = hash('sha256', $canonicalColors);
            $baseName = 'epd2-'.$contentId.'-'.$width.'x'.$height.'-'.substr($colorKey, 0, 16).'-'.$today;
            $pngPath = $cacheDirectory.'/'.$baseName.'.png';
            $epdPath = $cacheDirectory.'/'.$baseName.'.epd';

            if (! is_file($epdPath) || $this->epdSize($epdPath) !== ImageProcessor::totalSize($width, $height, count($colors))) {
                $temporaryPng = $cacheDirectory.'/'.$baseName.'.tmp.'.bin2hex(random_bytes(6)).'.png';
                $temporaryEpd = $cacheDirectory.'/'.$baseName.'.tmp.'.bin2hex(random_bytes(6)).'.epd';

                try {
                    $renderer->render($temporaryPng, $contentId, $width, $height, $colors);
                    $binary = $processor->process($temporaryPng, $width, $height, $colors);

                    throw_if(file_put_contents($temporaryEpd, $binary) !== strlen($binary), RuntimeException::class, 'Could not write generated EPD file.');

                    throw_if(! rename($temporaryPng, $pngPath) || ! rename($temporaryEpd, $epdPath), RuntimeException::class, 'Could not publish generated image cache files.');
                } finally {
                    foreach ([$temporaryPng, $temporaryEpd] as $temporaryPath) {
                        if (is_file($temporaryPath)) {
                            File::delete($temporaryPath);
                        }
                    }
                }
            }

            $binary = file_get_contents($epdPath);
            throw_if($binary === false, RuntimeException::class, 'Could not read generated EPD file.');

            $this->validateEpd2($binary, $width, $height, count($colors));
            $hash = hash('sha256', $binary);
            $mapping = [
                'response_id' => $responseId,
                'content_id' => $contentId,
                'width' => $width,
                'height' => $height,
                'colors' => $colors,
                'epd_file' => basename($epdPath),
            ];

            Cache::forever('epd2.response.'.$responseId, $mapping);
            $mappingDirectory = $cacheDirectory.'/responses';
            throw_if(! is_dir($mappingDirectory) && ! mkdir($mappingDirectory, 0777, true) && ! is_dir($mappingDirectory), RuntimeException::class, 'Could not create response cache directory.');
            $mappingPath = $mappingDirectory.'/'.$responseId.'.json';
            $temporaryMapping = $mappingPath.'.tmp.'.bin2hex(random_bytes(6));
            if (file_put_contents($temporaryMapping, json_encode($mapping, JSON_UNESCAPED_SLASHES)) === false
                || ! rename($temporaryMapping, $mappingPath)
            ) {
                if (is_file($temporaryMapping)) {
                    File::delete($temporaryMapping);
                }
                throw new RuntimeException('Could not publish response mapping.');
            }
        } catch (RuntimeException $exception) {
            report($exception);

            return $this->jsonError('Internal Server Error', 500);
        }

        return response()->json([
            'hash' => $hash,
            'response_id' => $responseId,
            'width' => $width,
            'height' => $height,
            'format' => 'EPD2',
            'size' => strlen($binary),
            'url' => '/api/display/image',
        ]);
    }

    private function image(Request $request): Response|JsonResponse
    {
        if (! $this->hasValidApiKey($request)) {
            return $this->jsonError('Forbidden', 403);
        }

        $responseId = $this->parameter($request, ['RESPONSE_ID', 'response_id']);
        if ($responseId === null || ! preg_match('/^[a-f0-9]{64}$/', $responseId)) {
            return $this->jsonError('Not Found', 404);
        }

        $mapping = Cache::get('epd2.response.'.$responseId);
        if (! is_array($mapping)) {
            $mappingPath = Storage::disk('local')->path('epd2/responses/'.$responseId.'.json');
            if (! is_file($mappingPath)) {
                return $this->jsonError('Not Found', 404);
            }
            $mapping = json_decode((string) file_get_contents($mappingPath), true);
        }

        if (
            ! is_array($mapping)
            || ($mapping['response_id'] ?? null) !== $responseId
            || ! is_string($mapping['epd_file'] ?? null)
            || ! is_int($mapping['width'] ?? null)
            || ! is_int($mapping['height'] ?? null)
            || ! is_array($mapping['colors'] ?? null)
        ) {
            return $this->jsonError('Not Found', 404);
        }

        $epdPath = Storage::disk('local')->path('epd2/'.basename($mapping['epd_file']));
        if (! is_file($epdPath)) {
            return $this->jsonError('Not Found', 404);
        }

        $binary = file_get_contents($epdPath);
        if ($binary === false) {
            return $this->jsonError('Internal Server Error', 500);
        }

        try {
            $this->validateEpd2($binary, $mapping['width'], $mapping['height'], count($mapping['colors']));
        } catch (RuntimeException $exception) {
            report($exception);

            return $this->jsonError('Internal Server Error', 500);
        }

        $hash = hash('sha256', $binary);
        $etag = '"'.$hash.'"';
        $matches = false;
        foreach (explode(',', (string) $request->header('If-None-Match', '')) as $candidate) {
            $candidate = trim($candidate);
            if ($candidate === '*' || $candidate === $etag || $candidate === $hash) {
                $matches = true;
                break;
            }
        }

        if ($matches) {
            return response('', 304)->header('ETag', $etag);
        }

        return response($binary, 200, [
            'Content-Type' => 'application/octet-stream',
            'Content-Length' => (string) strlen($binary),
            'ETag' => $etag,
        ]);
    }

    private function hasValidApiKey(Request $request): bool
    {
        $provided = $request->header('X-API-Key');

        if ($provided === null && $request->isMethod('POST')) {
            $providedValue = $request->input('API_KEY', $request->input('api_key'));
            $provided = is_string($providedValue) ? $providedValue : null;
        }

        if (! is_string($provided) || $provided === '') {
            return false;
        }

        return DisplayApiKey::query()
            ->where('active', true)
            ->where('key_hash', hash('sha256', $provided))
            ->exists();
    }

    /**
     * @param  array<int, string>  $names
     */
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

    private function epdSize(string $path): int
    {
        $size = filesize($path);

        return is_int($size) ? $size : -1;
    }

    private function validateEpd2(string $binary, int $width, int $height, int $colorCount): void
    {
        $expected = ImageProcessor::totalSize($width, $height, $colorCount);
        throw_if(strlen($binary) !== $expected, RuntimeException::class, 'Generated EPD file has an invalid size.');

        $values = unpack('nwidth/nheight/Ccount', substr($binary, 0, 5));
        throw_if($values === false
        || $values['width'] !== $width
        || $values['height'] !== $height
        || $values['count'] !== $colorCount, RuntimeException::class, 'Generated EPD file has an invalid header.');
    }

    private function jsonError(string $message, int $status): JsonResponse
    {
        return response()->json(['error' => $message], $status);
    }
}
