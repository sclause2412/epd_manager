<?php

declare(strict_types=1);

use App\Exceptions\BaseRenderSizeExceeded;
use App\Http\Controllers\Api\DisplayController;
use App\Jobs\RenderDisplayVariant;
use App\Models\BaseRenderProblem;
use App\Models\Content;
use App\Models\DisplayApiKey;
use App\Models\DisplayVariant;
use App\Models\LogicalColor;
use App\Services\Epd2\DisplayRasterEncoder;
use App\Services\Rendering\BaseContentRenderer;
use App\Services\Rendering\Raster\RasterPainter;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

function createDisplayApiKey(string $key): DisplayApiKey
{
    return DisplayApiKey::create([
        'name' => 'Test key',
        'encrypted_key' => encrypt($key),
        'key_hash' => hash('sha256', $key),
        'active' => true,
    ]);
}

function displayApiContent(): Content
{
    LogicalColor::query()->firstOrCreate(['name' => 'white'], ['reference_hex' => '#FFFFFF']);
    $black = LogicalColor::query()->firstOrCreate(['name' => 'black'], ['reference_hex' => '#000000']);
    $content = Content::factory()->create([
        'base_width' => 10, 'base_height' => 10,
        'layout' => ['elements' => []],
    ]);
    DB::table('content_logical_color')->insert(['content_id' => $content->id, 'logical_color_id' => $black->id]);

    return $content;
}

test('display output includes unfinished element placeholders', function (): void {
    Storage::fake('local');
    $content = displayApiContent();
    $content->update([
        'base_width' => 160, 'base_height' => 60,
        'layout' => ['elements' => [['type' => 'calendar', 'width' => 160, 'height' => 60]]],
    ]);
    $snapshot = resolve(BaseContentRenderer::class)->previewSnapshot($content);
    $expected = resolve(DisplayRasterEncoder::class)->encodeIndexed($snapshot->png, $snapshot->palette, ['black'], 0, 1);
    $metadata = $this->postJson('/api/display/current', [
        'API_KEY' => '00000000000000000000000000000000',
        'CONTENT_ID' => $content->content_id, 'WIDTH' => 160, 'HEIGHT' => 60, 'COLORS' => 'black',
    ])->assertOk()->json();
    $response = $this->post('/api/display/image', [
        'API_KEY' => '00000000000000000000000000000000', 'RESPONSE_ID' => $metadata['response_id'],
    ])->assertOk();

    expect($response->getContent())->toBe($expected);
});

test('display POST requests do not require a CSRF token but web routes remain protected', function (): void {
    $csrf = Mockery::mock(PreventRequestForgery::class, [$this->app, $this->app['encrypter']])
        ->makePartial()
        ->shouldAllowMockingProtectedMethods();
    $csrf->shouldReceive('runningUnitTests')->andReturnFalse();
    $this->app->instance(PreventRequestForgery::class, $csrf);
    Route::post('/csrf-test', fn () => response()->noContent())->middleware('web');

    Storage::fake('local');
    $content = displayApiContent();

    $metadata = $this->post('/api/display/current', [
        'API_KEY' => '00000000000000000000000000000000',
        'CONTENT_ID' => $content->content_id,
        'WIDTH' => 10,
        'HEIGHT' => 10,
        'COLORS' => 'black',
    ])->assertOk()->json();
    $this->post('/api/display/image', [
        'API_KEY' => '00000000000000000000000000000000',
        'RESPONSE_ID' => $metadata['response_id'],
    ])->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
    $this->postJson('/api/display/current')->assertForbidden();
    $this->postJson('/api/display/image')->assertForbidden();
    $this->post('/csrf-test')->assertStatus(419);
});

test('display metadata requires a valid API key', function (): void {
    createDisplayApiKey('database-key');

    $this->postJson('/api/display/current', [
        'CONTENT_ID' => 0,
        'WIDTH' => 10,
        'HEIGHT' => 10,
        'COLORS' => 'black',
    ])->assertForbidden();

    $this->postJson('/api/display/current', [
        'API_KEY' => '00000000000000000000000000000000',
    ])->assertBadRequest();

    $this->postJson('/api/display/current', [
        'API_KEY' => 'database-key',
    ])->assertForbidden();
});

