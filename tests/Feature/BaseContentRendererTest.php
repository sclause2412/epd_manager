<?php

declare(strict_types=1);

use App\Exceptions\BaseRenderSizeExceeded;
use App\Jobs\RenderBaseContent;
use App\Jobs\RepeatBaseRenderNotifications;
use App\Models\BaseRenderProblem;
use App\Models\Content;
use App\Models\User;
use App\Notifications\BaseRenderingFailed;
use App\Services\Images\ContentImages;
use App\Services\Rendering\BaseContentRenderer;
use App\Services\Rendering\BaseRenderProblems;
use App\Services\Rendering\PreviewImageStore;
use App\Services\Rendering\Raster\InterventionRasterPainter;
use App\Services\Rendering\Raster\RasterImage;
use App\Services\Rendering\Raster\RasterPainter;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Intervention\Image\Interfaces\ImageManagerInterface;
use Livewire\Livewire;

test('a base render is stored at logical dimensions and is reused when unchanged', function (): void {
    Storage::fake('local');
    $content = Content::factory()->create(['base_width' => 80, 'base_height' => 60, 'rotation' => 90, 'layout' => ['elements' => []]]);
    $renderer = resolve(BaseContentRenderer::class);

    $rendered = $renderer->render($content);
    $path = $rendered->base_render_path;
    $hash = $rendered->base_render_hash;
    $image = resolve(ImageManagerInterface::class)->decodeBinary(Storage::disk('local')->get($path));
    $again = $renderer->render($content);

    expect($image->width())->toBe(80)
        ->and($image->height())->toBe(60)
        ->and($hash)->toHaveLength(64)
        ->and($again->base_render_path)->toBe($path)
        ->and($again->base_render_hash)->toBe($hash);
});

test('a QR-only change alters the shared content hash without drawing the code on the base image', function (): void {
    Storage::fake('local');
    $content = Content::factory()->create([
        'base_width' => 80, 'base_height' => 60,
        'layout' => ['elements' => [['type' => 'qr', 'width' => 60, 'height' => 60, 'settings' => ['value' => 'first']]]],
    ]);
    $renderer = resolve(BaseContentRenderer::class);
    $first = $renderer->render($content);
    $firstHash = $first->base_render_hash;
    $firstImage = Storage::disk('local')->get($first->base_render_path);
    $content->update(['layout' => ['elements' => [['type' => 'qr', 'width' => 60, 'height' => 60, 'settings' => ['value' => 'second']]]]]);

    $second = $renderer->render($content);

    expect($second->base_render_hash)->not->toBe($firstHash)
        ->and(Storage::disk('local')->get($second->base_render_path))->toBe($firstImage);

    $layers = json_decode(Storage::disk('local')->get($second->base_render_path.'.layers.json'), true, 512, JSON_THROW_ON_ERROR);
    expect(array_filter($layers, static fn (array $layer): bool => ($layer['type'] ?? null) === 'qr'))->not->toBe([]);
});

test('a barcode-only change alters the shared content hash', function (): void {
    Storage::fake('local');
    $content = Content::factory()->create([
        'base_width' => 80, 'base_height' => 60,
        'layout' => ['elements' => [['type' => 'barcode', 'settings' => ['format' => 'code128', 'value' => 'first']]]],
    ]);
    $renderer = resolve(BaseContentRenderer::class);
    $firstHash = $renderer->render($content)->base_render_hash;
    $content->update([
        'layout' => ['elements' => [[
            'type' => 'barcode',
            'settings' => ['format' => 'code128', 'value' => 'second'],
        ]]],
    ]);

    $second = $renderer->render($content);

    expect($second->base_render_hash)->not->toBe($firstHash);
});

test('unchanged static content is not rendered again', function (): void {
    Storage::fake('local');
    $delegate = resolve(InterventionRasterPainter::class);
    $painter = Mockery::mock(RasterPainter::class);
    $painter->shouldReceive('canvas')->once()->andReturnUsing($delegate->canvas(...));
    $painter->shouldReceive('readBinary')->once()->andReturnUsing($delegate->readBinary(...));
    $this->app->instance(RasterPainter::class, $painter);
    $content = Content::factory()->create(['base_width' => 80, 'base_height' => 60]);
    $renderer = resolve(BaseContentRenderer::class);

    $first = $renderer->render($content);
    $second = $renderer->render($content);

    expect($second->base_render_hash)->toBe($first->base_render_hash);
});

