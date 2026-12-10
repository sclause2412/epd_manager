<?php

declare(strict_types=1);

use App\Jobs\GenerateOverviewPreview;
use App\Models\Content;
use App\Models\LogicalColor;
use App\Models\User;
use App\Services\Epd2\DisplayRasterEncoder;
use App\Services\Images\ContentImages;
use App\Services\Rendering\BaseContentRenderer;
use App\Services\Rendering\PreviewImageStore;
use App\Services\Rendering\Raster\RasterPainter;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

function regressionPalette(Content $content): array
{
    $white = LogicalColor::factory()->create(['name' => 'White', 'reference_hex' => '#FFFFFF']);
    $black = LogicalColor::factory()->create(['name' => 'Black', 'reference_hex' => '#000000']);
    DB::table('content_logical_color')->insert(['content_id' => $content->id, 'logical_color_id' => $black->id]);

    return [$white, $black];
}

test('creating a content saves its selected palette and creator and opens the editor for an editor', function (): void {
    $user = User::factory()->create(['permission_create' => true, 'permission_edit' => true]);
    LogicalColor::factory()->create(['name' => 'White', 'reference_hex' => '#FFFFFF']);
    $black = LogicalColor::factory()->create(['name' => 'Black', 'reference_hex' => '#000000']);
    $red = LogicalColor::factory()->create(['name' => 'Red', 'reference_hex' => '#FF0000']);

    $component = Livewire::actingAs($user)->test('pages::contents.create')
        ->set('name', 'Entrance')
        ->set('baseWidth', 200)
        ->set('baseHeight', 100)
        ->set('selectedColorIds', [$black->id, $red->id])
        ->call('save')
        ->assertHasNoErrors();

    $content = Content::query()->sole();
    $component->assertRedirect(route('contents.editor', $content));
    expect($content->creator_id)->toBe($user->id)
        ->and($content->creator_name)->toBe($user->name)
        ->and($content->last_editor_id)->toBe($user->id)
        ->and($content->users()->whereKey($user->id)->exists())->toBeTrue();
    $this->assertDatabaseHas('content_logical_color', ['content_id' => $content->id, 'logical_color_id' => $black->id]);
    $this->assertDatabaseHas('content_logical_color', ['content_id' => $content->id, 'logical_color_id' => $red->id]);
});

test('creation requires valid non-white content colors', function (string $selection): void {
    $user = User::factory()->create(['permission_create' => true]);
    $white = LogicalColor::factory()->create(['name' => 'White', 'reference_hex' => '#FFFFFF']);
    $colors = match ($selection) {
        'none' => [],
        'white' => [$white->id],
        'unknown' => ['01J00000000000000000000000'],
    };

    Livewire::actingAs($user)->test('pages::contents.create')
        ->set('name', 'Entrance')
        ->set('selectedColorIds', $colors)
        ->call('save')
        ->assertHasErrors(['selectedColorIds']);
    expect(Content::query()->count())->toBe(0);
})->with(['none', 'white', 'unknown']);

test('a create-only user is warned and does not get redirected to the editor', function (): void {
    $user = User::factory()->create(['permission_create' => true]);
    LogicalColor::factory()->create(['name' => 'White', 'reference_hex' => '#FFFFFF']);
    $black = LogicalColor::factory()->create(['name' => 'Black', 'reference_hex' => '#000000']);

    Livewire::actingAs($user)->test('pages::contents.create')
        ->assertSee('Without Edit permission')
        ->set('name', 'Entrance')
        ->set('selectedColorIds', [$black->id])
        ->call('save')
        ->assertHasNoErrors()
        ->assertRedirect(route('dashboard'));

    expect(Content::query()->sole()->users()->whereKey($user->id)->exists())->toBeTrue();
});

