<?php

declare(strict_types=1);

use App\Models\Content;
use App\Models\DisplayProfile;
use App\Models\User;
use App\Services\Epd2\DisplayRasterEncoder;
use App\Services\Images\ContentImages;
use App\Services\Rendering\BaseContentRenderer;
use App\Services\Rendering\PreviewImageStore;
use App\Services\Rendering\Raster\RasterPainter;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

test('final preview shows five initially expanded stages and remembers visibility only in the session', function (): void {
    $user = User::factory()->create(['permission_admin' => true]);
    $content = Content::factory()->create(['base_width' => 8, 'base_height' => 8]);
    $page = Livewire::actingAs($user)->test('pages::contents.preview', ['content' => $content])
        ->assertSet('collapsedStages', [])
        ->assertSee('Original / Final preview')
        ->assertSee('Base rendering')
        ->assertSee('Resize rendering')
        ->assertSee('Palette / Dithering rendering')
        ->assertSee('Composite rendering');
    $token = $page->get('baseImageToken');

    $page->call('toggleStage', 'base')
        ->call('toggleStage', 'resized')
        ->assertSet('baseImageToken', $token)
        ->assertSet('collapsedStages', ['base' => true, 'resized' => true]);

    Livewire::test('pages::contents.preview', ['content' => $content])
        ->assertSet('collapsedStages', ['base' => true, 'resized' => true])
        ->call('toggleStage', 'base')
        ->assertSet('collapsedStages', ['resized' => true]);

    session()->forget('final-preview-collapsed-stages');
    Livewire::test('pages::contents.preview', ['content' => $content])->assertSet('collapsedStages', []);
});

test('draft simulation freezes the layout without acquiring render locks or publishing base and display files', function (): void {
    Storage::fake('local');
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create([
        'base_width' => 4, 'base_height' => 4,
        'allowed_width_min' => 4, 'allowed_width_max' => 4,
        'allowed_height_min' => 4, 'allowed_height_max' => 4,
        'layout' => ['elements' => []],
    ]);
    $content->users()->attach($user);
    $profile = DisplayProfile::factory()->create(['width' => 4, 'height' => 4, 'colors' => ['white', 'black']]);
    $lock = Cache::lock('base-render:'.$content->id, 60);
    expect($lock->get())->toBeTrue();

    try {
        Livewire::actingAs($user)->test('pages::contents.editor', ['content' => $content])
            ->call('addElement')
            ->call('changeElementType', 0, 'shape')
            ->set('elements.0.width', 4)
            ->set('elements.0.height', 4)
            ->set('elements.0.settings.fill_color', '#808080')
            ->set('elements.0.settings.stroke_width', 0)
            ->set('elements.0.settings.dithering', 'ordered')
            ->call('openFinalView')
            ->assertHasNoErrors();
        $page = Livewire::test('pages::contents.preview', ['content' => $content]);
        $content->update(['dithering' => 'none']);
        $page->set('selectedProfileId', $profile->id)->call('simulateDisplay')->assertHasNoErrors();
    } finally {
        $lock->release();
    }

    $store = resolve(PreviewImageStore::class);
    $painter = resolve(RasterPainter::class);
    $original = $painter->readBinary($store->get($content->id, $user->id, $page->get('imageToken')));
    $resized = $painter->readBinary($store->get($content->id, $user->id, $page->get('stageImages')['resized']));
    $reduced = $painter->readBinary($store->get($content->id, $user->id, $page->get('stageImages')['reduced']));
    $composite = $painter->readBinary($store->get($content->id, $user->id, $page->get('stageImages')['composite']));
    expect($original->rgb(0, 0))->toBe(0x808080)
        ->and($resized->rgb(0, 0))->toBe(0x808080);
    $expectedBits = [0xA5, 0x85];
    for ($y = 0; $y < 4; $y++) {
        for ($x = 0; $x < 4; $x++) {
            $index = $y * 4 + $x;
            $rgb = ($expectedBits[intdiv($index, 8)] & (1 << ($index % 8))) !== 0 ? 0x000000 : 0xFFFFFF;
            expect($reduced->rgb($x, $y))->toBe($rgb)
                ->and($composite->rgb($x, $y))->toBe($rgb);
        }
    }

    expect($content->refresh()->base_render_path)->toBeNull()
        ->and($content->layout)->toBe(['elements' => []])
        ->and(Storage::disk()->allFiles())->toBe([]);
    $this->assertDatabaseCount('display_variants', 0);
});