test('base image computation does not hold a content transaction or overwrite concurrent metadata edits', function (): void {
    Storage::fake('local');
    $content = Content::factory()->create(['base_width' => 20, 'base_height' => 20]);
    $level = DB::transactionLevel();
    $delegate = resolve(InterventionRasterPainter::class);
    $painter = Mockery::mock(RasterPainter::class);
    $painter->shouldReceive('canvas')->once()->andReturnUsing(function (int $width, int $height, bool $transparent) use ($content, $level, $delegate): RasterImage {
        expect(DB::transactionLevel())->toBe($level);
        Content::query()->findOrFail($content->id)->update(['name' => 'Edited while rendering']);

        return $delegate->canvas($width, $height, $transparent);
    });
    $painter->shouldReceive('readBinary')->andReturnUsing($delegate->readBinary(...));
    $this->app->instance(RasterPainter::class, $painter);

    $rendered = resolve(BaseContentRenderer::class)->render($content);

    expect($rendered->name)->toBe('Edited while rendering')
        ->and($content->refresh()->base_render_hash)->toBe($rendered->base_render_hash);
});

test('base renders discard results when render inputs change during computation', function (): void {
    Storage::fake('local');
    $content = Content::factory()->create(['base_width' => 20, 'base_height' => 20]);
    $previous = resolve(BaseContentRenderer::class)->render($content);
    $oldPath = $previous->base_render_path;
    $oldHash = $previous->base_render_hash;
    $content->update(['base_width' => 21]);
    $delegate = resolve(InterventionRasterPainter::class);
    $painter = Mockery::mock(RasterPainter::class);
    $painter->shouldReceive('canvas')->once()->andReturnUsing(function (int $width, int $height, bool $transparent) use ($content, $delegate): RasterImage {
        Content::query()->findOrFail($content->id)->update(['base_width' => 22]);

        return $delegate->canvas($width, $height, $transparent);
    });
    $painter->shouldReceive('readBinary')->andReturnUsing($delegate->readBinary(...));
    $this->app->instance(RasterPainter::class, $painter);

    expect(fn () => resolve(BaseContentRenderer::class)->render($content))
        ->toThrow(RuntimeException::class, 'The content changed while its base rendering was being generated.');
    expect($content->refresh()->base_width)->toBe(22)
        ->and($content->base_render_path)->toBe($oldPath)
        ->and($content->base_render_hash)->toBe($oldHash);
    Storage::disk()->assertExists([$oldPath, $oldPath.'.layers.json']);
});

test('display snapshots retain frozen inputs and only publish a still-current base', function (string $change): void {
    Storage::fake('local');
    $content = Content::factory()->create(['base_width' => 20, 'base_height' => 20, 'dithering' => 'ordered']);
    $previous = resolve(BaseContentRenderer::class)->render($content);
    $oldPath = $previous->base_render_path;
    $content->update(['base_width' => 21]);
    $delegate = resolve(InterventionRasterPainter::class);
    $painter = Mockery::mock(RasterPainter::class);
    $painter->shouldReceive('canvas')->once()->andReturnUsing(function (int $width, int $height, bool $transparent) use ($content, $delegate, $change): RasterImage {
        Content::query()->findOrFail($content->id)->update($change === 'dimensions' ? ['base_width' => 22] : ['dithering' => 'none']);

        return $delegate->canvas($width, $height, $transparent);
    });
    $painter->shouldReceive('readBinary')->andReturnUsing($delegate->readBinary(...));
    $this->app->instance(RasterPainter::class, $painter);

    $snapshot = resolve(BaseContentRenderer::class)->displaySnapshot($content);

    expect($snapshot->content->base_width)->toBe(21)
        ->and($snapshot->content->dithering)->toBe('ordered')
        ->and($delegate->readBinary($snapshot->png)->width())->toBe(21);
    $content->refresh();
    if ($change === 'dimensions') {
        expect($content->base_width)->toBe(22)
            ->and($content->base_render_path)->toBe($oldPath);
    } else {
        expect($content->dithering)->toBe('none')
            ->and($content->base_render_path)->not->toBe($oldPath);
    }
})->with(['dimensions', 'dithering']);

test('changed render inputs reuse the existing image when the rendered pixels are unchanged', function (): void {
    Storage::fake('local');
    $image = Mockery::mock(RasterImage::class);
    $image->shouldReceive('png')->andReturn("\x89PNG\r\n\x1a\nsame-png");
    $image->shouldReceive('width')->andReturn(1);
    $image->shouldReceive('height')->andReturn(1);
    $image->shouldReceive('rgb')->andReturn(0);
    $image->shouldReceive('insert');
    $painter = Mockery::mock(RasterPainter::class);
    $painter->shouldReceive('canvas')->andReturn($image);
    $painter->shouldReceive('shape');
    $painter->shouldReceive('readBinary')->andReturn($image);
    $this->app->instance(RasterPainter::class, $painter);
    $content = Content::factory()->create([
        'base_width' => 1,
        'base_height' => 1,
        'layout' => ['elements' => [[
            'type' => 'shape', 'width' => 1, 'height' => 1,
            'settings' => ['fill_color' => 'black', 'stroke_width' => 0],
        ]]],
    ]);
    $renderer = resolve(BaseContentRenderer::class);
    $first = $renderer->render($content);
    $content->update([
        'layout' => ['elements' => [[
            'type' => 'shape', 'width' => 1, 'height' => 1,
            'settings' => ['fill_color' => 'red', 'stroke_width' => 0],
        ]]],
    ]);

    $second = $renderer->render($content);

    expect($second->base_render_path)->toBe($first->base_render_path)
        ->and($second->base_render_hash)->toBe($first->base_render_hash)
        ->and($second->base_render_input_hash)->not->toBe($first->base_render_input_hash);
});