test('overview preview is rendered at content size then proportionally reduced without publishing a render', function (int $width, int $height, int $expectedWidth, int $expectedHeight): void {
    Storage::fake();
    $content = Content::factory()->create(['base_width' => $width, 'base_height' => $height]);
    [, $black] = regressionPalette($content);
    $content->update(['layout' => ['elements' => [[
        'type' => 'shape', 'x' => 0, 'y' => 0, 'width' => $width / 2, 'height' => $height,
        'settings' => ['fill_color' => $black->id, 'stroke_width' => 0],
    ]]]]);

    (new GenerateOverviewPreview($content->id, GenerateOverviewPreview::layoutHash($content)))
        ->handle(resolve(BaseContentRenderer::class));

    $image = imagecreatefromstring(Storage::disk()->get($content->overviewPreviewPath()));
    expect(imagesx($image))->toBe($expectedWidth)
        ->and(imagesy($image))->toBe($expectedHeight)
        ->and(imagecolorat($image, 2, 2) & 0xFFFFFF)->toBe(0)
        ->and(imagecolorat($image, $expectedWidth - 2, 2) & 0xFFFFFF)->toBe(0xFFFFFF)
        ->and($content->fresh()->finished_render_path)->toBeNull();
})->with([
    'landscape' => [200, 80, 100, 40],
    'portrait' => [80, 200, 40, 100],
    'small image is not enlarged' => [40, 20, 40, 20],
]);

test('overview previews are available only to authorized users and missing previews return not found', function (): void {
    Storage::fake('local');
    $content = Content::factory()->create();
    $editor = User::factory()->create(['permission_edit' => true]);
    $other = User::factory()->create(['permission_edit' => true]);
    $content->users()->attach($editor);
    $url = route('contents.preview-image', ['content' => $content, 'token' => 'overview']);

    $this->actingAs($editor)->get($url)->assertNotFound();
    Storage::disk('local')->put($content->overviewPreviewPath(), 'overview image');

    $this->actingAs($editor)->get($url)->assertOk()
        ->assertHeader('Content-Type', 'image/png')
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertSee('overview image');
    $this->actingAs($other)->get($url)->assertForbidden();
});

test('an outdated overview job does not overwrite the existing preview', function (): void {
    Storage::fake();
    $content = Content::factory()->create(['base_width' => 20, 'base_height' => 10]);
    regressionPalette($content);
    Storage::disk()->put($content->overviewPreviewPath(), 'previous preview');
    $job = new GenerateOverviewPreview($content->id, GenerateOverviewPreview::layoutHash($content));
    $content->update(['layout' => ['elements' => []]]);

    $job->handle(resolve(BaseContentRenderer::class));

    expect(Storage::disk()->get($content->overviewPreviewPath()))->toBe('previous preview');
});

test('an overview render does not replace the previous preview when the layout changes during rendering', function (): void {
    Storage::fake('local');
    $content = Content::factory()->create(['base_width' => 20, 'base_height' => 10]);
    regressionPalette($content);
    $png = resolve(RasterPainter::class)->canvas(4, 4, false)->png();
    $asset = resolve(ContentImages::class)->store($content->id, $png);
    $content->update(['layout' => ['elements' => [[
        'type' => 'image', 'width' => 4, 'height' => 4,
        'settings' => ['source_type' => 'upload', 'asset' => $asset],
    ]]]]);
    $disk = Storage::disk('local');
    $disk->put($content->overviewPreviewPath(), 'previous preview');
    $mock = Mockery::mock($disk)->makePartial();
    $mock->shouldReceive('get')->once()->with($asset)->andReturnUsing(function () use ($content, $png): string {
        $content->update(['layout' => ['elements' => []]]);

        return $png;
    });
    Storage::shouldReceive('disk')->andReturn($mock);
    $job = new GenerateOverviewPreview($content->id, GenerateOverviewPreview::layoutHash($content));

    $job->handle(resolve(BaseContentRenderer::class));

    expect($disk->get($content->overviewPreviewPath()))->toBe('previous preview')
        ->and($content->fresh()->layout)->toBe(['elements' => []]);
});

