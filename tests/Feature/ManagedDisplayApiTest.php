<?php

declare(strict_types=1);

use App\Exceptions\BaseRenderSizeExceeded;
use App\Exceptions\DisplayRenderSizeExceeded;
use App\Jobs\PruneDisplayVariants;
use App\Jobs\RenderDisplayVariant;
use App\Models\BaseRenderProblem;
use App\Models\Content;
use App\Models\DisplayApiKey;
use App\Models\DisplayVariant;
use App\Models\User;
use App\Notifications\BaseRenderingFailed;
use App\Services\Display\DisplayVariantCache;
use App\Services\Rendering\BaseContentRenderer;
use App\Services\Rendering\BaseRenderProblems;
use App\Services\Rendering\Raster\RasterImage;
use App\Services\Rendering\Raster\RasterPainter;
use App\Support\RenderingQueuePolicy;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;

function managedDisplayContent(): Content
{
    return Content::factory()->create([
        'base_width' => 10, 'base_height' => 10,
        'allowed_width_min' => 10, 'allowed_width_max' => 10,
        'allowed_height_min' => 10, 'allowed_height_max' => 10,
        'layout' => ['elements' => [[
            'type' => 'shape', 'width' => 10, 'height' => 10,
            'settings' => ['shape' => 'rectangle', 'fill_color' => 'black', 'stroke_width' => 0],
        ]]],
    ]);
}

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
    $parameters = ['CONTENT_ID' => $content->content_id, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black|red'];
    $first = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', $parameters)->assertOk()->json();
    $layout = $content->layout;
    $layout['elements'][0]['settings']['fill_color'] = 'red';
    $content->update(['layout' => $layout]);

    $second = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', $parameters)->assertOk()->json();

    expect($first['response_id'])->toBe($first['hash'])
        ->and($second['response_id'])->toBe($second['hash'])
        ->and($second['response_id'])->not->toBe($first['response_id']);
    expect($second['hash'])->not->toBe($first['hash']);
    expect(DisplayVariant::query()->count())->toBe(1);
    $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/image', ['RESPONSE_ID' => $first['response_id']])->assertNotFound();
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
    $content->update(['layout' => ['elements' => [['type' => 'weather']]]]);

    $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', [
        'CONTENT_ID' => $content->content_id, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black',
    ])->assertStatus(500);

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

test('QR and barcode elements remain absent from the display output for now', function (): void {
    Storage::fake('local');
    $content = managedDisplayContent();
    $content->update(['layout' => ['elements' => [
        ['type' => 'qr', 'width' => 10, 'height' => 10, 'settings' => ['value' => 'hello']],
        ['type' => 'barcode', 'width' => 10, 'height' => 10, 'settings' => ['format' => 'code128', 'value' => 'hello']],
    ]]]);
    $metadata = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', [
        'CONTENT_ID' => $content->content_id, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black',
    ])->assertOk()->json();

    $image = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->post('/api/display/image', ['RESPONSE_ID' => $metadata['response_id']])->assertOk();
    expect($image->getContent())->toBe(pack('nnC', 10, 10, 1).str_repeat("\0", 13));
});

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

test('display render retry jobs record and rethrow an oversized base render failure', function (): void {
    Storage::fake('local');
    $content = Content::factory()->create(['base_width' => 10, 'base_height' => 10, 'layout' => ['elements' => []]]);
    $image = Mockery::mock(RasterImage::class);
    $image->shouldReceive('png')->once()->andReturn("\x89PNG\r\n\x1a\n".str_repeat('x', 50 * 1024 * 1024 - 7));
    $painter = Mockery::mock(RasterPainter::class);
    $painter->shouldReceive('canvas')->once()->andReturn($image);
    $this->app->instance(RasterPainter::class, $painter);
    $job = new RenderDisplayVariant($content->id, 10, 10, ['black'], ['#000000']);

    expect(fn () => $job->handle(resolve(DisplayVariantCache::class), resolve(BaseRenderProblems::class)))
        ->toThrow(BaseRenderSizeExceeded::class);

    $problem = BaseRenderProblem::query()->sole();
    expect($problem->stage)->toBe('base')
        ->and($problem->critical)->toBeTrue();
});

test('failed display retries record base and display size failures as critical', function (): void {
    $content = managedDisplayContent();
    $baseJob = new RenderDisplayVariant($content->id, 10, 10, ['black'], ['#000000']);
    $displayJob = new RenderDisplayVariant($content->id, 10, 10, ['black'], ['#000000']);

    $baseJob->failed(new BaseRenderSizeExceeded('Base render exceeded the limit.'));
    $displayJob->failed(new DisplayRenderSizeExceeded('Display render exceeded the limit.'));

    expect(BaseRenderProblem::query()->where('stage', 'base')->sole()->critical)->toBeTrue()
        ->and(BaseRenderProblem::query()->where('stage', 'display')->sole()->critical)->toBeTrue();
});

test('the temporary key works without provisioning or a database key', function (): void {
    Storage::fake('local');
    $content = Content::factory()->create([
        'base_width' => 10, 'base_height' => 10,
        'allowed_width_min' => 10, 'allowed_width_max' => 10,
        'allowed_height_min' => 10, 'allowed_height_max' => 10,
    ]);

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
    $content->update(['layout' => ['elements' => [['type' => 'weather']]]]);

    $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', $parameters)->assertStatus(500);
    $image = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->post('/api/display/image', ['RESPONSE_ID' => $first['response_id']])->assertOk();

    expect(hash('sha256', $image->getContent()))->toBe($first['hash']);
    Queue::assertPushedOn('high', RenderDisplayVariant::class);
});

test('display dimensions are checked in content orientation after rotation', function (): void {
    Storage::fake('local');
    $content = managedDisplayContent();
    $content->update([
        'base_width' => 2, 'base_height' => 3,
        'allowed_width_min' => 2, 'allowed_width_max' => 2,
        'allowed_height_min' => 3, 'allowed_height_max' => 3,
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
        'allowed_width_min' => 4000, 'allowed_width_max' => 4000,
        'allowed_height_min' => 4000, 'allowed_height_max' => 4000,
    ]);
    $colors = implode('|', array_map(fn (int $number): string => 'unknown'.$number, range(1, 27)));

    $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', [
        'CONTENT_ID' => $content->content_id, 'WIDTH' => 4000, 'HEIGHT' => 4000, 'COLORS' => $colors,
    ])->assertStatus(500);

    expect($content->refresh()->base_render_path)->toBeNull();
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
        'allowed_width_min' => 800, 'allowed_width_max' => 800,
        'allowed_height_min' => 480, 'allowed_height_max' => 480,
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
    $content->update(['rendering_mode' => 'scheduled']);
    $parameters = ['CONTENT_ID' => $content->content_id, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black|red'];
    $first = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', $parameters)->assertOk()->json();
    $layout = $content->layout;
    $layout['elements'][0]['settings']['fill_color'] = 'red';
    $content->update(['layout' => $layout]);

    $unchanged = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', $parameters)->assertOk()->json();
    expect($unchanged['response_id'])->toBe($first['response_id']);
    resolve(BaseContentRenderer::class)->render($content);
    $updated = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', $parameters)->assertOk()->json();

    expect($updated['response_id'])->not->toBe($first['response_id']);
    expect($updated['response_id'])->toBe($updated['hash']);
    expect($updated['hash'])->not->toBe($first['hash']);
    $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/image', ['RESPONSE_ID' => $first['response_id']])->assertNotFound();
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