test('empty QR and barcode elements do not change the base content hash', function (): void {
    Storage::fake('local');
    $emptyContent = Content::factory()->create(['base_width' => 20, 'base_height' => 20, 'layout' => ['elements' => []]]);
    $emptyCodeContent = Content::factory()->create([
        'base_width' => 20,
        'base_height' => 20,
        'layout' => ['elements' => [
            ['type' => 'qr', 'settings' => ['value' => '']],
            ['type' => 'barcode', 'settings' => ['value' => '']],
        ]],
    ]);
    $renderer = resolve(BaseContentRenderer::class);

    $emptyHash = $renderer->render($emptyContent)->base_render_hash;
    $emptyCodeHash = $renderer->render($emptyCodeContent)->base_render_hash;

    expect($emptyCodeHash)->toBe($emptyHash);
});

test('an unpublished base render file is removed if saving its path fails', function (): void {
    Storage::fake('local');
    $content = Content::factory()->create(['base_width' => 20, 'base_height' => 20]);
    Content::saving(function (Content $candidate): void {
        throw_if($candidate->isDirty('base_render_path'), RuntimeException::class, 'Base render metadata could not be saved.');
    });

    expect(fn () => resolve(BaseContentRenderer::class)->render($content))
        ->toThrow(RuntimeException::class, 'Base render metadata could not be saved.');

    expect(Storage::disk('local')->allFiles('base-renders'))->toBe([])
        ->and($content->refresh()->base_render_path)->toBeNull();
});

test('changing normal foreground layers changes the shared hash even when base pixels stay identical', function (): void {
    Storage::fake('local');
    $shape = ['type' => 'shape', 'width' => 140, 'height' => 40, 'settings' => ['fill_color' => 'red', 'stroke_width' => 0]];
    $barcode = ['type' => 'barcode', 'width' => 140, 'height' => 40, 'settings' => ['value' => 'A']];
    $content = Content::factory()->create([
        'base_width' => 140, 'base_height' => 40,
        'layout' => ['elements' => [$shape, $barcode, $shape]],
    ]);
    $renderer = resolve(BaseContentRenderer::class);
    $first = $renderer->render($content);
    $hash = $first->base_render_hash;
    $png = Storage::disk()->get($first->base_render_path);
    $content->update(['layout' => ['elements' => [$shape, $barcode]]]);

    $second = $renderer->render($content);

    expect(Storage::disk()->get($second->base_render_path))->toBe($png)
        ->and($second->base_render_hash)->not->toBe($hash);
});

test('missing display layers are rebuilt alongside an existing base render', function (): void {
    Storage::fake('local');
    $content = Content::factory()->create(['base_width' => 20, 'base_height' => 20]);
    $renderer = resolve(BaseContentRenderer::class);
    $first = $renderer->render($content);
    $oldPath = $first->base_render_path;
    Storage::disk()->delete($oldPath.'.layers.json');

    $second = $renderer->render($content);

    expect($second->base_render_path)->not->toBe($oldPath)
        ->and($second->base_render_hash)->toBe($first->base_render_hash);
    Storage::disk()->assertExists($second->base_render_path.'.layers.json');
    Storage::disk()->assertMissing($oldPath);
});

test('time-dependent content is rendered again when its displayed date changes', function (): void {
    Storage::fake('local');
    config(['app.timezone' => 'UTC']);
    $this->travelTo(Date::parse('2026-03-02 12:00:00', 'UTC'));
    $content = Content::factory()->create([
        'base_width' => 300, 'base_height' => 80,
        'layout' => ['elements' => [['type' => 'datetime', 'width' => 300, 'height' => 80]]],
    ]);
    $renderer = resolve(BaseContentRenderer::class);
    $firstHash = $renderer->render($content)->base_render_hash;

    $this->travelTo(Date::parse('2026-03-03 12:00:00', 'UTC'));
    $second = $renderer->render($content);

    expect($second->base_render_hash)->not->toBe($firstHash);
});

test('unchanged resolved date and uploaded image are reused without rendering again', function (): void {
    Storage::fake('local');
    config(['app.timezone' => 'UTC']);
    $this->travelTo(Date::parse('2026-03-02 12:00:00', 'UTC'));
    $painter = resolve(RasterPainter::class);
    $content = Content::factory()->create(['base_width' => 80, 'base_height' => 60]);
    $path = resolve(ContentImages::class)->store($content->id, $painter->canvas(4, 4, false)->png());
    $content->update(['layout' => ['elements' => [
        ['type' => 'datetime'],
        ['type' => 'image', 'settings' => ['asset' => $path]],
    ]]]);
    $first = resolve(BaseContentRenderer::class)->render($content);
    $hash = $first->base_render_hash;

    $this->travelTo(Date::parse('2026-03-02 18:00:00', 'UTC'));
    $this->app->instance(RasterPainter::class, Mockery::mock(RasterPainter::class));
    $second = resolve(BaseContentRenderer::class)->render($content);

    expect($second->base_render_hash)->toBe($hash)
        ->and($second->base_render_path)->toBe($first->base_render_path);
});