test('a failed overview render leaves the previous preview intact', function (): void {
    Storage::fake();
    $content = Content::factory()->create(['base_width' => 20, 'base_height' => 10, 'layout' => [
        'elements' => [['type' => 'invalid']],
    ]]);
    regressionPalette($content);
    Storage::disk()->put($content->overviewPreviewPath(), 'previous preview');

    expect(fn () => (new GenerateOverviewPreview($content->id, GenerateOverviewPreview::layoutHash($content)))
        ->handle(resolve(BaseContentRenderer::class)))->toThrow(RuntimeException::class);
    expect(Storage::disk()->get($content->overviewPreviewPath()))->toBe('previous preview');
});

test('saving the editor queues an overview preview for the saved layout', function (): void {
    Bus::fake();
    $content = Content::factory()->create(['base_width' => 80, 'base_height' => 40]);
    regressionPalette($content);
    $user = User::factory()->create(['permission_admin' => true]);

    Livewire::actingAs($user)->test('pages::contents.editor', ['content' => $content])
        ->call('save')
        ->assertHasNoErrors();

    Bus::assertDispatched(fn (GenerateOverviewPreview $job): bool => $job->contentId === $content->id
        && $job->layoutHash === GenerateOverviewPreview::layoutHash($content->fresh()));
});

test('display preview renders unsaved editor changes without publishing them', function (): void {
    Storage::fake();
    $content = Content::factory()->create(['base_width' => 80, 'base_height' => 40]);
    regressionPalette($content);
    $user = User::factory()->create(['permission_admin' => true]);
    $editor = Livewire::actingAs($user)->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->set('elements.0.settings.text', 'Unsaved text')
        ->call('displayPreview')
        ->assertHasNoErrors();

    $png = resolve(PreviewImageStore::class)->get($content->id, $user->id, $editor->get('renderedPreviewToken'));
    $image = imagecreatefromstring($png);
    expect(imageistruecolor($image))->toBeFalse()
        ->and($content->fresh()->layout)->toBeNull()
        ->and($content->fresh()->finished_render_path)->toBeNull();
});

test('a failed new finished render leaves the last successful render available', function (): void {
    Storage::fake();
    $content = Content::factory()->create(['base_width' => 20, 'base_height' => 10, 'layout' => ['elements' => []]]);
    regressionPalette($content);
    $renderer = resolve(BaseContentRenderer::class);
    $first = $renderer->displaySnapshot($content);
    $content->update(['layout' => ['elements' => [['type' => 'invalid']]]]);

    expect(fn () => $renderer->displaySnapshot($content))->toThrow(RuntimeException::class);
    $lastGood = $renderer->lastSuccessful($content->fresh());
    expect($lastGood?->hash)->toBe($first->hash)
        ->and($lastGood?->png)->toBe($first->png);
});

test('overview sorting follows dimensions and status in both directions', function (): void {
    Storage::fake();
    $user = User::factory()->create(['permission_admin' => true]);
    Content::factory()->create(['name' => 'Size Alpha', 'base_width' => 100, 'base_height' => 80, 'active' => true]);
    Content::factory()->create(['name' => 'Size Beta', 'base_width' => 100, 'base_height' => 40, 'active' => false]);
    Content::factory()->create(['name' => 'Size Gamma', 'base_width' => 200, 'base_height' => 10, 'active' => false]);

    Livewire::actingAs($user)->test('pages::contents.index')
        ->set('showInactive', true)
        ->call('sort', 'base_size')
        ->assertSeeInOrder(['Size Beta', 'Size Alpha', 'Size Gamma'])
        ->call('sort', 'base_size')
        ->assertSeeInOrder(['Size Gamma', 'Size Alpha', 'Size Beta'])
        ->call('sort', 'status')
        ->assertSeeInOrder(['Size Alpha', 'Size Beta', 'Size Gamma'])
        ->call('sort', 'status')
        ->assertSeeInOrder(['Size Beta', 'Size Gamma', 'Size Alpha']);
});

test('overview sorting resets pagination and rejects unknown columns', function (): void {
    Storage::fake();
    $user = User::factory()->create(['permission_admin' => true]);
    Content::factory()->count(21)->create();
    $component = Livewire::actingAs($user)->test('pages::contents.index')
        ->call('setPage', 2)
        ->call('sort', 'name')
        ->assertSet('paginators.page', 1);

    $component->call('sort', 'name; drop table contents')->assertStatus(400);
});

