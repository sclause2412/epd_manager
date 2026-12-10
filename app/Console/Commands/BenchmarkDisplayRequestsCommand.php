<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Content;
use App\Support\ContentPalette;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

#[Signature('performance:benchmark-displays')]
#[Description('Benchmark internal EPD2 v2 display requests for active contents')]
final class BenchmarkDisplayRequestsCommand extends Command
{
    public function handle(Kernel $kernel): int
    {
        $rows = [];
        $failed = false;
        $started = hrtime(true);
        foreach (Content::query()->orderBy('content_id')->cursor() as $content) {
            if (! $content->active) {
                $rows[] = [$content->content_id, $content->name, 'skipped (inactive)', '-', '-', '-'];

                continue;
            }
            // TODO: Restore assigned active key selection when display API key authentication is enabled.
            // $apiKey = $content->displayApiKeys()
            //     ->where('display_api_keys.active', true)
            //     ->orderBy('display_api_keys.id')
            //     ->first();
            // if ($apiKey === null) {
            //     $rows[] = [$content->content_id, $content->name, 'skipped (no active API key)', '-', '-', '-'];
            //
            //     continue;
            // }
            // $key = decrypt($apiKey->encrypted_key);
            $key = '00000000000000000000000000000000';
            $palette = ContentPalette::forContent($content->id);
            $names = array_values(array_map(
                static fn (array $color): string => $color['name'],
                array_filter($palette, static fn (array $color): bool => strtolower(trim($color['name'])) !== 'white'),
            ));
            $rotated = in_array($content->rotation, [90, 270], true);
            $width = $rotated ? $content->base_height : $content->base_width;
            $height = $rotated ? $content->base_width : $content->base_height;
            $start = hrtime(true);
            $current = $this->request($kernel, 'api.display.current', [
                'API_KEY' => $key, 'CONTENT_ID' => $content->content_id,
                'WIDTH' => $width, 'HEIGHT' => $height,
                'COLORS' => implode('|', $names), 'VERSION' => '2',
            ]);
            $currentTime = (hrtime(true) - $start) / 1e6;
            $body = json_decode((string) $current->getContent(), true);
            if ($current->getStatusCode() !== 200 || ! is_array($body)
                || ! is_string($body['response_id'] ?? null) || ($body['version'] ?? null) !== 2
                || ($body['format'] ?? null) !== 'EPD2' || ($body['width'] ?? null) !== $width
                || ($body['height'] ?? null) !== $height || ! is_int($body['size'] ?? null)) {
                $rows[] = [$content->content_id, $content->name, 'current HTTP '.$current->getStatusCode().' / invalid response', sprintf('%.2f', $currentTime), '-', sprintf('%.2f', $currentTime)];
                $failed = true;

                continue;
            }
            $start = hrtime(true);
            $image = $this->request($kernel, 'api.display.image', ['API_KEY' => $key, 'RESPONSE_ID' => $body['response_id']]);
            $imageTime = (hrtime(true) - $start) / 1e6;
            $bytes = $image->getContent();
            $valid = $image->getStatusCode() === 200 && is_string($bytes)
                && strlen($bytes) === $body['size']
                && str_starts_with($bytes, 'EPD2'.chr(2).pack('nnC', $width, $height, count($names)))
                && hash_equals($body['response_id'], hash('sha256', $bytes));
            $rows[] = [
                $content->content_id, $content->name, $valid ? 'ok' : 'image HTTP '.$image->getStatusCode().' / invalid body',
                sprintf('%.2f', $currentTime), sprintf('%.2f', $imageTime), sprintf('%.2f', $currentTime + $imageTime),
            ];
            $failed = $failed || ! $valid;
        }
        $elapsed = (hrtime(true) - $started) / 1e6;
        $this->table(['ID', 'Content', 'Result', 'Current ms', 'Image ms', 'Total ms'], $rows);
        $this->info(sprintf('Total wall time: %.2f ms', $elapsed));

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @param array<string, int|string> $parameters */
    private function request(Kernel $kernel, string $route, array $parameters): Response
    {
        $request = Request::create(route($route, absolute: false), 'POST', $parameters);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        return $response;
    }
}