test('composite preview matches real EPD2 pixels with sharp codes foreground layers margins and rotation', function (int $rotation): void {
    $user = User::factory()->create(['permission_admin' => true]);
    $content = Content::factory()->create([
        'base_width' => 160, 'base_height' => 96, 'rotation' => $rotation,
        'allowed_width_min' => 1, 'allowed_width_max' => 4000,
        'allowed_height_min' => 1, 'allowed_height_max' => 4000,
        'aspect_ratio_tolerance' => 100,
        'layout' => ['elements' => [
            ['type' => 'shape', 'width' => 160, 'height' => 96, 'settings' => ['shape' => 'rectangle', 'fill' => 'solid', 'fill_color' => '#808080', 'stroke_width' => 0]],
            ['type' => 'qr', 'x' => 0, 'y' => 0, 'width' => 90, 'height' => 90, 'settings' => ['value' => 'preview-test']],
            ['type' => 'barcode', 'x' => 90, 'y' => 0, 'width' => 70, 'height' => 40, 'settings' => ['format' => 'code128', 'value' => 'A', 'show_text' => false]],
            ['type' => 'shape', 'x' => 0, 'y' => 0, 'width' => 160, 'height' => 5, 'settings' => ['shape' => 'rectangle', 'fill' => 'solid', 'fill_color' => '#FF0000', 'stroke_width' => 0]],
        ]],
    ]);
    [$width, $height] = $rotation === 90 ? [110, 160] : [160, 110];
    $profile = DisplayProfile::factory()->create(['width' => $width, 'height' => $height]);
    $page = Livewire::actingAs($user)->test('pages::contents.preview', ['content' => $content])
        ->set('selectedProfileId', $profile->id)
        ->call('simulateDisplay')->assertHasNoErrors();
    $store = resolve(PreviewImageStore::class);
    $snapshot = $store->snapshot($content->id, $user->id, $page->get('baseImageToken'));
    $base = $store->get($content->id, $user->id, $page->get('baseImageToken'));
    expect($store->get($content->id, $user->id, $page->get('imageToken')))->not->toBe($base);
    $image = resolve(RasterPainter::class)->readBinary($store->get($content->id, $user->id, $page->get('stageImages')['composite']));
    $binary = resolve(DisplayRasterEncoder::class)->encode(
        $base, $width, $height, $rotation, 'white', ['black', 'red'], true, layers: $snapshot['layers'],
    );
    expect($image->width())->toBe(160)
        ->and($image->height())->toBe(110)
        ->and($image->rgb(0, 0))->toBe(0xFFFFFF)
        ->and($image->rgb(0, 7))->toBe(0xFF0000);
    $planeSize = intdiv($width * $height + 7, 8);
    for ($y = 0; $y < 110; $y++) {
        for ($x = 0; $x < 160; $x++) {
            $index = $rotation === 90 ? (159 - $x) * $width + $y : $y * $width + $x;
            $byte = intdiv($index, 8);
            $mask = 1 << ($index % 8);
            $black = (ord($binary[5 + $byte]) & $mask) !== 0;
            $red = (ord($binary[5 + $planeSize + $byte]) & $mask) !== 0;
            expect($image->rgb($x, $y))->toBe($black ? 0x000000 : ($red ? 0xFF0000 : 0xFFFFFF));
        }
    }
})->with([0, 90]);