test('finished raster retains distinct logical colors with identical reference values and maps display planes by name', function (): void {
    Storage::fake();
    $content = Content::factory()->create(['base_width' => 4, 'base_height' => 2]);
    [, $black] = regressionPalette($content);
    $other = LogicalColor::factory()->create(['name' => 'Ink', 'reference_hex' => '#000000']);
    DB::table('content_logical_color')->insert(['content_id' => $content->id, 'logical_color_id' => $other->id]);
    $content->layout = ['elements' => [
        ['type' => 'shape', 'x' => 0, 'y' => 0, 'width' => 2, 'height' => 2, 'settings' => ['fill_color' => $black->id, 'stroke_width' => 0]],
        ['type' => 'shape', 'x' => 2, 'y' => 0, 'width' => 2, 'height' => 2, 'settings' => ['fill_color' => $other->id, 'stroke_width' => 0]],
    ]];

    $snapshot = resolve(BaseContentRenderer::class)->previewSnapshot($content);
    $image = imagecreatefromstring($snapshot->png);
    expect(imagecolorat($image, 0, 0))->not->toBe(imagecolorat($image, 3, 0))
        ->and($content->fresh()->finished_render_path)->toBeNull();

    $binary = resolve(DisplayRasterEncoder::class)->encodeIndexed($snapshot->png, $snapshot->palette, ['ink', 'red', 'black'], 0, 1);
    expect($binary)->toBe("\x00\x04\x00\x02\x03\xcc\x00\x33");
    expect(fn (): string => resolve(DisplayRasterEncoder::class)->encodeIndexed($snapshot->png, $snapshot->palette, ['black'], 0, 1))
        ->toThrow(RuntimeException::class, 'The display is missing a required content color.');
});

test('logical colors require confirmation and assigned colors and white cannot be deleted', function (): void {
    $user = User::factory()->create(['permission_admin' => true]);
    $content = Content::factory()->create();
    [$white, $black] = regressionPalette($content);

    $component = Livewire::actingAs($user)->test('pages::logical-colors.index')
        ->call('confirmDeletion', $black->id)
        ->call('delete')
        ->assertHasErrors(['confirmDelete'])
        ->set('confirmDelete', true)
        ->call('delete')
        ->assertHasErrors(['delete'])
        ->call('confirmDeletion', $white->id)
        ->set('confirmDelete', true)
        ->call('delete')
        ->assertHasErrors(['delete']);

    expect(LogicalColor::query()->whereKey([$white->id, $black->id])->count())->toBe(2);
});

test('settings reject removal of a color used by an element', function (): void {
    $user = User::factory()->create(['permission_admin' => true]);
    $content = Content::factory()->create();
    [, $black] = regressionPalette($content);
    $red = LogicalColor::factory()->create(['name' => 'Red', 'reference_hex' => '#FF0000']);
    DB::table('content_logical_color')->insert(['content_id' => $content->id, 'logical_color_id' => $red->id]);
    $content->update(['layout' => ['elements' => [[
        'type' => 'shape', 'settings' => ['fill_color' => $black->id],
    ]]]]);

    Livewire::actingAs($user)->test('pages::contents.settings', ['content' => $content])
        ->set('selectedColorIds', [$red->id])
        ->call('save')
        ->assertHasErrors(['selectedColorIds']);

    $this->assertDatabaseHas('content_logical_color', ['content_id' => $content->id, 'logical_color_id' => $black->id]);
});

