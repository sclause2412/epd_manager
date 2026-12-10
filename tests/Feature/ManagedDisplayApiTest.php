<?php

declare(strict_types=1);

use App\Exceptions\BaseRenderSizeExceeded;
use App\Exceptions\DisplayRenderSizeExceeded;
use App\Exceptions\FinishedRenderFailed;
use App\Jobs\PruneDisplayVariants;
use App\Jobs\RenderDisplayVariant;
use App\Models\BaseRenderProblem;
use App\Models\Content;
use App\Models\DisplayApiKey;
use App\Models\DisplayVariant;
use App\Models\LogicalColor;
use App\Models\User;
use App\Notifications\BaseRenderingFailed;
use App\Services\Display\DisplayVariantCache;
use App\Services\Elements\BarcodePattern;
use App\Services\Elements\QrCodeMatrix;
use App\Services\Epd2\Epd2Encoder;
use App\Services\Rendering\BaseContentRenderer;
use App\Services\Rendering\BaseRenderProblems;
use App\Services\Rendering\Colors\DisplayPalette;
use App\Services\Rendering\ContentLayoutRenderer;
use App\Services\Rendering\FinishedRasterizer;
use App\Services\Rendering\Raster\RasterPainter;
use App\Support\RenderingQueuePolicy;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;

function managedDisplayContent(): Content
{
    LogicalColor::query()->firstOrCreate(['name' => 'white'], ['reference_hex' => '#FFFFFF']);
    $black = LogicalColor::query()->firstOrCreate(['name' => 'black'], ['reference_hex' => '#000000']);
    $content = Content::factory()->create([
        'base_width' => 10, 'base_height' => 10,
        'layout' => ['elements' => [[
            'type' => 'shape', 'width' => 10, 'height' => 10,
            'settings' => ['shape' => 'rectangle', 'fill_color' => $black->id, 'stroke_width' => 0],
        ]]],
    ]);
    DB::table('content_logical_color')->insert(['content_id' => $content->id, 'logical_color_id' => $black->id]);

    return $content;
}

function interceptDisplayVariantWrite(Closure $duringWrite): void
{
    $disk = Storage::disk('local');
    $mock = Mockery::mock($disk)->makePartial();
    $mock->shouldReceive('put')->once()->andReturnUsing(function (string $path, string $contents) use ($disk, $duringWrite): bool {
        $duringWrite();

        return $disk->put($path, $contents);
    });
    Storage::shouldReceive('disk')->andReturn($mock);
}

test('display image publication does not hold a content transaction or overwrite concurrent metadata edits', function (): void {
    Storage::fake('local');
    $content = resolve(BaseContentRenderer::class)->render(managedDisplayContent());
    $level = DB::transactionLevel();
    interceptDisplayVariantWrite(function () use ($content, $level): void {
        expect(DB::transactionLevel())->toBe($level);
        Content::query()->findOrFail($content->id)->update(['name' => 'Edited before publication']);
    });

    $variant = resolve(DisplayVariantCache::class)->generate($content, 10, 10, ['black'], ['#000000']);

    expect($content->refresh()->name)->toBe('Edited before publication')
        ->and(DisplayVariant::query()->sole()->body_hash)->toBe($variant->body_hash);
});

test('display variants finish their frozen snapshot despite edits before publication', function (string $change): void {
    Storage::fake('local');
    $content = resolve(BaseContentRenderer::class)->render(managedDisplayContent());
    $filesystem = Storage::getFacadeRoot();
    interceptDisplayVariantWrite(function () use ($content, $change): void {
        $current = Content::query()->findOrFail($content->id);
        $current->forceFill(match ($change) {
            'layout' => ['layout' => ['elements' => []]],
            'base' => ['finished_render_hash' => str_repeat('a', 64)],
            'rotation' => ['rotation' => 90],
        })->save();
    });

    $variant = resolve(DisplayVariantCache::class)->generate($content, 10, 10, ['black'], ['#000000']);

    expect(Storage::disk()->get($variant->path))->toBe(pack('nnC', 10, 10, 1).str_repeat("\xff", 12)."\x0f");
    expect(DisplayVariant::query()->where('content_id', $content->id)->count())->toBe(1);
    if ($change === 'layout') {
        Storage::swap($filesystem);
        $next = resolve(DisplayVariantCache::class)->generate($content, 10, 10, ['black'], ['#000000']);
        expect($next->response_id)->not->toBe($variant->response_id)
            ->and(Storage::disk()->get($variant->path))->toBe(pack('nnC', 10, 10, 1).str_repeat("\xff", 12)."\x0f");
    }
})->with(['layout', 'base', 'rotation']);

test('changing an element dithering method creates a new variant without invalidating the old body', function (): void {
    Storage::fake('local');
    $content = managedDisplayContent();
    $white = LogicalColor::query()->where('name', 'white')->sole();
    $layout = $content->layout;
    $layout['elements'][0]['settings']['fill_type'] = 'gradient';
    $layout['elements'][0]['settings']['fill_color_2'] = $white->id;
    $layout['elements'][0]['settings']['dithering'] = 'none';
    $content->update(['layout' => $layout]);
    $first = resolve(DisplayVariantCache::class)->generate($content, 10, 10, ['black'], ['#000000']);
    $oldBody = Storage::disk()->get($first->path);
    $oldHash = $content->refresh()->finished_render_hash;

    $layout['elements'][0]['settings']['dithering'] = 'blue-noise';
    $content->update(['layout' => $layout]);
    $second = resolve(DisplayVariantCache::class)->generate($content, 10, 10, ['black'], ['#000000']);

    expect($content->refresh()->finished_render_hash)->not->toBe($oldHash)
        ->and($second->response_id)->not->toBe($first->response_id)
        ->and(Storage::disk()->get($first->path))->toBe($oldBody);
});

test('deactivation before publication prevents publication of a frozen snapshot', function (): void {
    Storage::fake('local');
    $content = resolve(BaseContentRenderer::class)->render(managedDisplayContent());
    interceptDisplayVariantWrite(function () use ($content): void {
        Content::query()->findOrFail($content->id)->update(['active' => false]);
    });

    expect(fn () => resolve(DisplayVariantCache::class)->generate($content, 10, 10, ['black'], ['#000000']))
        ->toThrow(RuntimeException::class, 'The content status changed during rendering.');
    expect(DisplayVariant::query()->where('content_id', $content->id)->count())->toBe(0);
});

