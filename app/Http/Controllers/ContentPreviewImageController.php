<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Content;
use App\Services\Rendering\PreviewImageStore;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

final class ContentPreviewImageController extends Controller
{
    public function __invoke(Content $content, string $token, PreviewImageStore $previewImages): Response
    {
        Gate::authorize('view', $content);

        $userId = Auth::id();
        abort_unless(is_string($userId), 404);

        $png = $previewImages->get($content->id, $userId, $token);
        abort_unless(is_string($png), 404);

        return response($png, 200, [
            'Cache-Control' => 'private, no-store',
            'Content-Type' => 'image/png',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
