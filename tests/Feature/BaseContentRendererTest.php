<?php

declare(strict_types=1);

use App\Exceptions\BaseRenderSizeExceeded;
use App\Jobs\RenderBaseContent;
use App\Jobs\RepeatBaseRenderNotifications;
use App\Models\BaseRenderProblem;
use App\Models\Content;
use App\Models\LogicalColor;
use App\Models\User;
use App\Notifications\BaseRenderingFailed;
use App\Services\Images\ContentImages;
use App\Services\Rendering\BaseContentRenderer;
use App\Services\Rendering\BaseRenderProblems;
use App\Services\Rendering\FinishedContentRaster;
use App\Services\Rendering\FinishedRasterizer;
use App\Services\Rendering\PreviewImageStore;
use App\Services\Rendering\Raster\RasterPainter;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Interfaces\ImageManagerInterface;
use Livewire\Livewire;

/** @param array<string, mixed> $attributes */
function finishedRenderingContent(array $attributes = []): Content
{
    LogicalColor::query()->firstOrCreate(['name' => 'white'], ['reference_hex' => '#FFFFFF']);
    $black = LogicalColor::query()->firstOrCreate(['name' => 'black'], ['reference_hex' => '#000000']);
    $red = LogicalColor::query()->firstOrCreate(['name' => 'red'], ['reference_hex' => '#FF0000']);
    $content = Content::factory()->create($attributes);
    DB::table('content_logical_color')->insert([
        ['content_id' => $content->id, 'logical_color_id' => $black->id],
        ['content_id' => $content->id, 'logical_color_id' => $red->id],
    ]);

    return $content;
}

function interceptFinishedRenderWrite(Closure $duringWrite): void
{
    $disk = Storage::disk('local');
    $mock = Mockery::mock($disk)->makePartial();
    $mock->shouldReceive('put')->once()->andReturnUsing(function (string $path, string $contents) use ($disk, $duringWrite): bool {
        $duringWrite();

        return $disk->put($path, $contents);
    });
    Storage::shouldReceive('disk')->andReturn($mock);
}

test('invalid saved render snapshots are rejected', function (array $invalid): void {
    Storage::fake('local');
    Storage::disk('local')->put('finished.png', 'image');
    $content = Content::factory()->make();
    $content->finished_render_path = 'finished.png';
    $content->finished_render_hash = str_repeat('a', 64);
    $content->finished_render_snapshot = array_replace([
        'width' => 10,
        'height' => 10,
        'rotation' => 0,
        'palette' => ['white-id' => ['name' => 'white', 'hex' => '#FFFFFF']],
    ], $invalid);

    expect(fn () => resolve(BaseContentRenderer::class)->lastSuccessful($content))
        ->toThrow(RuntimeException::class, 'The saved finished render is invalid.');
})->with([
    'zero width' => [['width' => 0]],
    'zero height' => [['height' => 0]],
    'negative rotation' => [['rotation' => -1]],
    'invalid palette entry' => [['palette' => ['white-id' => ['name' => 'white']]]],
]);

test('finished raster rejects invalid element geometry', function (string $field): void {
    $content = Content::factory()->make(['base_width' => 10, 'base_height' => 10]);
    $palette = [
        'white' => ['name' => 'white', 'hex' => '#FFFFFF'],
        'black' => ['name' => 'black', 'hex' => '#000000'],
    ];
    $element = ['type' => 'shape', $field => 'invalid'];

    expect(fn () => resolve(FinishedContentRaster::class)->render($content, [$element], $palette, []))
        ->toThrow(RuntimeException::class, 'The content element geometry is invalid.');
})->with(['width', 'height', 'x', 'y', 'rotation']);

test('finished raster rejects invalid stroke widths', function (): void {
    $content = Content::factory()->make(['base_width' => 10, 'base_height' => 10]);
    $palette = [
        'white' => ['name' => 'white', 'hex' => '#FFFFFF'],
        'black' => ['name' => 'black', 'hex' => '#000000'],
    ];
    $element = ['type' => 'shape', 'settings' => ['fill_color' => 'black', 'stroke_width' => 'invalid']];

    expect(fn () => resolve(FinishedContentRaster::class)->render($content, [$element], $palette, []))
        ->toThrow(RuntimeException::class, 'The shape stroke width is invalid.');
});

test('finished raster rejects empty dimensions', function (array $dimensions): void {
    $content = Content::factory()->make($dimensions);
    $palette = [
        'white' => ['name' => 'white', 'hex' => '#FFFFFF'],
        'black' => ['name' => 'black', 'hex' => '#000000'],
    ];

    expect(fn () => resolve(FinishedContentRaster::class)->render($content, [], $palette, []))
        ->toThrow(RuntimeException::class, 'The finished content dimensions are invalid.');
})->with([
    'zero width' => [['base_width' => 0, 'base_height' => 10]],
    'zero height' => [['base_width' => 10, 'base_height' => 0]],
]);

test('a finished render is stored at logical dimensions and is reused when unchanged', function (): void {
    Storage::fake('local');
    $content = finishedRenderingContent(['base_width' => 80, 'base_height' => 60, 'rotation' => 90, 'layout' => ['elements' => []]]);
    $renderer = resolve(BaseContentRenderer::class);

    $renderer->render($content);
    $rendered = $content->fresh();
    $path = $rendered->finished_render_path;
    $hash = $rendered->finished_render_hash;
    $image = resolve(ImageManagerInterface::class)->decodeBinary(Storage::disk('local')->get($path));
    $renderer->render($content);
    $again = $content->fresh();

    expect($image->width())->toBe(80)
        ->and($image->height())->toBe(60)
        ->and($hash)->toHaveLength(64)
        ->and($again->finished_render_path)->toBe($path)
        ->and($again->finished_render_hash)->toBe($hash);
});