test('twelve barcode variants are published once and reused without rendering again', function (): void {
    Storage::fake('local');
    LogicalColor::factory()->create(['name' => 'white', 'reference_hex' => '#FFFFFF']);
    $black = LogicalColor::factory()->create(['name' => 'black', 'reference_hex' => '#000000']);
    $elements = [];
    foreach ([150, 250, 400] as $column => $width) {
        $y = 0;
        foreach ([30, 100, 150, 200] as $height) {
            $elements[] = [
                'type' => 'barcode', 'x' => [0, 150, 400][$column], 'y' => $y, 'width' => $width, 'height' => $height,
                'settings' => ['value' => '977362732627', 'format' => 'ean', 'show_text' => true],
                'style' => ['color' => $black->id],
            ];
            $y += $height;
        }
    }
    $content = Content::factory()->create([
        'base_width' => 800, 'base_height' => 480,
        'layout' => ['elements' => $elements],
    ]);
    DB::table('content_logical_color')->insert(['content_id' => $content->id, 'logical_color_id' => $black->id]);

    $first = resolve(DisplayVariantCache::class)->generate($content, 800, 480, ['black', 'red'], ['#000000', '#FF0000'], 2);
    $body = Storage::disk()->get($first->path);
    $painter = Mockery::mock(RasterPainter::class);
    $painter->shouldNotReceive('canvas');
    $this->app->instance(RasterPainter::class, $painter);
    $second = resolve(DisplayVariantCache::class)->generate($content, 800, 480, ['black', 'red'], ['#000000', '#FF0000'], 2);

    expect($body)->toStartWith("EPD2\x02")
        ->and(hash('sha256', $body))->toBe($first->response_id)
        ->and($second->response_id)->toBe($first->response_id)
        ->and(Storage::disk()->get($second->path))->toBe($body)
        ->and(DisplayVariant::query()->count())->toBe(1);
});

test('managed display metadata and image share the same cached EPD2 body', function (): void {
    Storage::fake('local');
    $content = managedDisplayContent();
    $parameters = ['CONTENT_ID' => $content->content_id, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black|red'];

    $metadata = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', $parameters)->assertOk()->json();
    $again = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', $parameters)->assertOk()->json();
    $image = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->post('/api/display/image', ['RESPONSE_ID' => $metadata['response_id']])->assertOk();

    expect($again['response_id'])->toBe($metadata['response_id']);
    expect(DisplayVariant::query()->count())->toBe(1);
    expect($image->getContent())->toStartWith(pack('nnC', 10, 10, 2));
    expect(strlen($image->getContent()))->toBe(31);
    expect(hash('sha256', $image->getContent()))->toBe($metadata['hash']);
    expect(substr($image->getContent(), 5, 12))->toBe(str_repeat("\xff", 12));
    $this->withHeader('X-API-Key', '00000000000000000000000000000000')->withHeader('If-None-Match', '"'.$metadata['hash'].'"')
        ->post('/api/display/image', ['RESPONSE_ID' => $metadata['response_id']])->assertStatus(304);
});

test('a corrupt cached image is rejected and regenerated on the next metadata request', function (): void {
    Storage::fake('local');
    $content = managedDisplayContent();
    $parameters = ['CONTENT_ID' => $content->content_id, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black'];
    $metadata = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', $parameters)->assertOk()->json();
    $path = DisplayVariant::query()->where('response_id', $metadata['response_id'])->sole()->path;
    Storage::disk('local')->put($path, 'corrupt');

    $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/image', ['RESPONSE_ID' => $metadata['response_id']])->assertStatus(500);
    $regenerated = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', $parameters)->assertOk()->json();
    $image = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->post('/api/display/image', ['RESPONSE_ID' => $regenerated['response_id']])->assertOk();

    expect($regenerated['hash'])->toBe($metadata['hash'])
        ->and(hash('sha256', $image->getContent()))->toBe($metadata['hash'])
        ->and(DisplayVariant::query()->count())->toBe(1);
    Storage::disk('local')->assertExists($path);
});

test('new base output changes the image hash and response ID', function (): void {
    Storage::fake('local');
    $content = managedDisplayContent();
    $red = LogicalColor::factory()->create(['name' => 'red', 'reference_hex' => '#FF0000']);
    DB::table('content_logical_color')->insert(['content_id' => $content->id, 'logical_color_id' => $red->id]);
    $parameters = ['CONTENT_ID' => $content->content_id, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black|red'];
    $first = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', $parameters)->assertOk()->json();
    $layout = $content->layout;
    $layout['elements'][0]['settings']['fill_color'] = $red->id;
    $content->update(['layout' => $layout]);

    $second = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', $parameters)->assertOk()->json();

    expect($first['response_id'])->toBe($first['hash'])
        ->and($second['response_id'])->toBe($second['hash'])
        ->and($second['response_id'])->not->toBe($first['response_id']);
    expect($second['hash'])->not->toBe($first['hash']);
    expect(DisplayVariant::query()->count())->toBe(2);
    $oldBody = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/image', ['RESPONSE_ID' => $first['response_id']])->assertOk()->getContent();
    expect(hash('sha256', $oldBody))->toBe($first['hash']);
});

test('identical EPD2 bodies are stored once and kept while another content references them', function (): void {
    Storage::fake('local');
    $firstContent = managedDisplayContent();
    $secondContent = managedDisplayContent();
    $parameters = ['WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black|red'];

    $first = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', [
        ...$parameters, 'CONTENT_ID' => $firstContent->content_id,
    ])->assertOk()->json();
    $second = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', [
        ...$parameters, 'CONTENT_ID' => $secondContent->content_id,
    ])->assertOk()->json();
    $variants = DisplayVariant::query()->where('response_id', $first['response_id'])->get();

    expect($first['response_id'])->toBe($first['hash'])
        ->and($second['response_id'])->toBe($first['response_id'])
        ->and($variants)->toHaveCount(2)
        ->and($variants->pluck('path')->unique())->toHaveCount(1)
        ->and(Storage::disk('local')->files('display-variants'))->toHaveCount(1);

    $firstContent->update(['active' => false]);

    $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->post('/api/display/image', ['RESPONSE_ID' => $second['response_id']])
        ->assertOk();
    Storage::disk('local')->assertExists($variants->first()->path);
});

