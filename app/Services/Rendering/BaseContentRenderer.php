<?php

declare(strict_types=1);

namespace App\Services\Rendering;

use App\Exceptions\BaseRenderSizeExceeded;
use App\Models\Content;
use App\Services\Display\DisplayVariantCache;
use App\Services\Elements\BarcodePattern;
use App\Services\Elements\QrCodePayload;
use App\Services\Rendering\Raster\RasterImage;
use App\Services\Rendering\Raster\RasterPainter;
use App\Support\LogicalColors;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

final class BaseContentRenderer
{
    private const MAX_BYTES = 50 * 1024 * 1024;

    /** @var list<string> */
    private array $warnings = [];

    public function __construct(
        private readonly ContentLayoutRenderer $renderer,
        private readonly RasterPainter $painter,
    ) {}

    /** @return list<string> */
    public function warnings(): array
    {
        return $this->warnings;
    }

    public function render(Content $content): Content
    {
        $this->warnings = [];

        return DB::transaction(function () use ($content): Content {
            $content = Content::query()->lockForUpdate()->findOrFail($content->id);
            $elements = $content->layout['elements'] ?? [];
            throw_unless(is_array($elements), RuntimeException::class, 'The saved layout is invalid.');

            $normalElements = [];
            $codes = [];
            $resolvedImages = [];
            $imageIdentities = [];
            $renderedAt = now(config()->string('app.timezone'))->toImmutable();
            foreach ($elements as $index => $element) {
                throw_unless(is_array($element), RuntimeException::class, 'The saved layout is invalid.');
                if (($element['enabled'] ?? true) === false) {
                    continue;
                }

                $type = $element['type'] ?? 'text';
                throw_unless(is_string($type) && in_array($type, ['text', 'datetime', 'image', 'shape', 'icon', 'qr', 'barcode', 'weather', 'news', 'calendar', 'chart'], true), RuntimeException::class, 'The saved layout contains an unsupported element.');
                if (in_array($type, ['qr', 'barcode'], true)) {
                    $code = $this->codeIdentity($element, $index);
                    if ($code !== null) {
                        $codes[] = $code;
                    }

                    continue;
                }
                throw_if(in_array($type, ['weather', 'news', 'calendar', 'chart'], true), RuntimeException::class, 'This content contains an element that is not available for base rendering yet.');
                $settings = is_array($element['settings'] ?? null) ? $element['settings'] : [];
                if ($type === 'datetime') {
                    $element['type'] = 'text';
                    $element['settings'] = ['text' => $this->renderer->dateTimeElementText($settings, $renderedAt, $content->language)];
                } elseif ($type === 'image') {
                    $image = $this->renderer->resolveImage($settings, $content->id, $content->base_width, $content->base_height);
                    $resolvedImages[count($normalElements)] = $image;
                    $imageIdentities[] = $image['image'] === null ? null : hash('sha256', $image['image']);
                    if ($image['warning'] !== null) {
                        $this->warnings[] = $image['warning'];
                    }
                }
                $normalElements[] = $element;
            }

            $inputHash = hash('sha256', json_encode([
                'width' => $content->base_width,
                'height' => $content->base_height,
                'rotation' => $content->rotation,
                'language' => $content->language,
                'elements' => $normalElements,
                'codes' => $codes,
                'images' => $imageIdentities,
            ], JSON_THROW_ON_ERROR));
            $disk = Storage::disk();
            if ($inputHash === $content->base_render_input_hash
                && is_string($content->base_render_hash) && is_string($content->base_render_path)
                && $disk->exists($content->base_render_path)
            ) {
                return $content;
            }

            $png = $this->renderer->render(
                $normalElements,
                $content->base_width,
                $content->base_height,
                language: $content->language,
                contentId: $content->id,
                resolvedImages: $resolvedImages,
            );
            $this->warnings = $this->renderer->imageWarnings();
            $size = strlen($png);
            if ($size > self::MAX_BYTES) {
                Log::error('Base rendering exceeds the size limit.', ['content_id' => $content->id, 'stage' => 'base', 'bytes' => $size]);
                throw new BaseRenderSizeExceeded('The base rendering exceeds the 50 MB limit.');
            }
            $image = $this->painter->readBinary($png);
            $hash = $this->contentHash($image, $codes, $content->rotation);
            if ($hash === $content->base_render_hash && is_string($content->base_render_path) && $disk->exists($content->base_render_path)) {
                $content->base_render_input_hash = $inputHash;
                $content->save();

                return $content;
            }

            $path = 'base-renders/'.$content->id.'/'.Str::uuid().'.png';
            throw_unless($disk->put($path, $png), RuntimeException::class, 'The base rendering could not be stored.');
            $previousPath = $content->base_render_path;
            try {
                DisplayVariantCache::invalidate($content->id);
                $content->base_render_path = $path;
                $content->base_render_hash = $hash;
                $content->base_render_input_hash = $inputHash;
                $content->base_rendered_at = now();
                $content->save();
            } catch (Throwable $exception) {
                report_unless($disk->delete($path), new RuntimeException('The unpublished base rendering could not be removed.'));
                throw $exception;
            }
            DB::afterCommit(function () use ($disk, $previousPath): void {
                if (is_string($previousPath)) {
                    report_unless($disk->delete($previousPath), new RuntimeException('The previous base rendering could not be removed.'));
                }
            });

            return $content;
        });
    }