test('a QR-only change alters the finished image and its hash', function (): void {
    Storage::fake('local');
    $content = finishedRenderingContent(['base_width' => 80, 'base_height' => 60]);
    $black = LogicalColor::query()->where('name', 'black')->value('id');
    $content->update(['layout' => ['elements' => [['type' => 'qr', 'width' => 60, 'height' => 60, 'settings' => ['value' => 'first', 'color' => $black]]]]]);
    $renderer = resolve(BaseContentRenderer::class);
    $renderer->render($content);
    $first = $content->fresh();
    $firstHash = $first->finished_render_hash;
    $firstImage = Storage::disk('local')->get($first->finished_render_path);
    $content->update(['layout' => ['elements' => [['type' => 'qr', 'width' => 60, 'height' => 60, 'settings' => ['value' => 'second', 'color' => $black]]]]]);

    $renderer->render($content);
    $second = $content->fresh();

    expect($second->finished_render_hash)->not->toBe($firstHash)
        ->and(Storage::disk('local')->get($second->finished_render_path))->not->toBe($firstImage);
});

test('an element entirely outside the content does not change the finished pixels', function (): void {
    $content = finishedRenderingContent(['base_width' => 20, 'base_height' => 20, 'layout' => ['elements' => []]]);
    $renderer = resolve(BaseContentRenderer::class);
    $empty = $renderer->previewSnapshot($content);
    $black = LogicalColor::query()->where('name', 'black')->value('id');
    $content->layout = ['elements' => [[
        'type' => 'shape', 'x' => 100, 'y' => 100, 'width' => 10, 'height' => 10,
        'settings' => ['shape' => 'rectangle', 'fill_color' => $black, 'stroke_width' => 0],
    ]]];

    $outside = $renderer->previewSnapshot($content);

    expect($outside->hash)->toBe($empty->hash)
        ->and($outside->png)->toBe($empty->png);
});

test('indexed uploaded images retain opaque pixels and transparent background', function (): void {
    Storage::fake('local');
    $content = finishedRenderingContent(['base_width' => 2, 'base_height' => 1]);
    $image = imagecreate(2, 1);
    $white = imagecolorallocate($image, 255, 255, 255);
    $black = imagecolorallocate($image, 0, 0, 0);
    imagecolortransparent($image, $white);
    imagesetpixel($image, 0, 0, $black);
    ob_start();
    imagepng($image);
    $asset = resolve(ContentImages::class)->store($content->id, ob_get_clean());
    $content->layout = ['elements' => [[
        'type' => 'image', 'width' => 2, 'height' => 1,
        'settings' => ['source_type' => 'upload', 'asset' => $asset, 'dithering' => 'none'],
    ]]];

    $rendered = imagecreatefromstring(resolve(BaseContentRenderer::class)->previewSnapshot($content)->png);

    expect(imagecolorat($rendered, 0, 0))->toBe(1)
        ->and(imagecolorat($rendered, 1, 0))->toBe(0);
});

test('a barcode-only change alters the shared content hash', function (): void {
    Storage::fake('local');
    $content = finishedRenderingContent(['base_width' => 160, 'base_height' => 60]);
    $black = LogicalColor::query()->where('name', 'black')->value('id');
    $content->update(['layout' => ['elements' => [['type' => 'barcode', 'width' => 160, 'height' => 60, 'settings' => ['format' => 'code128', 'value' => 'first'], 'style' => ['color' => $black]]]]]);
    $renderer = resolve(BaseContentRenderer::class);
    $renderer->render($content);
    $firstHash = $content->fresh()->finished_render_hash;
    $content->update([
        'layout' => ['elements' => [[
            'type' => 'barcode',
            'width' => 160, 'height' => 60,
            'settings' => ['format' => 'code128', 'value' => 'second'], 'style' => ['color' => $black],
        ]]],
    ]);

    $renderer->render($content);
    $second = $content->fresh();

    expect($second->finished_render_hash)->not->toBe($firstHash);
});

test('unchanged static content is not rendered again', function (): void {
    Storage::fake('local');
    $content = finishedRenderingContent(['base_width' => 80, 'base_height' => 60]);
    interceptFinishedRenderWrite(fn () => null);
    $renderer = resolve(BaseContentRenderer::class);

    $renderer->render($content);
    $first = $content->fresh();
    $renderer->render($content);

    expect($content->fresh()->finished_render_path)->toBe($first->finished_render_path);
});

test('checking an unchanged scheduled rendering updates its check time without replacing the image', function (): void {
    Storage::fake('local');
    $this->freezeTime();
    $content = finishedRenderingContent([
        'base_width' => 20, 'base_height' => 20,
        'rendering_mode' => 'scheduled', 'schedule_interval' => 60,
    ]);
    $renderer = resolve(BaseContentRenderer::class);
    $renderer->render($content);
    $previous = $content->fresh();
    $this->travel(61)->minutes();

    $renderer->render($content);

    $checked = $content->fresh();
    expect($checked->finished_render_path)->toBe($previous->finished_render_path)
        ->and($checked->finished_render_hash)->toBe($previous->finished_render_hash)
        ->and($checked->finished_rendered_at->equalTo($previous->finished_rendered_at))->toBeTrue()
        ->and($checked->finished_render_checked_at->toDateTimeString())->toBe(now()->toDateTimeString());
});