test('legacy variants move to body-hash paths when reused', function (): void {
    Storage::fake('local');
    $content = managedDisplayContent();
    $parameters = ['CONTENT_ID' => $content->content_id, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black'];
    $metadata = $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->postJson('/api/display/current', $parameters)->assertOk()->json();
    $variant = DisplayVariant::query()->sole();
    $oldPath = 'display-variants/legacy-'.$variant->body_hash.'.epd';
    Storage::disk('local')->move($variant->path, $oldPath);
    $variant->path = $oldPath;
    $variant->response_id = hash('sha256', 'legacy-response-id');
    $variant->save();

    $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->postJson('/api/display/current', $parameters)->assertOk();

    $updatedVariant = DisplayVariant::query()->sole();
    expect($updatedVariant->path)->toBe('display-variants/'.$metadata['hash'].'.epd')
        ->and($updatedVariant->response_id)->toBe($metadata['hash']);
    Storage::disk('local')->assertExists($updatedVariant->path);
    Storage::disk('local')->assertMissing($oldPath);
});

test('unreferenced EPD2 files are removed when variant persistence fails', function (): void {
    Storage::fake('local');
    $content = managedDisplayContent();
    DisplayVariant::creating(static function (): never {
        throw new RuntimeException('Variant persistence failed.');
    });

    expect(fn () => resolve(DisplayVariantCache::class)->generate($content, 10, 10, ['black'], ['#000000']))
        ->toThrow(RuntimeException::class, 'Variant persistence failed.');

    expect(DisplayVariant::query()->count())->toBe(0);
    expect(Storage::disk('local')->files('display-variants'))->toBe([]);
});

test('invalid keys and inactive content cannot fetch metadata or an existing image', function (): void {
    Storage::fake('local');
    $content = managedDisplayContent();
    $parameters = ['CONTENT_ID' => $content->content_id, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black'];
    $metadata = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', $parameters)->assertOk()->json();
    $path = DisplayVariant::query()->where('response_id', $metadata['response_id'])->sole()->path;

    $this->withHeader('X-API-Key', 'other-key')->postJson('/api/display/current', $parameters)->assertForbidden();
    $this->withHeader('X-API-Key', 'other-key')->postJson('/api/display/image', ['RESPONSE_ID' => $metadata['response_id']])->assertForbidden();
    $content->update(['active' => false]);
    expect(DisplayVariant::query()->count())->toBe(0);
    Storage::disk('local')->assertMissing($path);
    $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/image', ['RESPONSE_ID' => $metadata['response_id']])->assertNotFound();
});

test('expired variants are removed but recently accessed variants are retained', function (): void {
    Storage::fake('local');
    $content = managedDisplayContent();
    $parameters = ['CONTENT_ID' => $content->content_id, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black'];
    $metadata = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', $parameters)->assertOk()->json();
    $path = DisplayVariant::query()->where('response_id', $metadata['response_id'])->sole()->path;
    $this->travel(9)->days();
    $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/image', ['RESPONSE_ID' => $metadata['response_id']])->assertOk();
    $this->travel(2)->days();
    resolve(PruneDisplayVariants::class)->handle();
    expect(DisplayVariant::query()->count())->toBe(1);

    $this->travel(9)->days();
    resolve(PruneDisplayVariants::class)->handle();
    expect(DisplayVariant::query()->count())->toBe(0);
    Storage::disk('local')->assertMissing($path);
});

test('a missing cached variant file is regenerated on the next metadata request', function (): void {
    Storage::fake('local');
    $content = managedDisplayContent();
    $parameters = ['CONTENT_ID' => $content->content_id, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black'];
    $metadata = $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->postJson('/api/display/current', $parameters)->assertOk()->json();
    $variant = DisplayVariant::query()->where('response_id', $metadata['response_id'])->sole();
    Storage::disk('local')->delete($variant->path);

    $regenerated = $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->postJson('/api/display/current', $parameters)->assertOk()->json();

    $updatedVariant = DisplayVariant::query()->sole();
    expect($regenerated['hash'])->toBe($metadata['hash'])
        ->and($updatedVariant->path)->toBe($variant->path)
        ->and(DisplayVariant::query()->count())->toBe(1);
    Storage::disk('local')->assertExists($updatedVariant->path);
});

test('variant pruning skips a content record deleted after the stale variant was loaded', function (): void {
    Storage::fake('local');
    $content = managedDisplayContent();
    $metadata = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', [
        'CONTENT_ID' => $content->content_id, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black',
    ])->assertOk()->json();
    $variantId = DisplayVariant::query()->where('response_id', $metadata['response_id'])->value('id');
    $this->travel(11)->days();
    DisplayVariant::retrieved(function (DisplayVariant $variant) use ($content, $variantId): void {
        if ($variant->id === $variantId) {
            $content->delete();
        }
    });

    resolve(PruneDisplayVariants::class)->handle();

    expect($content->fresh())->toBeNull();
});

test('rendering failures queue a high-priority retry without publishing a variant', function (): void {
    Storage::fake('local');
    Queue::fake([RenderDisplayVariant::class]);
    $content = managedDisplayContent();
    $content->update(['layout' => ['elements' => [['type' => 'invalid']]]]);

    $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', [
        'CONTENT_ID' => $content->content_id, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black',
    ])->assertNotFound();

    Queue::assertPushedOn('high', RenderDisplayVariant::class);
    expect(DisplayVariant::query()->count())->toBe(0);
});

test('a concurrent request times out within 30 seconds without releasing the generating lock', function (): void {
    Storage::fake('local');
    Queue::fake([RenderDisplayVariant::class]);
    $this->freezeTime();
    Sleep::fake(syncWithCarbon: true);
    $content = managedDisplayContent();
    $key = DisplayVariantCache::requestKey($content->id, 10, 10, ['black'], ['#000000']);
    $lock = Cache::lock('display-variant:'.$key, 3600);
    expect($lock->get())->toBeTrue();
    $started = now();

    try {
        $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', [
            'CONTENT_ID' => $content->content_id, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black',
        ])->assertStatus(500);

        expect($started->diffInMilliseconds(now()))->toBeLessThanOrEqual(30000);
        expect($started->diffInMilliseconds(now()))->toBeGreaterThanOrEqual(29000);
        expect(Cache::lock('display-variant:'.$key, 3600)->get())->toBeFalse();
        Queue::assertNotPushed(RenderDisplayVariant::class);
    } finally {
        $lock->release();
        Sleep::fake(false);
    }
});