test('changes to an uploaded image at the same path change the base rendering', function (): void {
    Storage::fake('local');
    $painter = resolve(RasterPainter::class);
    $content = Content::factory()->create(['base_width' => 20, 'base_height' => 20]);
    $path = resolve(ContentImages::class)->store($content->id, $painter->canvas(4, 4, false)->png());
    $content->update(['layout' => ['elements' => [['type' => 'image', 'width' => 20, 'height' => 20, 'settings' => ['asset' => $path]]]]]);
    $firstHash = resolve(BaseContentRenderer::class)->render($content)->base_render_hash;
    $image = $painter->canvas(4, 4, false);
    $painter->shape($image, 'rectangle', '#FF0000', '#FF0000', 0, []);
    Storage::disk('local')->put($path, $image->png());

    $second = resolve(BaseContentRenderer::class)->render($content);

    expect($second->base_render_hash)->not->toBe($firstHash);
});

test('normal image layers around codes retain the resolved image snapshot', function (): void {
    Storage::fake('local');
    $painter = resolve(RasterPainter::class);
    $content = Content::factory()->create(['base_width' => 80, 'base_height' => 60]);
    $image = $painter->canvas(4, 4, false);
    $painter->shape($image, 'rectangle', 'red', 'red', 0, []);
    $path = resolve(ContentImages::class)->store($content->id, $image->png());
    $content->update(['layout' => ['elements' => [
        ['type' => 'qr', 'width' => 60, 'height' => 60, 'settings' => ['value' => 'snapshot']],
        ['type' => 'image', 'x' => 60, 'width' => 20, 'height' => 60, 'settings' => ['asset' => $path, 'mode' => 'fill']],
    ]]]);

    $snapshot = resolve(BaseContentRenderer::class)->displaySnapshot($content);
    Storage::disk()->put($path, $painter->canvas(4, 4, false)->png());

    expect(array_column($snapshot->layers, 'type'))->toBe(['qr', 'raster']);
    $layer = $painter->readBinary(base64_decode($snapshot->layers[1]['png'], true));
    $base = $painter->readBinary($snapshot->png);
    expect($layer->rgb(70, 30))->toBe(0xFF0000)
        ->and($base->rgb(70, 30))->toBe(0xFF0000)
        ->and($base->rgb(10, 30))->toBe(0xFFFFFF);
    $decoded = resolve(ImageManagerInterface::class)->decodeBinary($layer->png());
    expect($decoded->colorAt(10, 30)->isClear())->toBeTrue();
    $stored = json_decode(Storage::disk()->get($content->refresh()->base_render_path.'.layers.json'), true, 512, JSON_THROW_ON_ERROR);
    expect($stored)->toBe($snapshot->layers);
});

test('a stale external image is reused without rendering and still reports its warning', function (): void {
    Storage::fake('local');
    Http::preventStrayRequests();
    $content = Content::factory()->create(['base_width' => 80, 'base_height' => 60]);
    $url = 'http://127.0.0.1/image.png';
    $png = resolve(RasterPainter::class)->canvas(4, 4, false)->png();
    $key = 'external-image:'.hash('sha256', $url.':80:60');
    $version = hash('sha256', $png);
    Cache::forever("$key:$version:0", base64_encode($png));
    Cache::forever($key, ['version' => $version, 'parts' => 1, 'checked_at' => time() - 3601]);
    $content->update(['layout' => ['elements' => [['type' => 'image', 'settings' => ['source_type' => 'url', 'url' => $url]]]]]);
    $first = resolve(BaseContentRenderer::class)->render($content);
    $path = $first->base_render_path;
    $this->app->instance(RasterPainter::class, Mockery::mock(RasterPainter::class));
    $renderer = resolve(BaseContentRenderer::class);

    $second = $renderer->render($content);

    expect($second->base_render_path)->toBe($path)
        ->and($renderer->warnings())->toContain('The image URL resolves to a non-public address.');
    Http::assertNothingSent();
});

test('base coordinates remain unrotated regardless of display rotation', function (int $rotation): void {
    Storage::fake('local');
    $content = Content::factory()->create([
        'base_width' => 6, 'base_height' => 4, 'rotation' => $rotation,
        'layout' => ['elements' => [[
            'type' => 'shape', 'x' => 0, 'y' => 0, 'width' => 1, 'height' => 1,
            'settings' => ['fill_color' => '#FF0000', 'stroke_width' => 0],
        ]]],
    ]);

    $rendered = resolve(BaseContentRenderer::class)->render($content);
    $image = resolve(ImageManagerInterface::class)->decodeBinary(Storage::disk('local')->get($rendered->base_render_path));

    expect($image->width())->toBe(6)
        ->and($image->height())->toBe(4)
        ->and($image->colorAt(0, 0)->toHex())->toBe('ff0000');
})->with([
    'zero' => [0],
    'ninety' => [90],
    'one eighty' => [180],
    'two seventy' => [270],
]);