test('a cached preview without a stored hash is rehashed from its palette indices', function (): void {
    $content = finishedRenderingContent(['base_width' => 20, 'base_height' => 20]);
    $renderer = resolve(BaseContentRenderer::class);
    $original = $renderer->previewSnapshot($content);
    Cache::expects('get')->once()->andReturn(base64_encode($original->png));
    Cache::expects('put')->once()->andReturnTrue();

    $cached = $renderer->previewSnapshot($content);

    expect($cached->png)->toBe($original->png)
        ->and($cached->hash)->toBe($original->hash);
});

test('base image computation does not hold a content transaction or overwrite concurrent metadata edits', function (): void {
    Storage::fake('local');
    $content = finishedRenderingContent(['base_width' => 20, 'base_height' => 20]);
    $level = DB::transactionLevel();
    interceptFinishedRenderWrite(function () use ($content, $level): void {
        expect(DB::transactionLevel())->toBe($level);
        Content::query()->findOrFail($content->id)->update(['name' => 'Edited while rendering']);
    });

    resolve(BaseContentRenderer::class)->render($content);

    expect($content->fresh()->name)->toBe('Edited while rendering')
        ->and($content->fresh()->finished_render_hash)->toHaveLength(64);
});

test('base renders discard results when render inputs change during computation', function (): void {
    Storage::fake('local');
    $content = finishedRenderingContent(['base_width' => 20, 'base_height' => 20]);
    resolve(BaseContentRenderer::class)->render($content);
    $previous = $content->fresh();
    $oldPath = $previous->finished_render_path;
    $oldHash = $previous->finished_render_hash;
    $content->update(['base_width' => 21]);
    interceptFinishedRenderWrite(function () use ($content): void {
        Content::query()->findOrFail($content->id)->update(['base_width' => 22]);
    });

    expect(fn () => resolve(BaseContentRenderer::class)->render($content))
        ->toThrow(RuntimeException::class, 'The content changed while its rendering was being generated.');
    expect($content->refresh()->base_width)->toBe(22)
        ->and($content->finished_render_path)->toBe($oldPath)
        ->and($content->finished_render_hash)->toBe($oldHash);
    Storage::disk()->assertExists($oldPath);
});

test('display snapshots retain frozen inputs without publishing stale output', function (string $change): void {
    Storage::fake('local');
    $content = finishedRenderingContent(['base_width' => 20, 'base_height' => 20]);
    resolve(BaseContentRenderer::class)->render($content);
    $oldPath = $content->fresh()->finished_render_path;
    $content->update(['base_width' => 21]);
    interceptFinishedRenderWrite(function () use ($content, $change): void {
        Content::query()->findOrFail($content->id)->update($change === 'dimensions' ? ['base_width' => 22] : ['language' => 'de']);
    });

    $snapshot = resolve(BaseContentRenderer::class)->displaySnapshot($content);

    expect($snapshot->content->base_width)->toBe(21)
        ->and($snapshot->content->language)->toBe('en')
        ->and(resolve(RasterPainter::class)->readBinary($snapshot->png)->width())->toBe(21);
    $content->refresh();
    if ($change === 'dimensions') {
        expect($content->base_width)->toBe(22);
    } else {
        expect($content->language)->toBe('de');
    }
    expect($content->finished_render_path)->toBe($oldPath);
})->with(['dimensions', 'language']);

test('changed render inputs preserve the output hash when rendered pixels are unchanged', function (): void {
    Storage::fake('local');
    $content = finishedRenderingContent(['base_width' => 1, 'base_height' => 1, 'layout' => ['elements' => []]]);
    $renderer = resolve(BaseContentRenderer::class);
    $renderer->render($content);
    $first = $content->fresh();
    $content->update(['layout' => ['elements' => [['type' => 'text', 'enabled' => false]]]]);

    $renderer->render($content);
    $second = $content->fresh();

    expect($second->finished_render_hash)->toBe($first->finished_render_hash)
        ->and($second->finished_render_input_hash)->not->toBe($first->finished_render_input_hash);
});

test('empty QR and barcode elements do not change the base content hash', function (): void {
    Storage::fake('local');
    $emptyContent = finishedRenderingContent(['base_width' => 20, 'base_height' => 20, 'layout' => ['elements' => []]]);
    $black = LogicalColor::query()->where('name', 'black')->value('id');
    $emptyCodeContent = finishedRenderingContent([
        'base_width' => 20,
        'base_height' => 20,
        'layout' => ['elements' => [
            ['type' => 'qr', 'settings' => ['value' => '', 'color' => $black]],
            ['type' => 'barcode', 'settings' => ['value' => ''], 'style' => ['color' => $black]],
        ]],
    ]);
    $renderer = resolve(BaseContentRenderer::class);

    $renderer->render($emptyContent);
    $renderer->render($emptyCodeContent);
    $emptyHash = $emptyContent->fresh()->finished_render_hash;
    $emptyCodeHash = $emptyCodeContent->fresh()->finished_render_hash;

    expect($emptyCodeHash)->toBe($emptyHash);
});

