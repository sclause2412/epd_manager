<?php

declare(strict_types=1);

test('home / is available', function (): void {
    $response = $this->get('/');

    $response->assertSuccessful();
    $response->assertSee('<html', false);
});