test('rotation changes the shared hash without rotating the base image', function (): void {
    Storage::fake('local');
    $content = Content::factory()->create(['base_width' => 80, 'base_height' => 60, 'rotation' => 0]);
    $renderer = resolve(BaseContentRenderer::class);
    $first = $renderer->render($content);
    $hash = $first->base_render_hash;
    $image = Storage::disk('local')->get($first->base_render_path);
    $content->update(['rotation' => 90]);

    $second = $renderer->render($content);

    expect($second->base_render_hash)->not->toBe($hash)
        ->and(Storage::disk('local')->get($second->base_render_path))->toBe($image);
});

test('editor and final previews both keep the portrait content orientation', function (): void {
    $editor = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['base_width' => 48, 'base_height' => 80, 'rotation' => 90, 'layout' => ['elements' => []]]);
    $content->users()->attach($editor);
    $view = Livewire::actingAs($editor)->test('pages::contents.editor', ['content' => $content])
        ->call('preview')->assertHasNoErrors();
    $images = resolve(PreviewImageStore::class);
    $decoder = resolve(ImageManagerInterface::class);
    $preview = $decoder->decodeBinary($images->get($content->id, $editor->id, $view->get('renderedPreviewToken')));

    $view->call('openFinalView')->assertHasNoErrors();
    $final = $decoder->decodeBinary($images->get($content->id, $editor->id, $view->get('renderedPreviewToken')));

    expect($preview->width())->toBe(48)
        ->and($preview->height())->toBe(80)
        ->and($final->width())->toBe(48)
        ->and($final->height())->toBe(80);
});

test('a failed base render retains the last successful image and hash', function (): void {
    Storage::fake('local');
    $content = Content::factory()->create(['base_width' => 80, 'base_height' => 60]);
    $renderer = resolve(BaseContentRenderer::class);
    $first = $renderer->render($content);
    $path = $first->base_render_path;
    $hash = $first->base_render_hash;
    $content->update(['layout' => ['elements' => [['type' => 'weather']]]]);

    expect(fn () => $renderer->render($content))->toThrow(RuntimeException::class);
    expect($content->refresh()->base_render_path)->toBe($path)
        ->and($content->base_render_hash)->toBe($hash);
    Storage::disk('local')->assertExists($path);
});

test('only an assigned editor can request a base rendering', function (): void {
    Storage::fake('local');
    $editor = User::factory()->create(['permission_edit' => true]);
    $other = User::factory()->create(['permission_edit' => true]);
    $viewer = User::factory()->create(['permission_setup' => true]);
    $content = Content::factory()->create(['base_width' => 80, 'base_height' => 60]);
    $content->users()->attach([$editor->id, $viewer->id]);

    Livewire::actingAs($other)->test('pages::contents.show', ['content' => $content])->assertForbidden();
    Livewire::actingAs($viewer)->test('pages::contents.show', ['content' => $content])
        ->assertDontSee(__('Render base'))
        ->call('renderBase')->assertForbidden();
    Livewire::actingAs($editor)->test('pages::contents.show', ['content' => $content])
        ->call('renderBase')->assertHasNoErrors();

    expect($content->refresh()->base_render_hash)->toHaveLength(64);
});

test('a normal queue worker processes a manually requested base render', function (): void {
    Storage::fake('local');
    config(['queue.default' => 'database']);
    $editor = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['base_width' => 80, 'base_height' => 60]);
    $content->users()->attach($editor);

    Livewire::actingAs($editor)->test('pages::contents.show', ['content' => $content])
        ->call('renderBase')
        ->assertSee(__('Base rendering is queued or running.'));
    Artisan::call('queue:work', ['--once' => true, '--queue' => 'normal']);

    expect($content->refresh()->base_render_status)->toBe('completed')
        ->and($content->base_render_hash)->toHaveLength(64);
});

test('a base render queue job ignores deleted content', function (): void {
    $content = Content::factory()->create();
    $contentId = $content->id;
    $content->delete();
    $job = new RenderBaseContent($contentId, 'request-id');

    $job->handle(resolve(BaseContentRenderer::class), resolve(BaseRenderProblems::class));

    expect(BaseRenderProblem::query()->count())->toBe(0);
});

test('a superseded base render job does not overwrite the current request status', function (): void {
    Storage::fake('local');
    $content = Content::factory()->create([
        'base_width' => 20,
        'base_height' => 20,
        'base_render_request_id' => 'current-request',
        'base_render_status' => 'completed',
    ]);
    $job = new RenderBaseContent($content->id, 'superseded-request');

    $job->handle(resolve(BaseContentRenderer::class), resolve(BaseRenderProblems::class));

    expect($content->refresh()->base_render_status)->toBe('completed');
});