test('an unpublished finished render file is removed if saving its path fails', function (): void {
    Storage::fake('local');
    $content = finishedRenderingContent(['base_width' => 20, 'base_height' => 20]);
    Content::saving(function (Content $candidate): void {
        throw_if($candidate->isDirty('finished_render_path'), RuntimeException::class, 'Finished render metadata could not be saved.');
    });

    expect(fn () => resolve(BaseContentRenderer::class)->render($content))
        ->toThrow(RuntimeException::class, 'Finished render metadata could not be saved.');

    expect(Storage::disk('local')->allFiles('finished-renders'))->toBe([])
        ->and($content->refresh()->finished_render_path)->toBeNull();
});

test('changing foreground elements changes the finished image and hash', function (): void {
    Storage::fake('local');
    $content = finishedRenderingContent(['base_width' => 140, 'base_height' => 40]);
    $red = LogicalColor::query()->where('name', 'red')->value('id');
    $black = LogicalColor::query()->where('name', 'black')->value('id');
    $shape = ['type' => 'shape', 'width' => 140, 'height' => 40, 'settings' => ['fill_color' => $red, 'stroke_width' => 0]];
    $barcode = ['type' => 'barcode', 'width' => 140, 'height' => 40, 'settings' => ['value' => 'A'], 'style' => ['color' => $black]];
    $content->update(['layout' => ['elements' => [$shape, $barcode, $shape]]]);
    $renderer = resolve(BaseContentRenderer::class);
    $renderer->render($content);
    $first = $content->fresh();
    $hash = $first->finished_render_hash;
    $png = Storage::disk()->get($first->finished_render_path);
    $content->update(['layout' => ['elements' => [$shape, $barcode]]]);

    $renderer->render($content);
    $second = $content->fresh();

    expect(Storage::disk()->get($second->finished_render_path))->not->toBe($png)
        ->and($second->finished_render_hash)->not->toBe($hash);
});

test('a missing finished render is rebuilt with the same hash', function (): void {
    Storage::fake('local');
    $content = finishedRenderingContent(['base_width' => 20, 'base_height' => 20]);
    $renderer = resolve(BaseContentRenderer::class);
    $renderer->render($content);
    $first = $content->fresh();
    $oldPath = $first->finished_render_path;
    Storage::disk()->delete($oldPath);

    $renderer->render($content);
    $second = $content->fresh();

    expect($second->finished_render_path)->not->toBe($oldPath)
        ->and($second->finished_render_hash)->toBe($first->finished_render_hash);
    Storage::disk()->assertExists($second->finished_render_path);
    Storage::disk()->assertMissing($oldPath);
});

test('time-dependent content is rendered again when its displayed date changes', function (): void {
    Storage::fake('local');
    config(['app.timezone' => 'UTC']);
    $this->travelTo(Date::parse('2026-03-02 12:00:00', 'UTC'));
    $content = finishedRenderingContent(['base_width' => 300, 'base_height' => 80]);
    $black = LogicalColor::query()->where('name', 'black')->value('id');
    $content->update(['layout' => ['elements' => [['type' => 'datetime', 'width' => 300, 'height' => 80, 'style' => ['color' => $black]]]]]);
    $renderer = resolve(BaseContentRenderer::class);
    $renderer->render($content);
    $firstHash = $content->fresh()->finished_render_hash;

    $this->travelTo(Date::parse('2026-03-03 12:00:00', 'UTC'));
    $renderer->render($content);

    expect($content->fresh()->finished_render_hash)->not->toBe($firstHash);
});

test('unchanged resolved date and uploaded image are reused without rendering again', function (): void {
    Storage::fake('local');
    config(['app.timezone' => 'UTC']);
    $this->travelTo(Date::parse('2026-03-02 12:00:00', 'UTC'));
    $painter = resolve(RasterPainter::class);
    $content = finishedRenderingContent(['base_width' => 80, 'base_height' => 60]);
    $black = LogicalColor::query()->where('name', 'black')->value('id');
    $path = resolve(ContentImages::class)->store($content->id, $painter->canvas(4, 4, false)->png());
    $content->update(['layout' => ['elements' => [
        ['type' => 'datetime', 'style' => ['color' => $black]],
        ['type' => 'image', 'settings' => ['asset' => $path]],
    ]]]);
    resolve(BaseContentRenderer::class)->render($content);
    $first = $content->fresh();
    $hash = $first->finished_render_hash;

    $this->travelTo(Date::parse('2026-03-02 18:00:00', 'UTC'));
    $this->app->instance(RasterPainter::class, Mockery::mock(RasterPainter::class));
    resolve(BaseContentRenderer::class)->render($content);
    $second = $content->fresh();

    expect($second->finished_render_hash)->toBe($hash)
        ->and($second->finished_render_path)->toBe($first->finished_render_path);
});

test('changes to an uploaded image at the same path change the base rendering', function (): void {
    Storage::fake('local');
    $painter = resolve(RasterPainter::class);
    $content = finishedRenderingContent(['base_width' => 20, 'base_height' => 20]);
    $path = resolve(ContentImages::class)->store($content->id, $painter->canvas(4, 4, false)->png());
    $content->update(['layout' => ['elements' => [['type' => 'image', 'width' => 20, 'height' => 20, 'settings' => ['asset' => $path]]]]]);
    resolve(BaseContentRenderer::class)->render($content);
    $firstHash = $content->fresh()->finished_render_hash;
    $image = $painter->canvas(4, 4, false);
    $painter->shape($image, 'rectangle', '#FF0000', '#FF0000', 0, []);
    Storage::disk('local')->put($path, $image->png());

    resolve(BaseContentRenderer::class)->render($content);

    expect($content->fresh()->finished_render_hash)->not->toBe($firstHash);
});