test('simulation uses the selected logical background and replaces only the selected display', function (): void {
    $user = User::factory()->create(['permission_admin' => true]);
    $content = Content::factory()->create([
        'base_width' => 4, 'base_height' => 4,
        'allowed_width_min' => 1, 'allowed_width_max' => 20,
        'allowed_height_min' => 1, 'allowed_height_max' => 20,
        'aspect_ratio_tolerance' => 100,
    ]);
    $first = DisplayProfile::factory()->create(['width' => 8, 'height' => 4, 'colors' => ['yellow', 'black']]);
    $second = DisplayProfile::factory()->create(['width' => 4, 'height' => 8, 'colors' => ['black', 'white']]);
    $page = Livewire::actingAs($user)->test('pages::contents.preview', ['content' => $content])
        ->set('selectedProfileId', $first->id)->call('simulateDisplay')->assertHasNoErrors();
    $image = resolve(RasterPainter::class)->readBinary(resolve(PreviewImageStore::class)->get(
        $content->id, $user->id, $page->get('stageImages')['composite'],
    ));
    expect($image->rgb(0, 0))->toBe(0xFFFF00);

    $page->set('selectedProfileId', $second->id)
        ->assertSet('stageImages', [])
        ->assertSet('simulatedProfile', null)
        ->call('simulateDisplay')
        ->assertHasNoErrors()
        ->assertSet('simulatedProfile.width', 4)
        ->assertSet('simulatedProfile.height', 8);
    expect(array_keys($page->get('stageImages')))->toBe(['resized', 'reduced', 'composite']);
});

test('simulation reports missing incompatible deleted and expired inputs without showing old results', function (): void {
    $this->freezeTime();
    $user = User::factory()->create(['permission_admin' => true]);
    $content = Content::factory()->create([
        'base_width' => 4, 'base_height' => 4,
        'allowed_width_min' => 4, 'allowed_width_max' => 4,
        'allowed_height_min' => 4, 'allowed_height_max' => 4,
    ]);
    $good = DisplayProfile::factory()->create(['width' => 4, 'height' => 4]);
    $bad = DisplayProfile::factory()->create(['width' => 8, 'height' => 8]);
    $page = Livewire::actingAs($user)->test('pages::contents.preview', ['content' => $content])
        ->call('simulateDisplay')->assertHasErrors('selectedProfileId')
        ->set('selectedProfileId', $good->id)->call('simulateDisplay')->assertHasNoErrors()
        ->set('selectedProfileId', $bad->id)->call('simulateDisplay')
        ->assertHasErrors('selectedProfileId')->assertSet('stageImages', []);

    $bad->delete();
    $page->call('simulateDisplay')->assertHasErrors('selectedProfileId');
    $this->travel(11)->minutes();
    $page->set('selectedProfileId', $good->id)->call('simulateDisplay')
        ->assertHasErrors('simulation')
        ->assertSee('The preview snapshot is unavailable or has expired.')
        ->assertSet('stageImages', []);
});

test('only assigned editors can simulate and preview images remain private to their creator', function (): void {
    $editor = User::factory()->create(['permission_edit' => true]);
    $viewer = User::factory()->create(['permission_setup' => true]);
    $content = Content::factory()->create([
        'base_width' => 4, 'base_height' => 4,
        'allowed_width_min' => 4, 'allowed_width_max' => 4,
        'allowed_height_min' => 4, 'allowed_height_max' => 4,
    ]);
    $content->users()->attach([$editor->id, $viewer->id]);
    $profile = DisplayProfile::factory()->create(['width' => 4, 'height' => 4]);
    $page = Livewire::actingAs($editor)->test('pages::contents.preview', ['content' => $content])
        ->set('selectedProfileId', $profile->id)->call('simulateDisplay')->assertHasNoErrors();
    $token = $page->get('stageImages')['composite'];
    $url = route('contents.preview-image', ['content' => $content, 'token' => $token]);
    $this->actingAs($editor)->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
    $this->actingAs($viewer)->get($url)->assertNotFound();
    Livewire::actingAs($viewer)->test('pages::contents.preview', ['content' => $content])
        ->assertDontSee('wire:submit="simulateDisplay"', false)
        ->call('simulateDisplay')->assertForbidden();

    $content->users()->detach($editor);
    Livewire::actingAs($editor)->test('pages::contents.preview', ['content' => $content])->assertForbidden();
});