test('unknown colors with identical output share a response identifier', function (): void {
    Storage::fake('local');
    Log::spy();
    $content = managedDisplayContent();
    $parameters = ['CONTENT_ID' => $content->content_id, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black|blue'];
    $first = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', $parameters)->assertOk()->json();
    $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', $parameters)->assertOk();
    $image = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->post('/api/display/image', ['RESPONSE_ID' => $first['response_id']])->assertOk();
    $parameters['COLORS'] = 'black|green';
    $second = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', $parameters)->assertOk()->json();

    expect(substr($image->getContent(), 18))->toBe(str_repeat("\0", 13));
    expect($second['hash'])->toBe($first['hash'])
        ->and($second['response_id'])->toBe($first['response_id']);
    Log::shouldHaveReceived('warning')->twice();
});

test('display QR codes preserve the encoded module pattern at content resolution', function (): void {
    Storage::fake('local');
    LogicalColor::factory()->create(['name' => 'white', 'reference_hex' => '#FFFFFF']);
    $black = LogicalColor::factory()->create(['name' => 'black', 'reference_hex' => '#000000']);
    $content = Content::factory()->create([
        'base_width' => 290, 'base_height' => 120,
        'layout' => ['elements' => [
            ['type' => 'qr', 'x' => 30, 'y' => 10, 'width' => 100, 'height' => 100, 'settings' => ['value' => 'hello', 'color' => $black->id]],
        ]],
    ]);
    DB::table('content_logical_color')->insert(['content_id' => $content->id, 'logical_color_id' => $black->id]);
    $cache = resolve(DisplayVariantCache::class);
    $body = $cache->body($cache->generate($content, 290, 120, ['black'], ['#000000']));
    $matrix = QrCodeMatrix::fromValue('hello');
    $quietZone = 4;
    expect($matrix->getWidth())->toBe(21);

    for ($y = 0; $y < $matrix->getHeight(); $y++) {
        for ($x = 0; $x < $matrix->getWidth(); $x++) {
            $pixelX = 30 + 6 + ($x + $quietZone) * 3 + 1;
            $pixelY = 10 + 6 + ($y + $quietZone) * 3 + 1;
            $pixel = $pixelY * 290 + $pixelX;
            $isBlack = (ord($body[5 + intdiv($pixel, 8)]) & (1 << ($pixel % 8))) !== 0;

            expect($isBlack)->toBe($matrix->get($x, $y) === 1);
        }
    }
});

test('display barcodes use integer modules at the fixed content resolution', function (string $format, string $value, int $elementWidth): void {
    Storage::fake('local');
    LogicalColor::factory()->create(['name' => 'white', 'reference_hex' => '#FFFFFF']);
    $black = LogicalColor::factory()->create(['name' => 'black', 'reference_hex' => '#000000']);
    $content = Content::factory()->create([
        'base_width' => 160, 'base_height' => 60,
        'layout' => ['elements' => [[
            'type' => 'barcode', 'x' => 10, 'y' => 10, 'width' => $elementWidth, 'height' => 30,
            'settings' => ['format' => $format, 'value' => $value, 'show_text' => false],
            'style' => ['color' => $black->id],
        ]]],
    ]);
    DB::table('content_logical_color')->insert(['content_id' => $content->id, 'logical_color_id' => $black->id]);
    $parameters = ['CONTENT_ID' => $content->content_id, 'WIDTH' => 160, 'HEIGHT' => 60, 'COLORS' => 'black|unknown|red'];
    $metadata = $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->postJson('/api/display/current', $parameters)->assertOk()->json();
    $body = $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->post('/api/display/image', ['RESPONSE_ID' => $metadata['response_id']])->assertOk()->getContent();
    $row = '';
    for ($x = 0; $x < 160; $x++) {
        $pixel = 25 * 160 + $x;
        $row .= (ord($body[5 + intdiv($pixel, 8)]) & (1 << ($pixel % 8))) === 0 ? '0' : '1';
    }
    $modules = BarcodePattern::encode($value, $format);
    $left = 10 + intdiv($elementWidth - strlen($modules), 2);

    expect($row)->toBe(str_repeat('0', $left).$modules.str_repeat('0', 160 - $left - strlen($modules)))
        ->and(substr($body, 5 + 1200))->toBe(str_repeat("\0", 2400))
        ->and(hash('sha256', $body))->toBe($metadata['hash']);
})->with([
    'Code 128' => ['code128', 'A', 70],
    'EAN-8' => ['ean', '9638507', 90],
    'EAN-13' => ['ean', '400638133393', 130],
]);

test('display barcode composition preserves normal element ordering and palette mapping', function (): void {
    Storage::fake('local');
    LogicalColor::factory()->create(['name' => 'white', 'reference_hex' => '#FFFFFF']);
    $black = LogicalColor::factory()->create(['name' => 'black', 'reference_hex' => '#000000']);
    $red = LogicalColor::factory()->create(['name' => 'red', 'reference_hex' => '#FF0000']);
    $content = Content::factory()->create([
        'base_width' => 140, 'base_height' => 40,
        'layout' => ['elements' => [
            ['type' => 'shape', 'width' => 140, 'height' => 40, 'settings' => ['fill_color' => $red->id, 'stroke_width' => 0]],
            ['type' => 'barcode', 'width' => 140, 'height' => 40, 'settings' => ['value' => 'A', 'show_text' => false], 'style' => ['color' => $black->id]],
            ['type' => 'shape', 'x' => 24, 'y' => 0, 'width' => 4, 'height' => 40, 'settings' => ['fill_color' => $red->id, 'stroke_width' => 0]],
        ]],
    ]);
    DB::table('content_logical_color')->insert([
        ['content_id' => $content->id, 'logical_color_id' => $black->id],
        ['content_id' => $content->id, 'logical_color_id' => $red->id],
    ]);
    $metadata = $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->postJson('/api/display/current', ['CONTENT_ID' => $content->content_id, 'WIDTH' => 140, 'HEIGHT' => 40, 'COLORS' => 'black|red'])
        ->assertOk()->json();
    $body = $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->post('/api/display/image', ['RESPONSE_ID' => $metadata['response_id']])->assertOk()->getContent();
    $black = substr($body, 5, 700);
    $red = substr($body, 705, 700);

    expect(ord($black[3]) & 0x0F)->toBe(0)
        ->and(ord($red[3]) & 0x0F)->toBe(0x0F)
        ->and(ord($black[3]) & 0xC0)->toBe(0xC0)
        ->and(ord($red[0]))->toBe(0);
});

test('empty and disabled display barcodes leave underlying content unchanged', function (): void {
    Storage::fake('local');
    $content = managedDisplayContent();
    $black = LogicalColor::query()->where('name', 'black')->sole();
    $content->update(['layout' => ['elements' => [
        ...$content->layout['elements'],
        ['type' => 'barcode', 'width' => 10, 'height' => 10, 'settings' => ['value' => ''], 'style' => ['color' => $black->id]],
        ['type' => 'barcode', 'enabled' => false, 'width' => 10, 'height' => 10, 'settings' => ['value' => 'A']],
    ]]]);

    $variant = resolve(DisplayVariantCache::class)->generate($content, 10, 10, ['black'], ['#000000']);

    expect(Storage::disk()->get($variant->path))->toBe(pack('nnC', 10, 10, 1).str_repeat("\xff", 12)."\x0f");
});

test('barcode colors are mapped without dithering even after a normal foreground layer', function (): void {
    Storage::fake('local');
    LogicalColor::factory()->create(['name' => 'white', 'reference_hex' => '#FFFFFF']);
    $black = LogicalColor::factory()->create(['name' => 'black', 'reference_hex' => '#000000']);
    $red = LogicalColor::factory()->create(['name' => 'red', 'reference_hex' => '#FF0000']);
    $content = Content::factory()->create([
        'base_width' => 140, 'base_height' => 40,
        'layout' => ['elements' => [
            ['type' => 'barcode', 'width' => 140, 'height' => 40, 'settings' => ['value' => 'A', 'show_text' => false], 'style' => ['color' => $black->id]],
            ['type' => 'shape', 'x' => 0, 'y' => 0, 'width' => 4, 'height' => 4, 'settings' => ['fill_color' => $red->id, 'stroke_width' => 0]],
        ]],
    ]);
    DB::table('content_logical_color')->insert([
        ['content_id' => $content->id, 'logical_color_id' => $black->id],
        ['content_id' => $content->id, 'logical_color_id' => $red->id],
    ]);
    $variant = resolve(DisplayVariantCache::class)->generate($content, 140, 40, ['black', 'red'], ['#000000', '#FF0000']);
    $body = Storage::disk()->get($variant->path);

    for ($y = 0; $y < 40; $y++) {
        $pixel = $y * 140 + 24;
        expect(ord($body[5 + intdiv($pixel, 8)]) & (1 << ($pixel % 8)))->not->toBe(0);
    }
});

test('barcode API output supports both EPD2 versions and all content rotations', function (int $rotation, int $version): void {
    Storage::fake('local');
    LogicalColor::factory()->create(['name' => 'white', 'reference_hex' => '#FFFFFF']);
    $black = LogicalColor::factory()->create(['name' => 'black', 'reference_hex' => '#000000']);
    $width = in_array($rotation, [90, 270], true) ? 40 : 140;
    $height = in_array($rotation, [90, 270], true) ? 140 : 40;
    $element = [
        'type' => 'barcode', 'x' => 70, 'y' => 20, 'width' => 130, 'height' => 32,
        'anchor' => 'center', 'rotation' => 5,
        'settings' => ['value' => 'A', 'show_text' => true],
        'style' => ['color' => $black->id],
    ];
    $content = Content::factory()->create([
        'base_width' => 140, 'base_height' => 40, 'rotation' => $rotation,
        'layout' => ['elements' => [$element]],
    ]);
    DB::table('content_logical_color')->insert(['content_id' => $content->id, 'logical_color_id' => $black->id]);
    $metadata = $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->postJson('/api/display/current', ['CONTENT_ID' => $content->content_id, 'WIDTH' => $width, 'HEIGHT' => $height, 'COLORS' => 'black', 'VERSION' => $version])
        ->assertOk()->json();
    $body = $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->post('/api/display/image', ['RESPONSE_ID' => $metadata['response_id']])->assertOk()->getContent();
    $element['style']['color'] = '#000000';
    $reference = resolve(RasterPainter::class)->readBinary(resolve(ContentLayoutRenderer::class)->render([$element], 140, 40));
    $palette = new DisplayPalette(['white', 'black']);
    $expected = resolve(Epd2Encoder::class)->encode($reference, 1, fn (int $rgb): ?int => $palette->nearest($rgb) === 1 ? 0 : null, $rotation, $version);

    expect($body)->toBe($expected)
        ->and(hash('sha256', $body))->toBe($metadata['hash'])
        ->and($metadata['response_id'])->toBe($metadata['hash']);
})->with([0, 90, 180, 270])->with([1, 2]);

test('barcode API labels stay in the bar color after palette reduction and normal foreground composition', function (string $color, int $scale): void {
    Storage::fake('local');
    LogicalColor::factory()->create(['name' => 'white', 'reference_hex' => '#FFFFFF']);
    $black = LogicalColor::factory()->create(['name' => 'black', 'reference_hex' => $color === 'black' ? '#000000' : $color]);
    $red = LogicalColor::factory()->create(['name' => 'red', 'reference_hex' => '#FF0000']);
    $width = 200 * $scale;
    $height = 100 * $scale;
    $content = Content::factory()->create([
        'base_width' => $width, 'base_height' => $height,
        'layout' => ['elements' => [
            ['type' => 'barcode', 'width' => $width, 'height' => $height,
                'settings' => ['value' => '977362732627', 'format' => 'ean', 'show_text' => true], 'style' => ['color' => $black->id]],
            ['type' => 'shape', 'width' => 4, 'height' => 4, 'settings' => ['fill_color' => $red->id, 'stroke_width' => 0]],
        ]],
    ]);
    DB::table('content_logical_color')->insert([
        ['content_id' => $content->id, 'logical_color_id' => $black->id],
        ['content_id' => $content->id, 'logical_color_id' => $red->id],
    ]);
    $metadata = $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->postJson('/api/display/current', [
            'CONTENT_ID' => $content->content_id, 'WIDTH' => $width, 'HEIGHT' => $height, 'COLORS' => 'black|red',
        ])->assertOk()->json();
    $body = $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->post('/api/display/image', ['RESPONSE_ID' => $metadata['response_id']])->assertOk()->getContent();
    $planeSize = intdiv($width * $height, 8);
    $black = substr($body, 5, $planeSize);
    $red = substr($body, 5 + $planeSize, $planeSize);
    $labelInk = 0;
    $redLabelInk = 0;
    for ($y = $height - (12 * $scale); $y < $height; $y++) {
        for ($x = 0; $x < $width; $x++) {
            $pixel = $y * $width + $x;
            $mask = 1 << ($pixel % 8);
            $redLabelInk += (ord($red[intdiv($pixel, 8)]) & $mask) === 0 ? 0 : 1;
            $labelInk += (ord($black[intdiv($pixel, 8)]) & $mask) === 0 ? 0 : 1;
        }
    }
    $barPixel = $scale === 1 ? 52 : 57;
    $barMask = 1 << ($barPixel % 8);

    expect($labelInk)->toBeGreaterThan(0)
        ->and($redLabelInk)->toBe(0)
        ->and(ord($black[intdiv($barPixel, 8)]) & $barMask)->toBe($barMask)
        ->and(ord($red[intdiv($barPixel, 8)]) & $barMask)->toBe(0)
        ->and(ord($red[0]) & 0x0F)->toBe(0x0F)
        ->and(hash('sha256', $body))->toBe($metadata['hash']);
})->with(['black', '#444444'])->with([1, 2]);

test('scheduled barcode output retains the last successful layout until a new base render', function (): void {
    Storage::fake('local');
    LogicalColor::factory()->create(['name' => 'white', 'reference_hex' => '#FFFFFF']);
    $black = LogicalColor::factory()->create(['name' => 'black', 'reference_hex' => '#000000']);
    $content = Content::factory()->create([
        'base_width' => 140, 'base_height' => 40, 'rendering_mode' => 'scheduled',
        'layout' => ['elements' => [[
            'type' => 'barcode', 'width' => 140, 'height' => 40, 'settings' => ['value' => 'A'], 'style' => ['color' => $black->id],
        ]]],
    ]);
    DB::table('content_logical_color')->insert(['content_id' => $content->id, 'logical_color_id' => $black->id]);
    $renderer = resolve(BaseContentRenderer::class);
    $renderer->render($content);
    $expected = resolve(DisplayVariantCache::class)->generate($content, 140, 40, ['black'], ['#000000']);
    $oldBody = Storage::disk()->get($expected->path);
    $content->update(['layout' => ['elements' => [[
        'type' => 'barcode', 'width' => 140, 'height' => 40, 'settings' => ['value' => 'B'], 'style' => ['color' => $black->id],
    ]]]]);

    $stale = resolve(DisplayVariantCache::class)->generate($content, 140, 40, ['black'], ['#000000']);
    expect(Storage::disk()->get($stale->path))->toBe($oldBody);
    $renderer->render($content);
    $fresh = resolve(DisplayVariantCache::class)->generate($content, 140, 40, ['black'], ['#000000']);

    expect($fresh->response_id)->not->toBe($stale->response_id)
        ->and(Storage::disk()->get($stale->path))->toBe($oldBody);
});

test('display barcode rendering failures retain previous variants and queue a retry', function (): void {
    Storage::fake('local');
    Queue::fake([RenderDisplayVariant::class]);
    LogicalColor::factory()->create(['name' => 'white', 'reference_hex' => '#FFFFFF']);
    $black = LogicalColor::factory()->create(['name' => 'black', 'reference_hex' => '#000000']);
    $content = Content::factory()->create([
        'base_width' => 140, 'base_height' => 40,
        'layout' => ['elements' => [[
            'type' => 'barcode', 'width' => 140, 'height' => 40, 'settings' => ['value' => 'A'], 'style' => ['color' => $black->id],
        ]]],
    ]);
    DB::table('content_logical_color')->insert(['content_id' => $content->id, 'logical_color_id' => $black->id]);
    $previous = resolve(DisplayVariantCache::class)->generate($content, 140, 40, ['black'], ['#000000']);
    $layout = $content->layout;
    $layout['elements'][0]['width'] = 1;
    $content->update(['layout' => $layout]);

    $fallback = $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->postJson('/api/display/current', ['CONTENT_ID' => $content->content_id, 'WIDTH' => 140, 'HEIGHT' => 40, 'COLORS' => 'black'])
        ->assertOk()->json();

    expect($fallback['response_id'])->toBe($previous->response_id)
        ->and(DisplayVariant::query()->sole()->response_id)->toBe($previous->response_id);
    Storage::disk()->assertExists($previous->path);
    Queue::assertPushedOn('high', RenderDisplayVariant::class);
});

test('corrupt scheduled render snapshots fail explicitly without publishing output', function (string $field, mixed $invalid): void {
    Storage::fake('local');
    $content = managedDisplayContent();
    $content->update(['rendering_mode' => 'scheduled']);
    $rendered = resolve(BaseContentRenderer::class)->render($content);
    $snapshot = $rendered->fresh()->finished_render_snapshot;
    $snapshot[$field] = $invalid;
    $rendered->forceFill(['finished_render_snapshot' => $snapshot])->save();

    expect(fn () => resolve(DisplayVariantCache::class)->generate($content, 10, 10, ['black'], ['#000000']))
        ->toThrow(RuntimeException::class, 'The saved finished render is invalid.');
    expect(DisplayVariant::query()->count())->toBe(0);
})->with([
    'invalid width' => ['width', 'invalid'],
    'invalid height' => ['height', null],
    'invalid palette' => ['palette', 'invalid'],
]);

test('exhausted display retries notify authorized users and recover independently of base errors', function (): void {
    Storage::fake('local');
    Notification::fake();
    $content = managedDisplayContent();
    $admin = User::factory()->create(['permission_admin' => true]);
    $job = new RenderDisplayVariant($content->id, 10, 10, ['black'], ['#000000']);
    $job->failed(new RuntimeException('Display rendering failed.'));

    Notification::assertSentTo($admin, BaseRenderingFailed::class, fn (BaseRenderingFailed $notification): bool => $notification->stage === 'display' && ! $notification->recovered);
    expect(BaseRenderProblem::query()->where('stage', 'display')->whereNull('resolved_at')->count())->toBe(1);
    $job->handle(resolve(DisplayVariantCache::class), resolve(BaseRenderProblems::class));
    expect(BaseRenderProblem::query()->where('stage', 'display')->whereNull('resolved_at')->count())->toBe(0);
});

test('queued display retries retain the requested EPD2 version', function (): void {
    Storage::fake('local');
    $content = managedDisplayContent();
    $job = new RenderDisplayVariant($content->id, 10, 10, ['black'], ['#000000'], 2);

    $job->handle(resolve(DisplayVariantCache::class), resolve(BaseRenderProblems::class));

    $variant = DisplayVariant::query()->sole();
    expect($variant->version)->toBe(2)
        ->and(Storage::disk()->get($variant->path))->toStartWith("EPD2\x02");
});

test('display render retry jobs use the configured attempts and backoff', function (): void {
    config(['rendering.tries' => 5, 'rendering.backoff_seconds' => 30]);
    $job = new RenderDisplayVariant('01J00000000000000000000000', 10, 10, ['black'], ['#000000']);

    expect($job->tries())->toBe(RenderingQueuePolicy::tries())
        ->and($job->backoff())->toBe([30, 60, 120, 240]);
});

test('display render retry jobs return for missing or inactive content', function (): void {
    $content = managedDisplayContent();
    $contentId = $content->id;
    $content->delete();
    $missingContentJob = new RenderDisplayVariant($contentId, 10, 10, ['black'], ['#000000']);
    $inactiveContent = managedDisplayContent();
    $inactiveContent->update(['active' => false]);
    $inactiveContentJob = new RenderDisplayVariant($inactiveContent->id, 10, 10, ['black'], ['#000000']);

    $missingContentJob->handle(resolve(DisplayVariantCache::class), resolve(BaseRenderProblems::class));
    $inactiveContentJob->handle(resolve(DisplayVariantCache::class), resolve(BaseRenderProblems::class));

    expect(DisplayVariant::query()->count())->toBe(0)
        ->and(BaseRenderProblem::query()->count())->toBe(0);
});

test('display render retry jobs ignore dimensions that are no longer compatible', function (): void {
    Storage::fake('local');
    Log::spy();
    $content = managedDisplayContent();
    $job = new RenderDisplayVariant($content->id, 11, 10, ['black'], ['#000000']);

    $job->handle(resolve(DisplayVariantCache::class), resolve(BaseRenderProblems::class));

    expect(DisplayVariant::query()->count())->toBe(0);
    Log::shouldHaveReceived('info')->once();
});

test('display render retries rethrow ordinary finished rendering failures without recording an immediate critical alert', function (): void {
    Storage::fake('local');
    $content = managedDisplayContent();
    $content->update(['layout' => ['elements' => [['type' => 'invalid']]]]);
    $job = new RenderDisplayVariant($content->id, 10, 10, ['black'], ['#000000']);

    expect(fn () => $job->handle(resolve(DisplayVariantCache::class), resolve(BaseRenderProblems::class)))
        ->toThrow(FinishedRenderFailed::class);
    expect(BaseRenderProblem::query()->count())->toBe(0)
        ->and(DisplayVariant::query()->count())->toBe(0);
});

test('display render retry jobs record and rethrow an oversized display failure', function (): void {
    $content = managedDisplayContent();
    $colors = array_fill(0, 27, '#000000');
    $names = array_map(static fn (int $index): string => 'unknown-'.$index, array_keys($colors));
    $job = new RenderDisplayVariant($content->id, 4000, 4000, $names, $colors);

    expect(fn () => $job->handle(resolve(DisplayVariantCache::class), resolve(BaseRenderProblems::class)))
        ->toThrow(DisplayRenderSizeExceeded::class);

    $problem = BaseRenderProblem::query()->sole();
    expect($problem->stage)->toBe('display')
        ->and($problem->critical)->toBeTrue();
});

test('display render retry jobs immediately record an oversized finished render as critical', function (): void {
    Storage::fake('local');
    Notification::fake();
    $admin = User::factory()->create(['permission_admin' => true]);
    $content = managedDisplayContent();
    $raster = Mockery::mock(FinishedRasterizer::class);
    $raster->shouldReceive('renderWithPixelIndices')->once()->andReturn([
        'png' => str_repeat('x', 50 * 1024 * 1024 + 1), 'pixelIndices' => '',
    ]);
    $this->app->instance(FinishedRasterizer::class, $raster);
    $job = new RenderDisplayVariant($content->id, 10, 10, ['black'], ['#000000']);

    try {
        $job->handle(resolve(DisplayVariantCache::class), resolve(BaseRenderProblems::class));
        $this->fail('The oversized finished rendering must fail.');
    } catch (FinishedRenderFailed $exception) {
        expect($exception->getPrevious())->toBeInstanceOf(BaseRenderSizeExceeded::class);
    }

    $problem = BaseRenderProblem::query()->sole();
    expect($problem->stage)->toBe('base')
        ->and($problem->critical)->toBeTrue()
        ->and(DisplayVariant::query()->count())->toBe(0);
    Notification::assertSentTo($admin, BaseRenderingFailed::class, fn (BaseRenderingFailed $notification) => $notification->critical);
});

test('failed display retries record base and display size failures as critical', function (): void {
    $content = managedDisplayContent();
    $baseJob = new RenderDisplayVariant($content->id, 10, 10, ['black'], ['#000000']);
    $displayJob = new RenderDisplayVariant($content->id, 10, 10, ['black'], ['#000000']);

    $baseJob->failed(new FinishedRenderFailed('Finished render failed.', previous: new BaseRenderSizeExceeded('Base render exceeded the limit.')));
    $displayJob->failed(new DisplayRenderSizeExceeded('Display render exceeded the limit.'));

    expect(BaseRenderProblem::query()->where('stage', 'base')->sole()->critical)->toBeTrue()
        ->and(BaseRenderProblem::query()->where('stage', 'display')->sole()->critical)->toBeTrue();
});

test('the temporary key works without provisioning or a database key', function (): void {
    Storage::fake('local');
    $content = managedDisplayContent();

    expect(Artisan::all())->not->toHaveKey('display:provision');
    expect(DisplayApiKey::query()->count())->toBe(0);
    $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', [
        'CONTENT_ID' => $content->content_id, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black',
    ])->assertOk();
});