test('finished images retain the resolved image snapshot alongside codes', function (): void {
    Storage::fake('local');
    $painter = resolve(RasterPainter::class);
    $content = finishedRenderingContent(['base_width' => 80, 'base_height' => 60]);
    $black = LogicalColor::query()->where('name', 'black')->value('id');
    $image = $painter->canvas(4, 4, false);
    $painter->shape($image, 'rectangle', 'red', 'red', 0, []);
    $path = resolve(ContentImages::class)->store($content->id, $image->png());
    $content->update(['layout' => ['elements' => [
        ['type' => 'qr', 'width' => 60, 'height' => 60, 'settings' => ['value' => 'snapshot', 'color' => $black]],
        ['type' => 'image', 'x' => 60, 'width' => 20, 'height' => 60, 'settings' => ['asset' => $path, 'mode' => 'fill']],
    ]]]);

    $snapshot = resolve(BaseContentRenderer::class)->displaySnapshot($content);
    Storage::disk()->put($path, $painter->canvas(4, 4, false)->png());

    $base = $painter->readBinary($snapshot->png);
    expect($base->rgb(70, 30))->toBe(0xFF0000)
        ->and(Storage::disk()->get($content->fresh()->finished_render_path))->toBe($snapshot->png);
});

test('a stale external image is reused without rendering and still reports its warning', function (): void {
    Storage::fake('local');
    Http::preventStrayRequests();
    $content = finishedRenderingContent(['base_width' => 80, 'base_height' => 60]);
    $url = 'http://127.0.0.1/image.png';
    $png = resolve(RasterPainter::class)->canvas(4, 4, false)->png();
    $key = 'external-image:'.hash('sha256', $url.':80:60');
    $version = hash('sha256', $png);
    Cache::forever("$key:$version:0", base64_encode($png));
    Cache::forever($key, ['version' => $version, 'parts' => 1, 'checked_at' => time() - 3601]);
    $content->update(['layout' => ['elements' => [['type' => 'image', 'settings' => ['source_type' => 'url', 'url' => $url]]]]]);
    resolve(BaseContentRenderer::class)->render($content);
    $path = $content->fresh()->finished_render_path;
    $this->app->instance(RasterPainter::class, Mockery::mock(RasterPainter::class));
    $renderer = resolve(BaseContentRenderer::class);

    $renderer->render($content);

    expect($content->fresh()->finished_render_path)->toBe($path)
        ->and($renderer->warnings())->toContain('The image URL resolves to a non-public address.');
    Http::assertNothingSent();
});

test('base coordinates remain unrotated regardless of display rotation', function (int $rotation): void {
    Storage::fake('local');
    $content = finishedRenderingContent(['base_width' => 6, 'base_height' => 4, 'rotation' => $rotation]);
    $red = LogicalColor::query()->where('name', 'red')->value('id');
    $content->update(['layout' => ['elements' => [[
        'type' => 'shape', 'x' => 0, 'y' => 0, 'width' => 1, 'height' => 1,
        'settings' => ['fill_color' => $red, 'stroke_width' => 0],
    ]]]]);

    resolve(BaseContentRenderer::class)->render($content);
    $image = resolve(ImageManagerInterface::class)->decodeBinary(Storage::disk('local')->get($content->fresh()->finished_render_path));

    expect($image->width())->toBe(6)
        ->and($image->height())->toBe(4)
        ->and($image->colorAt(0, 0)->toHex())->toBe('ff0000');
})->with([
    'zero' => [0],
    'ninety' => [90],
    'one eighty' => [180],
    'two seventy' => [270],
]);

test('rotation changes the shared hash without rotating the base image', function (): void {
    Storage::fake('local');
    $content = finishedRenderingContent(['base_width' => 80, 'base_height' => 60, 'rotation' => 0]);
    $renderer = resolve(BaseContentRenderer::class);
    $renderer->render($content);
    $first = $content->fresh();
    $hash = $first->finished_render_hash;
    $image = Storage::disk('local')->get($first->finished_render_path);
    $content->update(['rotation' => 90]);

    $renderer->render($content);
    $second = $content->fresh();

    expect($second->finished_render_hash)->not->toBe($hash)
        ->and(Storage::disk('local')->get($second->finished_render_path))->toBe($image);
});

test('editor preview keeps the portrait content orientation', function (): void {
    $editor = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['base_width' => 48, 'base_height' => 80, 'rotation' => 90, 'layout' => ['elements' => []]]);
    $content->users()->attach($editor);
    $view = Livewire::actingAs($editor)->test('pages::contents.editor', ['content' => $content])
        ->call('preview')->assertHasNoErrors();
    $images = resolve(PreviewImageStore::class);
    $decoder = resolve(ImageManagerInterface::class);
    $preview = $decoder->decodeBinary($images->get($content->id, $editor->id, $view->get('renderedPreviewToken')));

    expect($preview->width())->toBe(48)
        ->and($preview->height())->toBe(80);
});