test('unavailable display elements keep the original preview with an explicit pipeline error', function (): void {
    $user = User::factory()->create(['permission_admin' => true]);
    $content = Content::factory()->create(['base_width' => 20, 'base_height' => 20, 'layout' => ['elements' => [['type' => 'weather']]]]);

    Livewire::actingAs($user)->test('pages::contents.preview', ['content' => $content])
        ->assertOk()
        ->assertHasErrors('simulation')
        ->assertSee('The display pipeline could not prepare this layout.')
        ->assertSet('baseImageToken', '');
});

test('a corrupt simulation snapshot is reported without replacing the original preview', function (): void {
    $user = User::factory()->create(['permission_admin' => true]);
    $content = Content::factory()->create([
        'base_width' => 4, 'base_height' => 4,
        'allowed_width_min' => 4, 'allowed_width_max' => 4,
        'allowed_height_min' => 4, 'allowed_height_max' => 4,
    ]);
    $profile = DisplayProfile::factory()->create(['width' => 4, 'height' => 4]);
    $page = Livewire::actingAs($user)->test('pages::contents.preview', ['content' => $content])
        ->set('selectedProfileId', $profile->id)->call('simulateDisplay')->assertHasNoErrors();
    $originalToken = $page->get('imageToken');
    $key = 'content-rendered-preview.'.$page->get('baseImageToken');
    $snapshot = Cache::get($key);
    $snapshot['layers'] = 'invalid JSON';
    Cache::put($key, $snapshot, 60);

    $page->call('simulateDisplay')
        ->assertHasErrors('simulation')
        ->assertSee('Display simulation failed.')
        ->assertSet('stageImages', [])
        ->assertSet('imageToken', $originalToken);
});

test('preview images cached before layer snapshots were introduced remain readable', function (): void {
    $user = User::factory()->create();
    $content = Content::factory()->create();
    $png = resolve(RasterPainter::class)->canvas(1, 1, false)->png();
    $token = str_repeat('a', 64);
    Cache::put('content-rendered-preview.'.$token, [
        'content_id' => $content->id, 'user_id' => $user->id, 'png' => base64_encode($png),
    ], 60);

    expect(resolve(PreviewImageStore::class)->get($content->id, $user->id, $token))->toBe($png)
        ->and(resolve(PreviewImageStore::class)->snapshot($content->id, $user->id, $token))->toBeNull();
});

test('corrupt cached preview image data is not returned', function (string $encoded): void {
    $token = str_repeat('a', 64);
    Cache::put('content-rendered-preview.'.$token, [
        'content_id' => 'content', 'user_id' => 'user', 'png' => $encoded, 'layers' => '[]',
    ], 60);
    $store = resolve(PreviewImageStore::class);

    expect($store->get('content', 'user', $token))->toBeNull()
        ->and($store->snapshot('content', 'user', $token))->toBeNull();
})->with(['invalid base64' => '%%%!', 'not a PNG' => 'dGVzdA==']);

