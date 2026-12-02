<?php

declare(strict_types=1);

return [
    'max_bytes' => (int) env('IMAGE_MAX_BYTES', 10 * 1024 * 1024),
    'max_pixels' => (int) env('IMAGE_MAX_PIXELS', 40_000_000),
];