test('unfinished elements render a colored placeholder and white label in all previews', function (string $type): void {
    Storage::fake();
    $content = Content::factory()->create(['base_width' => 160, 'base_height' => 80]);
    [, $black] = regressionPalette($content);
    $content->update(['layout' => ['elements' => [[
        'type' => $type, 'x' => 10, 'y' => 10, 'width' => 140, 'height' => 60,
    ]]]]);
    $renderer = resolve(BaseContentRenderer::class);
    $snapshot = $renderer->previewSnapshot($content);
    $image = imagecreatefromstring($snapshot->png);
    $blackIndex = array_search($black->id, array_keys($snapshot->palette), true);
    $indexes = [];
    $whiteLines = [false, false];
    for ($y = 10; $y < 70; $y++) {
        for ($x = 10; $x < 150; $x++) {
            $pixel = imagecolorat($image, $x, $y);
            $indexes[$pixel] = true;
            if ($pixel === 0 && $x >= 27 && $x < 133 && $y >= 27 && $y < 53) {
                $whiteLines[$y < 40 ? 0 : 1] = true;
            }
        }
    }

    expect(imagecolorat($image, 10, 10))->toBe($blackIndex)
        ->and(imagecolorat($image, 11, 10))->toBe(0)
        ->and(imagecolorat($image, 10, 11))->toBe(0)
        ->and(imagecolorat($image, 11, 11))->toBe($blackIndex)
        ->and(imagecolorat($image, 28, 25))->toBe($blackIndex)
        ->and(imagecolorat($image, 29, 25))->toBe($blackIndex)
        ->and(imagecolorat($image, 0, 0))->toBe(0)
        ->and(array_keys($indexes))->toContain(0, $blackIndex)
        ->and($whiteLines)->toBe([true, true]);

    (new GenerateOverviewPreview($content->id, GenerateOverviewPreview::layoutHash($content)))->handle($renderer);
    $overview = imagecreatefromstring(Storage::disk()->get($content->overviewPreviewPath()));
    expect(imagesx($overview))->toBe(100)->and(imagesy($overview))->toBe(50);

    $user = User::factory()->create(['permission_admin' => true]);
    $editor = Livewire::actingAs($user)->test('pages::contents.editor', ['content' => $content])
        ->call('preview')->assertHasNoErrors();
    $store = resolve(PreviewImageStore::class);
    $editorImage = imagecreatefromstring($store->get($content->id, $user->id, $editor->get('renderedPreviewToken')));
    expect(imagecolorat($editorImage, 10, 10) & 0xFFFFFF)->toBe(0);
    $editor->call('displayPreview')->assertHasNoErrors();
    $displayImage = imagecreatefromstring($store->get($content->id, $user->id, $editor->get('renderedPreviewToken')));
    expect(imagecolorat($displayImage, 10, 10))->toBe($blackIndex);
})->with(['calendar', 'weather', 'news', 'chart']);

test('unfinished elements use the closest assigned color when black is unavailable', function (): void {
    $content = Content::factory()->create(['base_width' => 160, 'base_height' => 60, 'layout' => ['elements' => [[
        'type' => 'calendar', 'width' => 160, 'height' => 60,
    ]]]]);
    LogicalColor::factory()->create(['name' => 'white', 'reference_hex' => '#FFFFFF']);
    $red = LogicalColor::factory()->create(['name' => 'red', 'reference_hex' => '#FF0000']);
    $blue = LogicalColor::factory()->create(['name' => 'blue', 'reference_hex' => '#000080']);
    DB::table('content_logical_color')->insert([
        ['content_id' => $content->id, 'logical_color_id' => $red->id],
        ['content_id' => $content->id, 'logical_color_id' => $blue->id],
    ]);

    $snapshot = resolve(BaseContentRenderer::class)->previewSnapshot($content);
    $image = imagecreatefromstring($snapshot->png);
    $index = imagecolorat($image, 0, 0);
    expect(array_keys($snapshot->palette)[$index])->toBe($blue->id)
        ->and(imagecolorat($image, 1, 0))->toBe(0);
    $user = User::factory()->create(['permission_admin' => true]);
    $editor = Livewire::actingAs($user)->test('pages::contents.editor', ['content' => $content])
        ->call('preview')->assertHasNoErrors();
    $editorImage = imagecreatefromstring(resolve(PreviewImageStore::class)->get($content->id, $user->id, $editor->get('renderedPreviewToken')));
    expect(imagecolorat($editorImage, 0, 0) & 0xFFFFFF)->toBe(0x000080)
        ->and(imagecolorat($editorImage, 1, 0) & 0xFFFFFF)->toBe(0xFFFFFF);
    $encoded = resolve(DisplayRasterEncoder::class)->encodeIndexed($snapshot->png, $snapshot->palette, ['red', 'blue'], 0, 1);
    expect(substr($encoded, 0, 5))->toBe(pack('nnC', 160, 60, 2));
});