test('text and icons with available colors never introduce another foreground color', function (string $type, string $color, string $method): void {
    $settings = match ($type) {
        'text' => ['text' => 'Aa', 'dithering' => $method],
        'datetime' => ['date_time_value' => 'date', 'date_time_format' => 'Y-m-d', 'dithering' => $method],
        'icon' => ['icon' => 'house', 'dithering' => $method],
    };
    $content = Content::factory()->make([
        'base_width' => 80, 'base_height' => 40,
        'layout' => ['elements' => [[
            'type' => $type, 'width' => 75, 'height' => 35, 'rotation' => 8,
            'settings' => $settings, 'style' => ['color' => $color, 'font_size' => 24],
        ]]],
    ]);
    $snapshot = resolve(BaseContentRenderer::class)->previewSnapshot($content);
    $stages = resolve(DisplayRasterEncoder::class)->previewStages(
        $snapshot->png, 160, 80, 0, ['#FFFFFF', '#000000', '#FF0000'], false, $snapshot->layers,
    );
    $image = resolve(RasterPainter::class)->readBinary($stages['composite']);
    $colors = [];
    for ($y = 0; $y < $image->height(); $y++) {
        for ($x = 0; $x < $image->width(); $x++) {
            $colors[$image->rgb($x, $y)] = true;
        }
    }

    expect(array_keys($colors))->toContain(0xFFFFFF, (int) hexdec(substr($color, 1)))
        ->and(array_diff(array_keys($colors), [0xFFFFFF, (int) hexdec(substr($color, 1))]))->toBeEmpty();
})->with(['text', 'datetime', 'icon'])->with(['#000000', '#FF0000'])->with(['none', 'blue-noise']);

test('image palette restriction uses the selected display color and background', function (string $mode, string $method, string $selected): void {
    Storage::fake('local');
    $content = Content::factory()->create(['base_width' => 12, 'base_height' => 12]);
    $painter = resolve(RasterPainter::class);
    $source = $painter->canvas(12, 12, false);
    $painter->shape($source, 'rectangle', '#808080', '#808080', 0, []);
    $path = resolve(ContentImages::class)->store($content->id, $source->png());
    $content->layout = ['elements' => [[
        'type' => 'image', 'width' => 12, 'height' => 12,
        'settings' => ['asset' => $path, 'palette_mode' => $mode, 'palette_color' => $selected, 'dithering' => $method],
    ]]];
    $snapshot = resolve(BaseContentRenderer::class)->previewSnapshot($content);
    $stages = resolve(DisplayRasterEncoder::class)->previewStages(
        $snapshot->png, 12, 12, 0, ['#FFFFFF', '#000000', '#FF0000'], false, $snapshot->layers,
    );
    $image = $painter->readBinary($stages['composite']);
    $colors = [];
    for ($y = 0; $y < 12; $y++) {
        for ($x = 0; $x < 12; $x++) {
            $colors[$image->rgb($x, $y)] = true;
        }
    }

    if ($mode === 'single' && $selected === '#FFFFFF') {
        expect(array_keys($colors))->toBe([0xFFFFFF]);
    } elseif ($mode === 'single') {
        expect(array_keys($colors))->toContain(0xFF0000);
        expect(array_diff(array_keys($colors), [0xFFFFFF, 0xFF0000]))->toBeEmpty();
    } else {
        expect(array_keys($colors))->toContain(0xFF0000);
    }
})->with(['all', 'single'])->with(['none', 'blue-noise', 'floyd-steinberg'])->with(['#F01010', '#FFFFFF']);

test('shape outlines use one nearest color even when fill dithering is enabled', function (): void {
    $content = Content::factory()->make([
        'base_width' => 40, 'base_height' => 40,
        'layout' => ['elements' => [[
            'type' => 'shape', 'width' => 40, 'height' => 40, 'rotation' => 13,
            'settings' => ['shape' => 'line', 'stroke_width' => 3, 'stroke_color' => '#303030', 'dithering' => 'blue-noise'],
        ]]],
    ]);
    $snapshot = resolve(BaseContentRenderer::class)->previewSnapshot($content);
    $stages = resolve(DisplayRasterEncoder::class)->previewStages(
        $snapshot->png, 40, 40, 0, ['#FFFFFF', '#000000', '#FF0000'], false, $snapshot->layers,
    );
    $image = resolve(RasterPainter::class)->readBinary($stages['composite']);
    $colors = [];
    for ($y = 0; $y < 40; $y++) {
        for ($x = 0; $x < 40; $x++) {
            $colors[$image->rgb($x, $y)] = true;
        }
    }

    expect(array_keys($colors))->toContain(0x000000, 0xFFFFFF)
        ->and(array_keys($colors))->not->toContain(0xFF0000);
});

