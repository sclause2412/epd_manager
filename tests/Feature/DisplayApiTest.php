<?php

declare(strict_types=1);

use App\Models\DisplayApiKey;
use App\Services\Epd2\RasterImage;
use App\Services\Epd2\RasterPainter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

function createDisplayApiKey(string $key): void
{
    DisplayApiKey::create([
        'name' => 'Test key',
        'encrypted_key' => encrypt($key),
        'key_hash' => hash('sha256', $key),
        'active' => true,
    ]);
}

test('display metadata requires a valid API key', function (): void {
    createDisplayApiKey('test-display-key');

    $this->postJson('/api/display/current', [
        'CONTENT_ID' => 0,
        'WIDTH' => 10,
        'HEIGHT' => 10,
        'COLORS' => 'black',
    ])->assertForbidden();

    $this->postJson('/api/display/current', [
        'API_KEY' => 'test-display-key',
    ])->assertBadRequest();
});

test('display API keys cast active state and hide their secrets', function (): void {
    $key = DisplayApiKey::create([
        'name' => 'Test key',
        'description' => 'API key for a display',
        'encrypted_key' => encrypt('test-display-key'),
        'key_hash' => hash('sha256', 'test-display-key'),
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
    createDisplayApiKey('test-display-key');

    $metadata = $this->postJson('/api/display/current', [
        'API_KEY' => 'test-display-key',
        'CONTENT_ID' => 1,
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
        'API_KEY' => 'test-display-key',
        'CONTENT_ID' => 1,
        'WIDTH' => 10,
        'HEIGHT' => 10,
        'COLORS' => 'black|red',
    ])->assertOk();

    $body = $metadata->json();
    expect($body['hash'])->toMatch('/^[a-f0-9]{64}$/')
        ->and($body['response_id'])->toMatch('/^[a-f0-9]{64}$/');

    $image = $this->post('/api/display/image', [
        'API_KEY' => 'test-display-key',
        'RESPONSE_ID' => $body['response_id'],
    ]);

    $image->assertOk()
        ->assertHeader('Content-Type', 'application/octet-stream');
    expect($image->getContent())->toBeString()
        ->and(strlen($image->getContent()))->toBe($body['size']);

    Cache::forget('epd2.response.'.$body['response_id']);
    $this->post('/api/display/image', [
        'API_KEY' => 'test-display-key',
        'RESPONSE_ID' => $body['response_id'],
    ])->assertOk();

    $etag = $image->headers->get('ETag');
    $this->withHeader('X-API-Key', 'test-display-key')
        ->withHeader('If-None-Match', (string) $etag)
        ->post('/api/display/image', ['RESPONSE_ID' => $body['response_id']])
        ->assertStatus(304);
});

test('display metadata rejects malformed parameters and color configurations', function (array $parameters): void {
    createDisplayApiKey('test-display-key');

    $this->withHeader('X-API-Key', 'test-display-key')
        ->postJson('/api/display/current', $parameters)
        ->assertBadRequest();
})->with([
    'missing content ID' => [['WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black']],
    'malformed content ID' => [['CONTENT_ID' => '01', 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black']],
    'zero width' => [['CONTENT_ID' => 0, 'WIDTH' => 0, 'HEIGHT' => 10, 'COLORS' => 'black']],
    'missing colors' => [['CONTENT_ID' => 0, 'WIDTH' => 10, 'HEIGHT' => 10]],
    'duplicate colors' => [['CONTENT_ID' => 0, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black|black']],
    'empty color entry' => [['CONTENT_ID' => 0, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'black|']],
    'unsupported color' => [['CONTENT_ID' => 0, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'blue']],
    'unsupported single white plane' => [['CONTENT_ID' => 0, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => 'white']],
    'too many colors' => [['CONTENT_ID' => 0, 'WIDTH' => 10, 'HEIGHT' => 10, 'COLORS' => implode('|', array_fill(0, 256, 'black'))]],
]);

test('display image access requires a valid key and existing response', function (): void {
    createDisplayApiKey('test-display-key');

    $this->postJson('/api/display/image')->assertForbidden();

    $this->withHeader('X-API-Key', 'test-display-key')
        ->postJson('/api/display/image', ['RESPONSE_ID' => 'not-a-response-id'])
        ->assertNotFound();

    $this->withHeader('X-API-Key', 'test-display-key')
        ->postJson('/api/display/image', ['RESPONSE_ID' => str_repeat('a', 64)])
        ->assertNotFound();
});

test('display image rejects invalid mappings, missing files, and corrupt payloads', function (): void {
    Storage::fake('local');
    createDisplayApiKey('test-display-key');

    $invalidId = str_repeat('a', 64);
    Cache::put('epd2.response.'.$invalidId, ['response_id' => $invalidId]);

    $this->withHeader('X-API-Key', 'test-display-key')
        ->postJson('/api/display/image', ['RESPONSE_ID' => $invalidId])
        ->assertNotFound();

    $missingFileId = str_repeat('b', 64);
    Cache::put('epd2.response.'.$missingFileId, [
        'response_id' => $missingFileId,
        'epd_file' => 'missing.epd',
        'width' => 10,
        'height' => 10,
        'colors' => ['black'],
    ]);

    $this->withHeader('X-API-Key', 'test-display-key')
        ->postJson('/api/display/image', ['RESPONSE_ID' => $missingFileId])
        ->assertNotFound();

    $corruptFileId = str_repeat('c', 64);
    Storage::disk('local')->put('epd2/corrupt.epd', 'not-an-EPD2-payload');
    Cache::put('epd2.response.'.$corruptFileId, [
        'response_id' => $corruptFileId,
        'epd_file' => 'corrupt.epd',
        'width' => 10,
        'height' => 10,
        'colors' => ['black'],
    ]);

    $this->withHeader('X-API-Key', 'test-display-key')
        ->postJson('/api/display/image', ['RESPONSE_ID' => $corruptFileId])
        ->assertStatus(500);
});

test('display metadata reports runtime failures from cache persistence', function (): void {
    Storage::fake('local');
    createDisplayApiKey('test-display-key');
    Cache::shouldReceive('forever')->once()->andThrow(new RuntimeException('Cache store unavailable.'));

    $this->withHeader('X-API-Key', 'test-display-key')
        ->postJson('/api/display/current', [
            'CONTENT_ID' => 0,
            'WIDTH' => 10,
            'HEIGHT' => 10,
            'COLORS' => 'black',
        ])
        ->assertStatus(500);
});

test('display metadata reports a failed response mapping write and removes its temporary file', function (): void {
    Storage::fake('local');
    createDisplayApiKey('test-display-key');

    $responseId = hash('sha256', 'content_id=0|width=10|height=10|colors=black');
    $mappingPath = Storage::disk('local')->path('epd2/responses/'.$responseId.'.json');
    mkdir($mappingPath, 0777, true);
    file_put_contents($mappingPath.'/keep', 'directory');
    set_error_handler(static fn (int $severity, string $message): bool => str_contains($message, 'rename('));

    try {
        $response = $this->withHeader('X-API-Key', 'test-display-key')
            ->postJson('/api/display/current', [
                'CONTENT_ID' => 0,
                'WIDTH' => 10,
                'HEIGHT' => 10,
                'COLORS' => 'black',
            ]);
    } finally {
        restore_error_handler();
    }

    $response->assertStatus(500);
    expect(array_filter(
        Storage::disk('local')->allFiles('epd2'),
        static fn (string $path): bool => str_contains($path, '.tmp.'),
    ))->toBe([]);
});

test('display metadata cleans up temporary PNGs when EPD conversion fails', function (): void {
    Storage::fake('local');
    createDisplayApiKey('test-display-key');

    $painter = Mockery::mock(RasterPainter::class);
    $canvas = Mockery::mock(RasterImage::class);
    $textImage = Mockery::mock(RasterImage::class);
    $wrongSizeImage = Mockery::mock(RasterImage::class);
    $painter->shouldReceive('canvas')->once()->andReturn($canvas);
    $painter->shouldReceive('bitmapText')->twice()->andReturn($textImage);
    $painter->shouldReceive('readPng')->once()->andReturn($wrongSizeImage);
    $textImage->shouldReceive('width')->andReturn(1);
    $textImage->shouldReceive('height')->andReturn(1);
    $textImage->shouldReceive('resizeNearest')->twice();
    $canvas->shouldReceive('width')->andReturn(10);
    $canvas->shouldReceive('height')->andReturn(10);
    $canvas->shouldReceive('insert')->twice();
    $canvas->shouldReceive('png')->once()->andReturn('invalid PNG');
    $wrongSizeImage->shouldReceive('width')->once()->andReturn(10);
    $wrongSizeImage->shouldReceive('height')->once()->andReturn(1);
    app()->instance(RasterPainter::class, $painter);

    $this->withHeader('X-API-Key', 'test-display-key')
        ->postJson('/api/display/current', [
            'CONTENT_ID' => 0,
            'WIDTH' => 10,
            'HEIGHT' => 10,
            'COLORS' => 'black',
        ])
        ->assertStatus(500);

    expect(Storage::disk('local')->allFiles('epd2'))->toBe([]);
});

test('display image reports unreadable EPD files', function (): void {
    Storage::fake('local');
    createDisplayApiKey('test-display-key');

    $responseId = str_repeat('d', 64);
    $epdPath = Storage::disk('local')->path('epd2/unreadable.epd');
    Storage::disk('local')->put('epd2/unreadable.epd', pack('nnC', 10, 10, 1).str_repeat("\0", 13));
    chmod($epdPath, 0000);
    Cache::put('epd2.response.'.$responseId, [
        'response_id' => $responseId,
        'epd_file' => 'unreadable.epd',
        'width' => 10,
        'height' => 10,
        'colors' => ['black'],
    ]);
    set_error_handler(static fn (int $severity, string $message): bool => str_contains($message, 'file_get_contents('));

    try {
        $response = $this->withHeader('X-API-Key', 'test-display-key')
            ->postJson('/api/display/image', ['RESPONSE_ID' => $responseId]);
    } finally {
        restore_error_handler();
        chmod($epdPath, 0644);
    }

    $response->assertStatus(500);
});

test('unknown content and unsupported geometry are rejected', function (): void {
    createDisplayApiKey('test-display-key');

    $this->withHeader('X-API-Key', 'test-display-key')
        ->postJson('/api/display/current', [
            'CONTENT_ID' => 99,
            'WIDTH' => 10,
            'HEIGHT' => 10,
            'COLORS' => 'black',
        ])
        ->assertNotFound();

    $this->withHeader('X-API-Key', 'test-display-key')
        ->postJson('/api/display/current', [
            'CONTENT_ID' => 0,
            'WIDTH' => 4001,
            'HEIGHT' => 4001,
            'COLORS' => 'black',
        ])
        ->assertBadRequest();
});
