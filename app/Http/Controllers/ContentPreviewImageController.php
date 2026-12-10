<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Content;
use App\Services\Rendering\PreviewImageStore;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

final class ContentPreviewImageController extends Controller
{
    public function __invoke(Content $content, string $token, PreviewImageStore $previewImages): Response
    {
        Gate::authorize('view', $content);

        $userId = Auth::id();
        abort_unless(is_string($userId), 404);

        $png = $token === 'overview'
            ? Storage::disk()->get($content->overviewPreviewPath())
            : $previewImages->get($content->id, $userId, $token);
        abort_unless(is_string($png), 404);

        return response($png, 200, [
            'Cache-Control' => 'private, no-store',
            'Content-Type' => 'image/png',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