test('rotated and scaled filled shapes do not dither their outlines', function (string $shape): void {
    $content = Content::factory()->make([
        'base_width' => 40, 'base_height' => 40,
        'layout' => ['elements' => [[
            'type' => 'shape', 'width' => 30, 'height' => 30, 'x' => 5, 'y' => 5, 'rotation' => 13,
            'settings' => ['shape' => $shape, 'fill_color' => '#FFFFFF', 'stroke_width' => 3, 'stroke_color' => '#303030', 'dithering' => 'blue-noise'],
        ]]],
    ]);
    $snapshot = resolve(BaseContentRenderer::class)->previewSnapshot($content);
    $stages = resolve(DisplayRasterEncoder::class)->previewStages(
        $snapshot->png, 60, 60, 0, ['#FFFFFF', '#000000', '#FF0000'], false, $snapshot->layers,
    );
    $image = resolve(RasterPainter::class)->readBinary($stages['composite']);
    $colors = [];
    for ($y = 0; $y < 60; $y++) {
        for ($x = 0; $x < 60; $x++) {
            $colors[$image->rgb($x, $y)] = true;
        }
    }

    expect(array_keys($colors))->toContain(0x000000, 0xFFFFFF)
        ->and(array_keys($colors))->not->toContain(0xFF0000);
})->with(['circle', 'rectangle', 'polygon', 'star']);

test('display composition supports more than 255 element layers', function (): void {
    $content = Content::factory()->make([
        'base_width' => 1, 'base_height' => 1,
        'layout' => ['elements' => array_fill(0, 256, [
            'type' => 'shape', 'width' => 1, 'height' => 1,
            'settings' => ['fill_color' => '#000000', 'stroke_width' => 0],
        ])],
    ]);
    $snapshot = resolve(BaseContentRenderer::class)->previewSnapshot($content);
    $stages = resolve(DisplayRasterEncoder::class)->previewStages(
        $snapshot->png, 1, 1, 0, ['#FFFFFF', '#000000'], false, $snapshot->layers,
    );

    expect(resolve(RasterPainter::class)->readBinary($stages['composite'])->rgb(0, 0))->toBe(0x000000);
});

test('text preserves the existing background beneath transparent glyph edges', function (): void {
    $content = Content::factory()->make([
        'base_width' => 60, 'base_height' => 30,
        'layout' => ['elements' => [
            ['type' => 'shape', 'width' => 60, 'height' => 30, 'settings' => ['stroke_width' => 0, 'fill_color' => '#FF0000']],
            ['type' => 'text', 'width' => 60, 'height' => 30, 'settings' => ['text' => 'Text'], 'style' => ['color' => '#000000']],
        ]],
    ]);
    $snapshot = resolve(BaseContentRenderer::class)->previewSnapshot($content);
    $stages = resolve(DisplayRasterEncoder::class)->previewStages(
        $snapshot->png, 60, 30, 0, ['#FFFFFF', '#000000', '#FF0000'], false, $snapshot->layers,
    );
    $image = resolve(RasterPainter::class)->readBinary($stages['composite']);
    $colors = [];
    for ($y = 0; $y < 30; $y++) {
        for ($x = 0; $x < 60; $x++) {
            $colors[$image->rgb($x, $y)] = true;
        }
    }

    expect(array_keys($colors))->toContain(0x000000, 0xFF0000)
        ->and(array_keys($colors))->not->toContain(0xFFFFFF);
});