test('display API keys cast active state and hide their secrets', function (): void {
    $key = DisplayApiKey::create([
        'name' => 'Test key',
        'description' => 'API key for a display',
        'encrypted_key' => encrypt('00000000000000000000000000000000'),
        'key_hash' => hash('sha256', '00000000000000000000000000000000'),
        'active' => 1,
    ]);
    $key->last_successful_use_at = now();
    $key->save();
    $key->refresh();

    expect($key->active)->toBeTrue();
    expect($key->last_successful_use_at)->toBeInstanceOf(DateTimeInterface::class);
    expect($key->toArray())->not->toHaveKeys(['encrypted_key', 'key_hash']);
});

test('display metadata and binary response follow EPD2 format', function (): void {
    Storage::fake('local');
    $content = displayApiContent();

    $metadata = $this->postJson('/api/display/current', [
        'API_KEY' => '00000000000000000000000000000000',
        'CONTENT_ID' => $content->content_id,
        'WIDTH' => 10,
        'HEIGHT' => 10,
        'COLORS' => 'black|red',
    ]);

    $metadata->assertOk()
        ->assertJsonPath('width', 10)
        ->assertJsonPath('height', 10)
        ->assertJsonPath('format', 'EPD2')
        ->assertJsonPath('size', 18 + 13);

    $this->postJson('/api/display/current', [
        'API_KEY' => '00000000000000000000000000000000',
        'CONTENT_ID' => $content->content_id,
        'WIDTH' => 10,
        'HEIGHT' => 10,
        'COLORS' => 'black|red',
    ])->assertOk();

    $body = $metadata->json();
    expect($body['hash'])->toMatch('/^[a-f0-9]{64}$/')
        ->and($body['response_id'])->toMatch('/^[a-f0-9]{64}$/');

    $image = $this->post('/api/display/image', [
        'API_KEY' => '00000000000000000000000000000000',
        'RESPONSE_ID' => $body['response_id'],
    ]);

    $image->assertOk()
        ->assertHeader('Content-Type', 'application/octet-stream');
    expect($image->getContent())->toBeString()
        ->and(strlen($image->getContent()))->toBe($body['size']);

    Cache::forget('epd2.response.'.$body['response_id']);
    $this->post('/api/display/image', [
        'API_KEY' => '00000000000000000000000000000000',
        'RESPONSE_ID' => $body['response_id'],
    ])->assertOk();

    $etag = $image->headers->get('ETag');
    $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->withHeader('If-None-Match', (string) $etag)
        ->post('/api/display/image', ['RESPONSE_ID' => $body['response_id']])
        ->assertStatus(304);
});

test('display metadata supports EPD2 V1 by default and explicitly selects V2', function (): void {
    Storage::fake('local');
    $content = displayApiContent();
    $parameters = [
        'API_KEY' => '00000000000000000000000000000000',
        'CONTENT_ID' => $content->content_id,
        'WIDTH' => 10,
        'HEIGHT' => 10,
        'COLORS' => 'black|red',
    ];

    $v1 = $this->postJson('/api/display/current', $parameters)->assertOk()->json();
    $v2 = $this->postJson('/api/display/current', [...$parameters, 'VERSION' => 2])->assertOk()->json();

    expect($v1['version'])->toBe(1)
        ->and($v1['size'])->toBe(31)
        ->and($v2['version'])->toBe(2)
        ->and($v2['response_id'])->not->toBe($v1['response_id'])
        ->and(substr($v2['hash'], 0, 1))->toMatch('/^[a-f0-9]$/');

    $image = $this->post('/api/display/image', [
        'API_KEY' => '00000000000000000000000000000000',
        'RESPONSE_ID' => $v2['response_id'],
    ])->assertOk();

    expect($image->getContent())->toStartWith("EPD2\x02\x00\x0A\x00\x0A\x02");
    expect(strlen($image->getContent()))->toBe($v2['size']);
});

test('display controller actions work independently of their route paths', function (): void {
    Storage::fake('local');
    Route::getRoutes()->getByName('api.display.image')->name('.original');
    Route::match(['GET', 'POST'], '/test-metadata', [DisplayController::class, 'index']);
    Route::match(['GET', 'POST'], '/test-binary', [DisplayController::class, 'show'])->name('api.display.image');
    Route::getRoutes()->refreshNameLookups();
    $content = displayApiContent();

    $metadata = $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->getJson('/test-metadata?'.http_build_query([
            'CONTENT_ID' => $content->content_id, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black',
        ]))->assertOk()->json();
    expect($metadata['url'])->toBe('/test-binary');
    $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->get('/test-binary?'.http_build_query(['RESPONSE_ID' => $metadata['response_id']]))
        ->assertOk()->assertHeader('Content-Type', 'application/octet-stream');
});