test('placeholder pixels retain their assigned color identity even when it matches white', function (): void {
    $content = Content::factory()->create(['base_width' => 160, 'base_height' => 60, 'layout' => ['elements' => [[
        'type' => 'news', 'width' => 160, 'height' => 60,
    ]]]]);
    LogicalColor::factory()->create(['name' => 'white', 'reference_hex' => '#FFFFFF']);
    $color = LogicalColor::factory()->create(['name' => 'yellow', 'reference_hex' => '#FFFFFF']);
    DB::table('content_logical_color')->insert(['content_id' => $content->id, 'logical_color_id' => $color->id]);

    $snapshot = resolve(BaseContentRenderer::class)->previewSnapshot($content);
    $image = imagecreatefromstring($snapshot->png);
    $index = array_search($color->id, array_keys($snapshot->palette), true);
    $pixels = [];
    for ($y = 0; $y < 60; $y++) {
        for ($x = 0; $x < 160; $x++) {
            $pixels[imagecolorat($image, $x, $y)] = true;
        }
    }

    expect(imagecolorat($image, 0, 0))->toBe($index)
        ->and(array_keys($pixels))->toContain(0, $index);
});

test('tiny unfinished elements retain their background and disabled elements remain invisible', function (): void {
    $content = Content::factory()->create(['base_width' => 10, 'base_height' => 10, 'layout' => ['elements' => [
        ['type' => 'calendar', 'x' => 0, 'y' => 0, 'width' => 1, 'height' => 1],
        ['type' => 'weather', 'x' => 2, 'y' => 0, 'width' => 1, 'height' => 5],
        ['type' => 'news', 'x' => 4, 'y' => 0, 'width' => 5, 'height' => 1],
        ['type' => 'chart', 'enabled' => false, 'x' => 0, 'y' => 7, 'width' => 10, 'height' => 3],
    ]]]);
    [, $black] = regressionPalette($content);
    $snapshot = resolve(BaseContentRenderer::class)->previewSnapshot($content);
    $image = imagecreatefromstring($snapshot->png);
    $index = array_search($black->id, array_keys($snapshot->palette), true);

    expect(imagecolorat($image, 0, 0))->toBe($index)
        ->and(imagecolorat($image, 2, 0))->toBe($index)
        ->and(imagecolorat($image, 4, 0))->toBe($index)
        ->and(imagecolorat($image, 0, 8))->toBe(0);
});

test('unfinished elements respect rotation and layer order', function (): void {
    $content = Content::factory()->create(['base_width' => 80, 'base_height' => 80]);
    [, $black] = regressionPalette($content);
    $content->update(['layout' => ['elements' => [
        ['type' => 'calendar', 'x' => 40, 'y' => 40, 'width' => 30, 'height' => 20, 'anchor' => 'center', 'rotation' => 90],
        ['type' => 'shape', 'x' => 40, 'y' => 40, 'width' => 5, 'height' => 5, 'settings' => [
            'fill_color' => LogicalColor::query()->where('name', 'White')->value('id'), 'stroke_width' => 0,
        ]],
    ]]]);
    $snapshot = resolve(BaseContentRenderer::class)->previewSnapshot($content);
    $image = imagecreatefromstring($snapshot->png);
    $index = array_search($black->id, array_keys($snapshot->palette), true);

    expect(imagecolorat($image, 31, 26))->toBe(0)
        ->and(imagecolorat($image, 32, 26))->toBe($index)
        ->and(imagecolorat($image, 40, 40))->toBe(0)
        ->and(imagecolorat($image, 25, 40))->toBe(0);
});