test('a normal rendering failure is notified only after all three queued attempts', function (): void {
    Notification::fake();
    config(['queue.default' => 'database']);
    $this->travelTo(Date::parse('2026-03-02 12:00:00', 'UTC'));
    $admin = User::factory()->create(['permission_admin' => true]);
    $content = Content::factory()->create([
        'base_width' => 80, 'base_height' => 60,
        'layout' => ['elements' => [['type' => 'weather']]],
    ]);

    Livewire::actingAs($admin)->test('pages::contents.show', ['content' => $content])->call('renderBase');
    Artisan::call('queue:work', ['--once' => true, '--queue' => 'normal']);
    Notification::assertNotSentTo($admin, BaseRenderingFailed::class);
    $this->travel(61)->seconds();
    Artisan::call('queue:work', ['--once' => true, '--queue' => 'normal']);
    Notification::assertNotSentTo($admin, BaseRenderingFailed::class);
    $this->travel(121)->seconds();
    Artisan::call('queue:work', ['--once' => true, '--queue' => 'normal']);

    Notification::assertSentTo($admin, BaseRenderingFailed::class, fn (BaseRenderingFailed $notification) => $notification->attempts === 3);
    expect($content->refresh()->base_render_status)->toBe('failed');
});

test('a base render failure is reported to an editor without replacing the previous output', function (): void {
    Storage::fake('local');
    Notification::fake();
    $editor = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['base_width' => 80, 'base_height' => 60]);
    $content->users()->attach($editor);
    $hash = resolve(BaseContentRenderer::class)->render($content)->base_render_hash;
    $component = Livewire::actingAs($editor)->test('pages::contents.show', ['content' => $content])
        ->call('renderBase')
        ->assertSee(__('Base rendering completed.'));
    Queue::fake([RenderBaseContent::class]);
    $content->update(['layout' => ['elements' => [['type' => 'weather']]]]);

    $component
        ->call('renderBase')
        ->assertSee(__('Base rendering is queued or running.'));
    $job = new RenderBaseContent($content->id, $content->refresh()->base_render_request_id);
    expect(fn () => $job->handle(resolve(BaseContentRenderer::class), resolve(BaseRenderProblems::class)))
        ->toThrow(RuntimeException::class);
    $job->failed(new RuntimeException('Render failed.'));
    $component
        ->call('refreshRenderStatus')
        ->assertSee(__('The base rendering failed. Any previous successful rendering was retained.'))
        ->assertDontSee(__('Base rendering completed.'));

    expect($content->refresh()->base_render_hash)->toBe($hash);
    Queue::assertPushedOn('normal', RenderBaseContent::class);
});

test('exhausted rendering failures notify only administrators and assigned editors and recover after success', function (): void {
    Storage::fake('local');
    Notification::fake();
    $admin = User::factory()->create(['permission_admin' => true]);
    $editor = User::factory()->create(['permission_edit' => true]);
    $other = User::factory()->create(['permission_edit' => true]);
    $viewer = User::factory()->create(['permission_setup' => true]);
    $content = Content::factory()->create(['base_width' => 80, 'base_height' => 60]);
    $content->users()->attach([$editor->id, $viewer->id]);
    $job = new RenderBaseContent($content->id, 'request-id');
    $content->base_render_request_id = 'request-id';
    $content->save();

    $job->failed(new RuntimeException('failure'));

    Notification::assertSentTo([$admin, $editor], BaseRenderingFailed::class, fn (BaseRenderingFailed $notification) => ! $notification->recovered);
    Notification::assertNotSentTo([$other, $viewer], BaseRenderingFailed::class);
    expect(BaseRenderProblem::query()->where('content_id', $content->id)->whereNull('resolved_at')->count())->toBe(1);
    $problem = BaseRenderProblem::query()->where('content_id', $content->id)->firstOrFail();
    resolve(BaseRenderProblems::class)->markDelivered($problem->id, $admin->id);
    resolve(BaseRenderProblems::class)->markDelivered($problem->id, $editor->id);

    $content->users()->detach($editor);
    $job->handle(resolve(BaseContentRenderer::class), resolve(BaseRenderProblems::class));

    Notification::assertSentTo($admin, BaseRenderingFailed::class, fn (BaseRenderingFailed $notification) => $notification->recovered);
    $recovery = new BaseRenderingFailed($problem->id, $content->id, $content->name, 'time', 1, false, true);
    expect($recovery->shouldSend($editor, 'mail'))->toBeFalse()
        ->and($recovery->shouldSend($admin, 'mail'))->toBeTrue();
    expect(BaseRenderProblem::query()->where('content_id', $content->id)->whereNull('resolved_at')->count())->toBe(0);
});