test('display metadata rejects malformed parameters and color configurations', function (array $parameters): void {
    $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->postJson('/api/display/current', $parameters)
        ->assertBadRequest();
})->with([
    'missing content ID' => [['WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black']],
    'malformed content ID' => [['CONTENT_ID' => '01', 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black']],
    'zero width' => [['CONTENT_ID' => 0, 'WIDTH' => 0, 'HEIGHT' => 10, 'COLORS' => 'black']],
    'missing colors' => [['CONTENT_ID' => 0, 'WIDTH' => 10, 'HEIGHT' => 10]],
    'duplicate colors' => [['CONTENT_ID' => 0, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black|black']],
    'empty color entry' => [['CONTENT_ID' => 0, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black|']],
    'too many colors' => [['CONTENT_ID' => 0, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => implode('|', array_fill(0, 256, 'black'))]],
    'unsupported version' => [['CONTENT_ID' => 0, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black', 'VERSION' => 3]],
    'empty version' => [['CONTENT_ID' => 0, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black', 'VERSION' => '']],
]);

test('display image access requires a valid key and existing response', function (): void {
    $this->postJson('/api/display/image')->assertForbidden();

    $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->postJson('/api/display/image', ['RESPONSE_ID' => 'not-a-response-id'])
        ->assertNotFound();

    $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->postJson('/api/display/image', ['RESPONSE_ID' => str_repeat('a', 64)])
        ->assertNotFound();
});

test('display image rejects invalid mappings, missing files, and corrupt payloads', function (): void {
    Storage::fake('local');
    $content = displayApiContent();

    $invalidId = str_repeat('a', 64);
    Cache::put('epd2.response.'.$invalidId, ['response_id' => $invalidId]);

    $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->postJson('/api/display/image', ['RESPONSE_ID' => $invalidId])
        ->assertNotFound();

    $metadata = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', [
        'CONTENT_ID' => $content->content_id, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black',
    ])->assertOk()->json();
    $variant = DisplayVariant::query()->where('response_id', $metadata['response_id'])->sole();
    Storage::disk('local')->delete($variant->path);
    $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->postJson('/api/display/image', ['RESPONSE_ID' => $metadata['response_id']])
        ->assertStatus(500);

    Storage::disk('local')->put($variant->path, 'not-an-EPD2-payload');
    $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->postJson('/api/display/image', ['RESPONSE_ID' => $metadata['response_id']])
        ->assertStatus(500);
});

test('display metadata reports runtime failures from cache persistence', function (): void {
    Storage::fake('local');
    Queue::fake([RenderDisplayVariant::class]);
    $content = displayApiContent();
    Cache::shouldReceive('lock')->once()->andThrow(new RuntimeException('Cache store unavailable.'));

    $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->postJson('/api/display/current', [
            'CONTENT_ID' => $content->content_id,
            'WIDTH' => 10,
            'HEIGHT' => 10,
            'COLORS' => 'black',
        ])
        ->assertStatus(500);
    Queue::assertPushedOn('high', RenderDisplayVariant::class);
});

test('display metadata returns bad request if dimensions become incompatible during generation', function (): void {
    Storage::fake('local');
    Queue::fake([RenderDisplayVariant::class]);
    $content = displayApiContent();
    Content::retrieved(function (Content $retrieved) use ($content): void {
        if ($retrieved->id === $content->id) {
            Content::query()->whereKey($content->id)->update(['base_width' => 9]);
        }
    });

    $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->postJson('/api/display/current', [
            'CONTENT_ID' => $content->content_id,
            'WIDTH' => 10,
            'HEIGHT' => 10,
            'COLORS' => 'black',
        ])
        ->assertBadRequest();
    Queue::assertNothingPushed();
});

test('display metadata records and queues a base image size failure', function (): void {
    Storage::fake('local');
    Queue::fake([RenderDisplayVariant::class]);
    $content = displayApiContent();
    $blackId = LogicalColor::query()->where('name', 'black')->value('id');
    $content->update(['layout' => ['elements' => [[
        'type' => 'shape', 'width' => 10, 'height' => 10,
        'settings' => ['fill_color' => $blackId, 'stroke_width' => 0],
    ]]]]);
    $painter = Mockery::mock(RasterPainter::class);
    $painter->shouldReceive('canvas')->once()->andThrow(new BaseRenderSizeExceeded('The finished rendering exceeds the 50 MB limit.'));
    $this->app->instance(RasterPainter::class, $painter);

    $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->postJson('/api/display/current', [
            'CONTENT_ID' => $content->content_id,
            'WIDTH' => 10,
            'HEIGHT' => 10,
            'COLORS' => 'black',
        ])
        ->assertNotFound();

    expect(BaseRenderProblem::query()->where('stage', 'base')->sole()->critical)->toBeTrue();
    Queue::assertPushedOn('high', RenderDisplayVariant::class);
});

test('display metadata reports a failed variant write and publishes no response', function (): void {
    Storage::fake('local');
    Queue::fake([RenderDisplayVariant::class]);
    $content = displayApiContent();
    $disk = Storage::disk('local');
    $mock = Mockery::mock($disk)->makePartial();
    $mock->shouldReceive('put')->withArgs(fn (string $path): bool => str_starts_with($path, 'display-variants/'))->once()->andReturnFalse();
    Storage::shouldReceive('disk')->andReturn($mock);

    $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->postJson('/api/display/current', [
            'CONTENT_ID' => $content->content_id,
            'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black',
        ])->assertStatus(500);

    expect(DisplayVariant::query()->count())->toBe(0);
    Queue::assertPushedOn('high', RenderDisplayVariant::class);
});

test('display metadata publishes no variant when rendering fails', function (): void {
    Storage::fake('local');
    Queue::fake([RenderDisplayVariant::class]);
    $content = displayApiContent();
    $content->update(['layout' => ['elements' => [['type' => 'invalid']]]]);

    $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->postJson('/api/display/current', [
            'CONTENT_ID' => $content->content_id,
            'WIDTH' => 10,
            'HEIGHT' => 10,
            'COLORS' => 'black',
        ])
        ->assertNotFound();

    expect(Storage::disk('local')->allFiles('display-variants'))->toBe([]);
    Queue::assertPushedOn('high', RenderDisplayVariant::class);
});

test('display image reports unreadable EPD files', function (): void {
    Storage::fake('local');
    $content = displayApiContent();
    $metadata = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', [
        'CONTENT_ID' => $content->content_id, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black',
    ])->assertOk()->json();
    $variant = DisplayVariant::query()->where('response_id', $metadata['response_id'])->sole();
    $epdPath = Storage::disk('local')->path($variant->path);
    chmod($epdPath, 0000);
    set_error_handler(static fn (int $severity, string $message): bool => str_contains($message, 'file_get_contents('));

    try {
        $response = $this->withHeader('X-API-Key', '00000000000000000000000000000000')
            ->postJson('/api/display/image', ['RESPONSE_ID' => $metadata['response_id']]);
    } finally {
        restore_error_handler();
        chmod($epdPath, 0644);
    }

    $response->assertStatus(500);
});

test('display metadata returns not found if content becomes inactive during generation', function (): void {
    Storage::fake('local');
    $content = displayApiContent();
    DisplayVariant::created(function (DisplayVariant $variant) use ($content): void {
        Content::query()->whereKey($content->id)->update(['active' => false]);
    });

    $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->postJson('/api/display/current', [
            'CONTENT_ID' => $content->content_id,
            'WIDTH' => 10,
            'HEIGHT' => 10,
            'COLORS' => 'black',
        ])
        ->assertNotFound();
});

test('display image returns not found if its content is deleted after lookup', function (): void {
    Storage::fake('local');
    $content = displayApiContent();
    $metadata = $this->withHeader('X-API-Key', '00000000000000000000000000000000')->postJson('/api/display/current', [
        'CONTENT_ID' => $content->content_id,
        'WIDTH' => 10,
        'HEIGHT' => 10,
        'COLORS' => 'black',
    ])->assertOk()->json();
    DisplayVariant::retrieved(function (DisplayVariant $variant) use ($content, $metadata): void {
        if ($variant->response_id === $metadata['response_id']) {
            $content->delete();
        }
    });

    $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->postJson('/api/display/image', ['RESPONSE_ID' => $metadata['response_id']])
        ->assertNotFound();
});

test('unknown content and unsupported geometry are rejected', function (): void {
    $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->postJson('/api/display/current', [
            'CONTENT_ID' => 99,
            'WIDTH' => 10,
            'HEIGHT' => 10,
            'COLORS' => 'black',
        ])
        ->assertNotFound();

    $this->withHeader('X-API-Key', '00000000000000000000000000000000')
        ->postJson('/api/display/current', [
            'CONTENT_ID' => 0,
            'WIDTH' => 4001,
            'HEIGHT' => 4001,
            'COLORS' => 'black',
        ])
        ->assertBadRequest();
});
