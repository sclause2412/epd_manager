<?php

declare(strict_types=1);

use App\Models\DisplayApiKey;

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

test('display metadata and binary response follow EPD2 format', function (): void {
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

    $etag = $image->headers->get('ETag');
    $this->withHeader('X-API-Key', 'test-display-key')
        ->withHeader('If-None-Match', (string) $etag)
        ->post('/api/display/image', ['RESPONSE_ID' => $body['response_id']])
        ->assertStatus(304);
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