test('only the exact temporary key is accepted', function (): void {
    $this->withHeader('X-API-Key', str_repeat('0', 31))->postJson('/api/display/current')->assertForbidden();
    $this->withHeader('X-API-Key', str_repeat('0', 33))->postJson('/api/display/current')->assertForbidden();
    $this->withHeader('X-API-Key', str_repeat('0', 32))->postJson('/api/display/current')->assertBadRequest();
    expect(DisplayApiKey::query()->count())->toBe(0);
});

test('a failed new base render retains the last successful display variant', function (): void {
    Storage::fake('local');
    Queue::fake([RenderDisplayVariant::class]);
    $content = managedDisplayContent();
    $parameters = ['CONTENT_ID' => $content->content_id, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black'];
    $first = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', $parameters)->assertOk()->json();
    $content->update(['layout' => ['elements' => [['type' => 'invalid']]]]);

    $fallback = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', $parameters)->assertOk()->json();
    $image = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->post('/api/display/image', ['RESPONSE_ID' => $first['response_id']])->assertOk();

    expect(hash('sha256', $image->getContent()))->toBe($first['hash']);
    expect($fallback['response_id'])->toBe($first['response_id']);
    Queue::assertPushedOn('high', RenderDisplayVariant::class);
});

test('display dimensions are checked in content orientation after rotation', function (): void {
    Storage::fake('local');
    $content = managedDisplayContent();
    $content->update([
        'base_width' => 2, 'base_height' => 3,
        'rotation' => 90,
        'layout' => ['elements' => []],
    ]);

    $parameters = ['CONTENT_ID' => $content->content_id, 'WIDTH' => 3, 'HEIGHT' => 2, 'COLORS' => 'black'];
    $metadata = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', $parameters)->assertOk()->json();
    $image = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->post('/api/display/image', ['RESPONSE_ID' => $metadata['response_id']])->assertOk();
    expect($image->getContent())->toStartWith(pack('nnC', 3, 2, 1));

    $parameters['WIDTH'] = 2;
    $parameters['HEIGHT'] = 3;
    $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', $parameters)->assertBadRequest();
});

test('oversized display output is rejected and reported before the base image is rendered', function (): void {
    Storage::fake('local');
    Queue::fake([RenderDisplayVariant::class]);
    Notification::fake();
    $admin = User::factory()->create(['permission_admin' => true]);
    $content = managedDisplayContent();
    $content->update([
        'base_width' => 4000, 'base_height' => 4000,
    ]);
    $colors = implode('|', ['black', ...array_map(fn (int $number): string => 'unknown'.$number, range(1, 26))]);

    $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', [
        'CONTENT_ID' => $content->content_id, 'WIDTH' => 4000, 'HEIGHT' => 4000, 'COLORS' => $colors,
    ])->assertStatus(500);

    expect($content->refresh()->finished_render_path)->toBeNull();
    Notification::assertSentTo($admin, BaseRenderingFailed::class, fn (BaseRenderingFailed $notification): bool => $notification->critical && $notification->stage === 'display');
    Queue::assertPushedOn('high', RenderDisplayVariant::class);
});

