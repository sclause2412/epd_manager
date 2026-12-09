<?php

declare(strict_types=1);

use App\Models\Content;
use App\Models\DisplayProfile;
use App\Models\User;
use App\Services\Epd2\DisplayRasterEncoder;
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