test('a failed base render retains the last successful image and hash', function (): void {
    Storage::fake('local');
    $content = finishedRenderingContent(['base_width' => 80, 'base_height' => 60]);
    $renderer = resolve(BaseContentRenderer::class);
    $renderer->render($content);
    $first = $content->fresh();
    $path = $first->finished_render_path;
    $hash = $first->finished_render_hash;
    $content->update(['layout' => ['elements' => [['type' => 'invalid']]]]);

    expect(fn () => $renderer->render($content))->toThrow(RuntimeException::class);
    expect($content->refresh()->finished_render_path)->toBe($path)
        ->and($content->finished_render_hash)->toBe($hash);
    Storage::disk('local')->assertExists($path);
});

test('deleting content removes its finished rendering and overview preview', function (): void {
    Storage::fake('local');
    $content = finishedRenderingContent(['base_width' => 20, 'base_height' => 20]);
    resolve(BaseContentRenderer::class)->render($content);
    $renderPath = $content->fresh()->finished_render_path;
    $overviewPath = $content->overviewPreviewPath();
    Storage::disk('local')->put($overviewPath, 'overview');

    DB::transaction(fn () => $content->delete());

    Storage::disk('local')->assertMissing($renderPath);
    Storage::disk('local')->assertMissing($overviewPath);
    $this->assertModelMissing($content);
});

test('rolling back content deletion retains its finished rendering', function (): void {
    Storage::fake('local');
    $content = finishedRenderingContent(['base_width' => 20, 'base_height' => 20]);
    resolve(BaseContentRenderer::class)->render($content);
    $renderPath = $content->fresh()->finished_render_path;

    expect(fn () => DB::transaction(function () use ($content): void {
        $content->delete();
        throw new RuntimeException('Roll back deletion.');
    }))->toThrow(RuntimeException::class, 'Roll back deletion.');

    Storage::disk('local')->assertExists($renderPath);
    $this->assertDatabaseHas('contents', ['id' => $content->id]);
});

test('a base render queue job ignores deleted content', function (): void {
    $content = Content::factory()->create();
    $contentId = $content->id;
    $content->delete();
    $job = new RenderBaseContent($contentId, 'request-id');

    $job->handle(resolve(BaseContentRenderer::class), resolve(BaseRenderProblems::class));

    expect(BaseRenderProblem::query()->count())->toBe(0);
});

test('base render jobs use the configured attempts and exponential backoff', function (): void {
    config(['rendering.tries' => 5, 'rendering.backoff_seconds' => 30]);
    $job = new RenderBaseContent('01J00000000000000000000000', 'request-id');

    expect($job->tries())->toBe(5)
        ->and($job->backoff())->toBe([30, 60, 120, 240])
        ->and($job->queue)->toBe('normal');
});

test('a superseded base render job does not overwrite the current request status', function (): void {
    Storage::fake('local');
    $content = finishedRenderingContent([
        'base_width' => 20,
        'base_height' => 20,
        'finished_render_request_id' => 'current-request',
        'finished_render_status' => 'completed',
    ]);
    $job = new RenderBaseContent($content->id, 'superseded-request');

    $job->handle(resolve(BaseContentRenderer::class), resolve(BaseRenderProblems::class));

    expect($content->refresh()->finished_render_status)->toBe('completed');
});

test('exhausted rendering failures notify only administrators and assigned editors and recover after success', function (): void {
    Storage::fake('local');
    Notification::fake();
    $admin = User::factory()->create(['permission_admin' => true]);
    $editor = User::factory()->create(['permission_edit' => true]);
    $other = User::factory()->create(['permission_edit' => true]);
    $viewer = User::factory()->create(['permission_setup' => true]);
    $content = finishedRenderingContent(['base_width' => 80, 'base_height' => 60]);
    $content->users()->attach([$editor->id, $viewer->id]);
    $job = new RenderBaseContent($content->id, 'request-id');
    $content->finished_render_request_id = 'request-id';
    $content->save();

    $job->failed(new RuntimeException('failure'));

    Notification::assertSentTo([$admin, $editor], BaseRenderingFailed::class, fn (BaseRenderingFailed $notification) => ! $notification->recovered);
    Notification::assertNotSentTo([$other, $viewer], BaseRenderingFailed::class);
    expect(BaseRenderProblem::query()->where('content_id', $content->id)->whereNull('resolved_at')->count())->toBe(1);
    $problem = BaseRenderProblem::query()->where('content_id', $content->id)->firstOrFail();
    resolve(BaseRenderProblems::class)->markDelivered($problem->id, $admin->id);
    resolve(BaseRenderProblems::class)->markDelivered($problem->id, $editor->id);

    $content->users()->detach($editor);
    $job->handle(resolve(BaseContentRenderer::class), resolve(BaseRenderProblems::class));

    Notification::assertSentTo($admin, BaseRenderingFailed::class, fn (BaseRenderingFailed $notification) => $notification->recovered);
    $recovery = new BaseRenderingFailed($problem->id, $content->id, $content->name, 'time', 1, false, true);
    expect($recovery->shouldSend($editor, 'mail'))->toBeFalse()
        ->and($recovery->shouldSend($admin, 'mail'))->toBeTrue();
    expect(BaseRenderProblem::query()->where('content_id', $content->id)->whereNull('resolved_at')->count())->toBe(0);
});