test('a waiting request reuses the result published by the generating request', function (): void {
    Storage::fake('local');
    $this->freezeTime();
    Sleep::fake(syncWithCarbon: true);
    $content = managedDisplayContent();
    $key = DisplayVariantCache::requestKey($content->id, 10, 10, ['black'], ['#000000']);
    $lock = Cache::lock('display-variant:'.$key, 3600);
    expect($lock->get())->toBeTrue();
    $first = null;
    Sleep::whenFakingSleep(function () use ($lock, $content, &$first): void {
        $lock->release();
        $first = resolve(DisplayVariantCache::class)->generate($content, 10, 10, ['black'], ['#000000']);
    });

    try {
        $second = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', [
            'CONTENT_ID' => $content->content_id, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black',
        ])->assertOk()->json();

        expect($first)->toBeInstanceOf(DisplayVariant::class);
        expect($second['response_id'])->toBe($first->response_id);
        expect(DisplayVariant::query()->count())->toBe(1);
        Sleep::assertSleptTimes(1);
    } finally {
        $lock->release();
        Sleep::fake(false);
    }
});

test('the 800 by 480 two-plane display receives the expected EPD2 body', function (): void {
    Storage::fake('local');
    $content = managedDisplayContent();
    $content->update([
        'base_width' => 800, 'base_height' => 480,
        'layout' => ['elements' => []],
    ]);

    $metadata = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', [
        'CONTENT_ID' => $content->content_id, 'WIDTH' => 800, 'HEIGHT' => 480, 'COLORS' => 'black|red',
    ])->assertOk()->json();
    $image = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->post('/api/display/image', ['RESPONSE_ID' => $metadata['response_id']])->assertOk();

    expect($metadata['size'])->toBe(96005);
    expect($image->getContent())->toStartWith(pack('nnC', 800, 480, 2));
    expect(strlen($image->getContent()))->toBe(96005);
    expect(hash('sha256', $image->getContent()))->toBe($metadata['hash']);
});