test('unresolved rendering failures are reminded only after their configured interval', function (): void {
    Notification::fake();
    $this->travelTo(Date::parse('2026-03-02 12:00:00', 'UTC'));
    $admin = User::factory()->create(['permission_admin' => true]);
    $content = Content::factory()->create();
    $problems = resolve(BaseRenderProblems::class);
    $problems->record($content->id, false, 3);

    $this->travel(23)->hours();
    (new RepeatBaseRenderNotifications)->handle($problems);
    Notification::assertSentToTimes($admin, BaseRenderingFailed::class, 1);
    $this->travel(1)->hours();
    (new RepeatBaseRenderNotifications)->handle($problems);
    Notification::assertSentToTimes($admin, BaseRenderingFailed::class, 2);
});

test('render problem operations ignore missing records and deleted content', function (): void {
    $content = Content::factory()->create();
    $contentId = $content->id;
    $content->delete();
    $problems = resolve(BaseRenderProblems::class);

    $problems->record($contentId, false, 1);
    $problems->resolve($contentId);
    $problems->markDelivered('missing-problem', 'missing-user');

    expect(BaseRenderProblem::query()->count())->toBe(0);
});

test('repeat reminders skip problems resolved after selection', function (): void {
    Notification::fake();
    $admin = User::factory()->create(['permission_admin' => true]);
    $content = Content::factory()->create();
    $problems = resolve(BaseRenderProblems::class);
    $problems->record($content->id, false, 1);
    $problemId = BaseRenderProblem::query()->sole()->id;
    BaseRenderProblem::retrieved(function (BaseRenderProblem $problem) use ($problemId): void {
        if ($problem->id === $problemId && $problem->resolved_at === null) {
            BaseRenderProblem::query()->whereKey($problemId)->update(['resolved_at' => now()]);
        }
    });

    $problems->repeatDue();

    Notification::assertSentToTimes($admin, BaseRenderingFailed::class, 1);
});

test('a superseded rendering failure cannot replace a newer request status or notify users', function (): void {
    Notification::fake();
    $admin = User::factory()->create(['permission_admin' => true]);
    $content = Content::factory()->create();
    $content->base_render_request_id = 'new-request';
    $content->base_render_status = 'completed';
    $content->save();
    $oldJob = new RenderBaseContent($content->id, 'old-request');

    $oldJob->failed(new RuntimeException('failure'));

    expect($content->refresh()->base_render_status)->toBe('completed')
        ->and(BaseRenderProblem::query()->where('content_id', $content->id)->exists())->toBeFalse();
    Notification::assertNotSentTo($admin, BaseRenderingFailed::class);
});

test('a base render exceeding 50 MiB immediately notifies administrators before retries are exhausted', function (): void {
    Storage::fake('local');
    Notification::fake();
    $admin = User::factory()->create(['permission_admin' => true]);
    $content = Content::factory()->create(['base_width' => 80, 'base_height' => 60]);
    $content->base_render_request_id = 'request-id';
    $content->save();
    $image = Mockery::mock(RasterImage::class);
    $image->shouldReceive('png')->once()->andReturn("\x89PNG\r\n\x1a\n".str_repeat('x', 50 * 1024 * 1024));
    $painter = Mockery::mock(RasterPainter::class);
    $painter->shouldReceive('canvas')->once()->andReturn($image);
    $this->app->instance(RasterPainter::class, $painter);
    $job = new RenderBaseContent($content->id, 'request-id');

    expect(fn () => $job->handle(resolve(BaseContentRenderer::class), resolve(BaseRenderProblems::class)))
        ->toThrow(BaseRenderSizeExceeded::class);

    Notification::assertSentTo($admin, BaseRenderingFailed::class, fn (BaseRenderingFailed $notification) => $notification->critical && $notification->attempts === 1);
    expect($content->refresh()->base_render_hash)->toBeNull();
});

test('a base render of exactly 50 MiB is accepted', function (): void {
    Storage::fake('local');
    $content = Content::factory()->create(['base_width' => 80, 'base_height' => 60]);
    $image = Mockery::mock(RasterImage::class);
    $image->shouldReceive('png')->once()->andReturn("\x89PNG\r\n\x1a\n".str_repeat('x', 50 * 1024 * 1024 - 8));
    $image->shouldReceive('width')->andReturn(1);
    $image->shouldReceive('height')->andReturn(1);
    $image->shouldReceive('rgb')->once()->andReturn(0xFFFFFF);
    $painter = Mockery::mock(RasterPainter::class);
    $painter->shouldReceive('canvas')->once()->andReturn($image);
    $painter->shouldReceive('readBinary')->once()->andReturn($image);
    $this->app->instance(RasterPainter::class, $painter);

    $rendered = resolve(BaseContentRenderer::class)->render($content);

    expect(Storage::disk('local')->size($rendered->base_render_path))->toBe(50 * 1024 * 1024);
    Storage::disk('local')->delete($rendered->base_render_path);
});