test('unresolved rendering failures are reminded only after their configured interval', function (): void {
    Notification::fake();
    $this->travelTo(Date::parse('2026-03-02 12:00:00', 'UTC'));
    $admin = User::factory()->create(['permission_admin' => true]);
    $content = Content::factory()->create();
    $problems = resolve(BaseRenderProblems::class);
    $problems->record($content->id, false, 3);

    $this->travel(23)->hours();
    (new RepeatBaseRenderNotifications)->handle($problems);
    Notification::assertSentToTimes($admin, BaseRenderingFailed::class, 1);
    $this->travel(1)->hours();
    (new RepeatBaseRenderNotifications)->handle($problems);
    Notification::assertSentToTimes($admin, BaseRenderingFailed::class, 2);
});

test('render problem operations ignore missing records and deleted content', function (): void {
    $content = Content::factory()->create();
    $contentId = $content->id;
    $content->delete();
    $problems = resolve(BaseRenderProblems::class);

    $problems->record($contentId, false, 1);
    $problems->resolve($contentId);
    $problems->markDelivered('missing-problem', 'missing-user');

    expect(BaseRenderProblem::query()->count())->toBe(0);
});

test('repeat reminders skip problems resolved after selection', function (): void {
    Notification::fake();
    $admin = User::factory()->create(['permission_admin' => true]);
    $content = Content::factory()->create();
    $problems = resolve(BaseRenderProblems::class);
    $problems->record($content->id, false, 1);
    $problemId = BaseRenderProblem::query()->sole()->id;
    BaseRenderProblem::retrieved(function (BaseRenderProblem $problem) use ($problemId): void {
        if ($problem->id === $problemId && $problem->resolved_at === null) {
            BaseRenderProblem::query()->whereKey($problemId)->update(['resolved_at' => now()]);
        }
    });

    $problems->repeatDue();

    Notification::assertSentToTimes($admin, BaseRenderingFailed::class, 1);
});

test('a superseded rendering failure cannot replace a newer request status or notify users', function (): void {
    Notification::fake();
    $admin = User::factory()->create(['permission_admin' => true]);
    $content = Content::factory()->create();
    $content->finished_render_request_id = 'new-request';
    $content->finished_render_status = 'completed';
    $content->save();
    $oldJob = new RenderBaseContent($content->id, 'old-request');

    $oldJob->failed(new RuntimeException('failure'));

    expect($content->refresh()->finished_render_status)->toBe('completed')
        ->and(BaseRenderProblem::query()->where('content_id', $content->id)->exists())->toBeFalse();
    Notification::assertNotSentTo($admin, BaseRenderingFailed::class);
});

test('an exhausted base render size failure marks the request failed and notifies administrators critically', function (): void {
    Notification::fake();
    $admin = User::factory()->create(['permission_admin' => true]);
    $content = Content::factory()->create();
    $content->finished_render_request_id = 'request-id';
    $content->save();
    $job = new RenderBaseContent($content->id, 'request-id');

    $job->failed(new BaseRenderSizeExceeded('The finished rendering exceeds the limit.'));

    expect($content->refresh()->finished_render_status)->toBe('failed')
        ->and(BaseRenderProblem::query()->where('content_id', $content->id)->sole()->critical)->toBeTrue();
    Notification::assertSentTo($admin, BaseRenderingFailed::class, fn (BaseRenderingFailed $notification) => $notification->critical);
});

test('an oversized base render immediately notifies administrators and retains the previous output', function (): void {
    Storage::fake('local');
    Notification::fake();
    $admin = User::factory()->create(['permission_admin' => true]);
    $content = finishedRenderingContent(['base_width' => 20, 'base_height' => 20]);
    resolve(BaseContentRenderer::class)->render($content);
    $previous = $content->fresh();
    $content->update(['language' => 'de']);
    $content->finished_render_request_id = 'request-id';
    $content->save();
    $raster = Mockery::mock(FinishedRasterizer::class);
    $raster->shouldReceive('renderWithPixelIndices')->once()->andReturn([
        'png' => str_repeat('x', 50 * 1024 * 1024 + 1), 'pixelIndices' => '',
    ]);
    $this->app->instance(FinishedRasterizer::class, $raster);
    $job = new RenderBaseContent($content->id, 'request-id');

    expect(fn () => $job->handle(resolve(BaseContentRenderer::class), resolve(BaseRenderProblems::class)))
        ->toThrow(BaseRenderSizeExceeded::class);

    $current = $content->fresh();
    expect($current->finished_render_path)->toBe($previous->finished_render_path)
        ->and($current->finished_render_hash)->toBe($previous->finished_render_hash)
        ->and(BaseRenderProblem::query()->where('content_id', $content->id)->sole()->critical)->toBeTrue();
    Storage::disk('local')->assertExists($previous->finished_render_path);
    Notification::assertSentTo($admin, BaseRenderingFailed::class, fn (BaseRenderingFailed $notification) => $notification->critical && $notification->attempts === 1);
});

test('finished render size limit is enforced for cached previews', function (int $bytes, bool $exceedsLimit): void {
    Storage::fake('local');
    $content = finishedRenderingContent(['base_width' => 80, 'base_height' => 60]);
    $renderer = resolve(BaseContentRenderer::class);
    $original = $renderer->previewSnapshot($content);
    $png = str_pad($original->png, $bytes, "\0");
    Cache::expects('get')
        ->with(Mockery::pattern('/^finished-preview:/'))
        ->andReturn(['png' => base64_encode($png), 'hash' => $original->hash]);
    unset($png);

    if ($exceedsLimit) {
        expect(fn () => $renderer->previewSnapshot($content))->toThrow(BaseRenderSizeExceeded::class);
    } else {
        expect(strlen($renderer->previewSnapshot($content)->png))->toBe($bytes);
    }
})->with([
    'exact limit' => [50 * 1024 * 1024, false],
    'one byte above limit' => [50 * 1024 * 1024 + 1, true],
]);