test('scheduled content serves the last base render until a new base render succeeds', function (): void {
    Storage::fake('local');
    $content = managedDisplayContent();
    $red = LogicalColor::factory()->create(['name' => 'red', 'reference_hex' => '#FF0000']);
    DB::table('content_logical_color')->insert(['content_id' => $content->id, 'logical_color_id' => $red->id]);
    $content->update(['rendering_mode' => 'scheduled']);
    $parameters = ['CONTENT_ID' => $content->content_id, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black|red'];
    $first = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', $parameters)->assertOk()->json();
    $layout = $content->layout;
    $layout['elements'][0]['settings']['fill_color'] = $red->id;
    $content->update(['layout' => $layout]);

    $unchanged = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', $parameters)->assertOk()->json();
    expect($unchanged['response_id'])->toBe($first['response_id']);
    resolve(BaseContentRenderer::class)->render($content);
    $updated = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', $parameters)->assertOk()->json();

    expect($updated['response_id'])->not->toBe($first['response_id']);
    expect($updated['response_id'])->toBe($updated['hash']);
    expect($updated['hash'])->not->toBe($first['hash']);
    $oldBody = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/image', ['RESPONSE_ID' => $first['response_id']])->assertOk()->getContent();
    expect(hash('sha256', $oldBody))->toBe($first['hash']);
});

test('invalid authentication is limited without blocking valid keys from the same IP', function (): void {
    Storage::fake('local');
    Log::spy();
    $content = managedDisplayContent();
    $parameters = ['CONTENT_ID' => $content->content_id, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black'];
    for ($attempt = 0; $attempt < 22; $attempt++) {
        $this->withHeader('X-API-Key', 'invalid-key')->postJson('/api/display/current', $parameters)->assertForbidden();
    }

    expect(RateLimiter::attempts('display-auth:ip:'.hash('sha256', '127.0.0.1')))->toBe(20);
    Log::shouldHaveReceived('notice')->once();
    $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', $parameters)->assertOk();
});

test('database keys and their active state are ignored while temporary authentication is enabled', function (): void {
    $content = managedDisplayContent();
    $key = DisplayApiKey::query()->create([
        'name' => 'Existing key', 'encrypted_key' => encrypt('database-key'),
        'key_hash' => hash('sha256', 'database-key'), 'active' => true,
    ]);
    $content->displayApiKeys()->attach($key);
    DisplayApiKey::query()->create([
        'name' => 'Inactive test key', 'encrypted_key' => encrypt('00000000000000000000000000000000'),
        'key_hash' => hash('sha256', '00000000000000000000000000000000'), 'active' => false,
    ]);
    $parameters = ['CONTENT_ID' => $content->content_id, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black'];
    $this->withHeader('X-API-Key', 'database-key')->postJson('/api/display/current', $parameters)->assertForbidden();
    Storage::fake('local');
    $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', $parameters)->assertOk();
});