    /**
     * @param  array<array-key, mixed>  $element
     * @return array<string, mixed>|null
     */
    private function codeIdentity(array $element, int|string $index): ?array
    {
        $type = $element['type'];
        $settings = is_array($element['settings'] ?? null) ? $element['settings'] : [];
        $style = is_array($element['style'] ?? null) ? $element['style'] : [];
        if ($type === 'qr') {
            $value = QrCodePayload::make($settings);
            if ($value === '') {
                return null;
            }
            $color = $settings['color'] ?? '#000000';
            throw_unless(is_string($color), RuntimeException::class, 'Invalid QR code color.');
            $data = [
                'value' => $value,
                'color' => LogicalColors::toHex($color),
                'inverted' => $settings['inverted'] ?? false,
            ];
        } else {
            $value = $settings['value'] ?? '';
            $format = $settings['format'] ?? 'code128';
            throw_unless(is_string($value) && is_string($format), RuntimeException::class, 'Invalid barcode data.');
            $value = BarcodePattern::humanReadableValue($value, $format);
            if ($value === '') {
                return null;
            }
            $color = $style['color'] ?? '#000000';
            throw_unless(is_string($color), RuntimeException::class, 'Invalid barcode color.');
            $data = [
                'value' => $value,
                'format' => $format,
                'color' => LogicalColors::toHex($color),
                'show_text' => $settings['show_text'] ?? true,
            ];
        }

        return [
            'order' => $index,
            'type' => $type,
            'x' => $element['x'] ?? 0,
            'y' => $element['y'] ?? 0,
            'width' => $element['width'] ?? 160,
            'height' => $element['height'] ?? 48,
            'anchor' => $element['anchor'] ?? 'top-left',
            'rotation' => $element['rotation'] ?? 0,
            'data' => $data,
        ];
    }

    /** @param list<array<string, mixed>> $codes */
    private function contentHash(RasterImage $image, array $codes, int $rotation): string
    {
        $hash = hash_init('sha256');
        hash_update($hash, pack('NN', $image->width(), $image->height()));
        for ($y = 0; $y < $image->height(); $y++) {
            $row = '';
            for ($x = 0; $x < $image->width(); $x++) {
                $rgb = $image->rgb($x, $y);
                $row .= chr(($rgb >> 16) & 255).chr(($rgb >> 8) & 255).chr($rgb & 255);
            }
            hash_update($hash, $row);
        }
        hash_update($hash, json_encode(['rotation' => $rotation, 'codes' => $codes], JSON_THROW_ON_ERROR));

        return hash_final($hash);
    }
}