test('email preferences suppress non-critical alerts but not critical ones', function (): void {
    Notification::fake();
    $admin = User::factory()->create(['permission_admin' => true, 'render_failure_emails' => false]);
    $content = Content::factory()->create();
    $problems = resolve(BaseRenderProblems::class);

    config(['rendering.failure_emails' => false]);
    $problems->record($content->id, false, 3);
    Notification::assertNotSentTo($admin, BaseRenderingFailed::class);
    config(['rendering.failure_emails' => true]);
    $problems->record($content->id, true, 1);
    Notification::assertSentTo($admin, BaseRenderingFailed::class, fn (BaseRenderingFailed $notification) => $notification->critical);
    $problem = BaseRenderProblem::query()->where('content_id', $content->id)->firstOrFail();
    $normal = new BaseRenderingFailed($problem->id, $content->id, $content->name, 'time', 3, false);
    $critical = new BaseRenderingFailed($problem->id, $content->id, $content->name, 'time', 1, true);
    expect($normal->shouldSend($admin, 'mail'))->toBeFalse()
        ->and($critical->shouldSend($admin, 'mail'))->toBeTrue();
});

test('failure notifications reject invalid recipients and deleted content', function (): void {
    Notification::fake();
    $admin = User::factory()->create(['permission_admin' => true]);
    $inactive = User::factory()->create(['permission_admin' => true, 'is_active' => false]);
    $content = Content::factory()->create();
    resolve(BaseRenderProblems::class)->record($content->id, true, 1);
    $problem = BaseRenderProblem::query()->sole();
    $notification = new BaseRenderingFailed($problem->id, $content->id, $content->name, 'time', 1, true);

    expect($notification->shouldSend(new stdClass, 'mail'))->toBeFalse()
        ->and($notification->shouldSend($inactive, 'mail'))->toBeFalse();
    $content->delete();
    expect($notification->shouldSend($admin, 'mail'))->toBeFalse();
});

test('render failure emails use the normal queue and configured retry policy', function (): void {
    Queue::fake([SendQueuedNotifications::class]);
    config(['rendering.tries' => 5, 'rendering.backoff_seconds' => 30]);
    User::factory()->create(['permission_admin' => true]);
    $content = Content::factory()->create();

    resolve(BaseRenderProblems::class)->record($content->id, false, 3);

    Queue::assertPushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job) => $job->queue === 'normal'
        && $job->tries === 5 && $job->backoff() === [30, 60, 120, 240]);
});

test('queued failure email is delivered only while the recipient retains access', function (): void {
    config(['queue.default' => 'database', 'mail.default' => 'array']);
    $admin = User::factory()->create(['permission_admin' => true]);
    $editor = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create();
    $content->users()->attach($editor);
    $transport = Mail::mailer('array')->getSymfonyTransport();
    expect($transport)->toBeInstanceOf(ArrayTransport::class);
    $transport->flush();

    resolve(BaseRenderProblems::class)->record($content->id, false, 3);
    $content->users()->detach($editor);
    Artisan::call('queue:work', ['--once' => true, '--queue' => 'normal']);
    Artisan::call('queue:work', ['--once' => true, '--queue' => 'normal']);

    expect($transport->messages())->toHaveCount(1)
        ->and($transport->messages()->first()->getOriginalMessage()->getTo()[0]->getAddress())->toBe($admin->email);
    $problem = BaseRenderProblem::query()->where('content_id', $content->id)->firstOrFail();
    expect($problem->recipients)->toBe([$admin->id]);
    resolve(BaseRenderProblems::class)->resolve($content->id);
    Artisan::call('queue:work', ['--once' => true, '--queue' => 'normal']);
    expect($transport->messages())->toHaveCount(2)
        ->and($transport->messages()->last()->getOriginalMessage()->getTo()[0]->getAddress())->toBe($admin->email);
});

test('a queued failure email is discarded if the rendering has already recovered', function (): void {
    config(['queue.default' => 'database', 'mail.default' => 'array']);
    User::factory()->create(['permission_admin' => true]);
    $content = Content::factory()->create();
    $transport = Mail::mailer('array')->getSymfonyTransport();
    expect($transport)->toBeInstanceOf(ArrayTransport::class);
    $transport->flush();
    $problems = resolve(BaseRenderProblems::class);

    $problems->record($content->id, false, 3);
    $problems->resolve($content->id);
    Artisan::call('queue:work', ['--once' => true, '--queue' => 'normal']);

    expect($transport->messages())->toHaveCount(0);
});

test('a failure delivered while recovery is occurring receives a recovery notification', function (): void {
    Notification::fake();
    $admin = User::factory()->create(['permission_admin' => true]);
    $content = Content::factory()->create();
    $problems = resolve(BaseRenderProblems::class);
    $problems->record($content->id, false, 3);
    $problem = BaseRenderProblem::query()->where('content_id', $content->id)->firstOrFail();
    $problems->resolve($content->id);

    $problems->markDelivered($problem->id, $admin->id);

    Notification::assertSentTo($admin, BaseRenderingFailed::class, fn (BaseRenderingFailed $notification) => $notification->recovered);
});
