<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Content;
use App\Services\Images\ContentImages;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;
use RuntimeException;

final class ContentUploadedImageController extends Controller
{
    public function __invoke(Content $content, string $asset, ContentImages $images): Response
    {
        Gate::authorize('view', $content);

        try {
            $png = $images->read($content->id, "content-images/{$content->id}/{$asset}.png");
        } catch (RuntimeException $exception) {
            report($exception);
            abort(404);
        }

        return response($png, 200, [
            'Cache-Control' => 'private, no-store',
            'Content-Type' => 'image/png',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