test('email preferences suppress non-critical alerts but not critical ones', function (): void {
    Notification::fake();
    $admin = User::factory()->create(['permission_admin' => true, 'render_failure_emails' => false]);
    $content = Content::factory()->create();
    $problems = resolve(BaseRenderProblems::class);

    config(['rendering.failure_emails' => false]);
    $problems->record($content->id, false, 3);
    Notification::assertNotSentTo($admin, BaseRenderingFailed::class);
    config(['rendering.failure_emails' => true]);
    $problems->record($content->id, true, 1);
    Notification::assertSentTo($admin, BaseRenderingFailed::class, fn (BaseRenderingFailed $notification) => $notification->critical);
    $problem = BaseRenderProblem::query()->where('content_id', $content->id)->firstOrFail();
    $normal = new BaseRenderingFailed($problem->id, $content->id, $content->name, 'time', 3, false);
    $critical = new BaseRenderingFailed($problem->id, $content->id, $content->name, 'time', 1, true);
    expect($normal->shouldSend($admin, 'mail'))->toBeFalse()
        ->and($critical->shouldSend($admin, 'mail'))->toBeTrue();
});

test('failure notifications reject invalid recipients and deleted content', function (): void {
    Notification::fake();
    $admin = User::factory()->create(['permission_admin' => true]);
    $inactive = User::factory()->create(['permission_admin' => true, 'is_active' => false]);
    $content = Content::factory()->create();
    resolve(BaseRenderProblems::class)->record($content->id, true, 1);
    $problem = BaseRenderProblem::query()->sole();
    $notification = new BaseRenderingFailed($problem->id, $content->id, $content->name, 'time', 1, true);

    expect($notification->shouldSend(new stdClass, 'mail'))->toBeFalse()
        ->and($notification->shouldSend($inactive, 'mail'))->toBeFalse();
    $content->delete();
    expect($notification->shouldSend($admin, 'mail'))->toBeFalse();
});

test('render failure emails use the normal queue and configured retry policy', function (): void {
    Queue::fake([SendQueuedNotifications::class]);
    config(['rendering.tries' => 5, 'rendering.backoff_seconds' => 30]);
    User::factory()->create(['permission_admin' => true]);
    $content = Content::factory()->create();

    resolve(BaseRenderProblems::class)->record($content->id, false, 3);

    Queue::assertPushed(SendQueuedNotifications::class, fn (SendQueuedNotifications $job) => $job->queue === 'normal'
        && $job->tries === 5 && $job->backoff() === [30, 60, 120, 240]);
});

test('queued failure email is delivered only while the recipient retains access', function (): void {
    config(['queue.default' => 'database', 'mail.default' => 'array']);
    $admin = User::factory()->create(['permission_admin' => true]);
    $editor = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create();
    $content->users()->attach($editor);
    $transport = Mail::mailer('array')->getSymfonyTransport();
    expect($transport)->toBeInstanceOf(ArrayTransport::class);
    $transport->flush();

    resolve(BaseRenderProblems::class)->record($content->id, false, 3);
    $content->users()->detach($editor);
    Artisan::call('queue:work', ['--once' => true, '--queue' => 'normal']);
    Artisan::call('queue:work', ['--once' => true, '--queue' => 'normal']);

    expect($transport->messages())->toHaveCount(1)
        ->and($transport->messages()->first()->getOriginalMessage()->getTo()[0]->getAddress())->toBe($admin->email);
    $problem = BaseRenderProblem::query()->where('content_id', $content->id)->firstOrFail();
    expect($problem->recipients)->toBe([$admin->id]);
    resolve(BaseRenderProblems::class)->resolve($content->id);
    Artisan::call('queue:work', ['--once' => true, '--queue' => 'normal']);
    expect($transport->messages())->toHaveCount(2)
        ->and($transport->messages()->last()->getOriginalMessage()->getTo()[0]->getAddress())->toBe($admin->email);
});

test('a queued failure email is discarded if the rendering has already recovered', function (): void {
    config(['queue.default' => 'database', 'mail.default' => 'array']);
    User::factory()->create(['permission_admin' => true]);
    $content = Content::factory()->create();
    $transport = Mail::mailer('array')->getSymfonyTransport();
    expect($transport)->toBeInstanceOf(ArrayTransport::class);
    $transport->flush();
    $problems = resolve(BaseRenderProblems::class);

    $problems->record($content->id, false, 3);
    $problems->resolve($content->id);
    Artisan::call('queue:work', ['--once' => true, '--queue' => 'normal']);

    expect($transport->messages())->toHaveCount(0);
});

test('a failure delivered while recovery is occurring receives a recovery notification', function (): void {
    Notification::fake();
    $admin = User::factory()->create(['permission_admin' => true]);
    $content = Content::factory()->create();
    $problems = resolve(BaseRenderProblems::class);
    $problems->record($content->id, false, 3);
    $problem = BaseRenderProblem::query()->where('content_id', $content->id)->firstOrFail();
    $problems->resolve($content->id);

    $problems->markDelivered($problem->id, $admin->id);

    Notification::assertSentTo($admin, BaseRenderingFailed::class, fn (BaseRenderingFailed $notification) => $notification->recovered);
});
