<?php

declare(strict_types=1);

use App\Models\Content;
use App\Models\DisplayApiKey;
use App\Models\Tag;
use App\Models\User;
use App\Policies\ContentPolicy;
use App\Services\Images\ContentImages;
use App\Services\Images\ExternalImages;
use App\Services\Rendering\ContentLayoutRenderer;
use App\Services\Rendering\PreviewImageStore;
use App\Services\Rendering\Raster\RasterPainter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Colors\Profile;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\Format;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageManagerInterface;
use Livewire\Livewire;
use Symfony\Component\HttpKernel\Exception\HttpException;

test('existing contents receive distinct content identifiers during migration', function (): void {
    $previousConnection = DB::getDefaultConnection();
    config(['database.connections.identifier_migration_test' => [
        'driver' => 'sqlite',
        'database' => ':memory:',
        'foreign_key_constraints' => true,
    ]]);
    DB::setDefaultConnection('identifier_migration_test');

    try {
        Schema::create('contents', function (Blueprint $table): void {
            $table->ulid('id')->primary();
        });
        DB::table('contents')->insert([
            ['id' => '01ARZ3NDEKTSV4RRFFQ69G5FAV'],
            ['id' => '01ARZ3NDEKTSV4RRFFQ69G5FAW'],
        ]);

        $migration = require database_path('migrations/2026_12_03_214412_add_content_identifiers_to_contents.php');
        $migration->up();

        expect(DB::table('contents')->orderBy('id')->pluck('content_id')->all())->toBe([1, 2]);
        expect(DB::table('content_identifiers')->count())->toBe(2);
    } finally {
        DB::setDefaultConnection($previousConnection);
        DB::disconnect('identifier_migration_test');
    }
});

test('content identifiers stay reserved after content is deleted', function (): void {
    $first = Content::factory()->create();
    $firstId = $first->content_id;
    $first->delete();

    $second = Content::factory()->create();

    expect($firstId)->toBeInt()->toBeGreaterThan(0)
        ->and($second->content_id)->toBeGreaterThan($firstId);
    $this->assertDatabaseHas('content_identifiers', ['id' => $firstId]);
});

test('assigned setup users see the content identifier', function (): void {
    $user = User::factory()->create(['permission_setup' => true]);
    $content = Content::factory()->create();
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.setup')
        ->assertOk()
        ->assertSee(__('Content ID'))
        ->assertSee((string) $content->content_id);
});

test('create-only user can create content but sees no existing content access', function (): void {
    $user = User::factory()->create([
        'permission_create' => true,
    ]);
    expect($user->is_active)->toBeTrue()
        ->and($user->permission_create)->toBeTrue();
    expect((new ContentPolicy)->create($user))->toBeTrue();

    $this->actingAs($user)
        ->get('/contents')
        ->assertForbidden();

    Livewire::actingAs($user)
        ->test('pages::contents.create')
        ->set('name', 'Entrance display')
        ->set('baseWidth', 800)
        ->set('baseHeight', 480)
        ->call('save')
        ->assertRedirect();

    $content = Content::query()->sole();
    expect($content->name)->toBe('Entrance display')
        ->and($content->allowed_width_min)->toBe(800)
        ->and($content->allowed_height_max)->toBe(480)
        ->and($content->aspect_ratio)->toBe('5:3')
        ->and($content->users()->whereKey($user->id)->exists())->toBeTrue();
});

test('edit user can edit only assigned content', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $assigned = Content::factory()->create();
    $assigned->users()->attach($user);
    $other = Content::factory()->create();
    expect((new ContentPolicy)->update($user, $assigned))->toBeTrue()
        ->and((new ContentPolicy)->update($user, $other))->toBeFalse();

    Livewire::actingAs($user)
        ->test('pages::contents.settings', ['content' => $assigned])
        ->assertOk()
        ->assertSee(route('contents.show', $assigned))
        ->assertSeeHtmlInOrder(['wire:submit="save"', __('Back to content'), 'type="submit"', 'wire:model="name"']);

    Livewire::actingAs($user)
        ->test('pages::contents.settings', ['content' => $other])
        ->assertForbidden();
});

test('content policy enforces active permissions and content assignments', function (): void {
    $policy = new ContentPolicy;
    $content = Content::factory()->create();
    $otherContent = Content::factory()->create();
    $admin = User::factory()->create(['permission_admin' => true]);
    $editor = User::factory()->create(['permission_edit' => true]);
    $deleter = User::factory()->create(['permission_delete' => true]);
    $setupUser = User::factory()->create(['permission_setup' => true]);
    $creator = User::factory()->create(['permission_create' => true]);
    $inactiveEditor = User::factory()->create(['is_active' => false, 'permission_edit' => true]);
    $inactiveCreator = User::factory()->create(['is_active' => false, 'permission_create' => true]);
    $plainUser = User::factory()->create();
    $content->users()->attach([$editor->id, $deleter->id, $setupUser->id]);

    expect($policy->viewAny($admin))->toBeTrue();
    expect($policy->viewAny($editor))->toBeTrue();
    expect($policy->viewAny($deleter))->toBeTrue();
    expect($policy->viewAny($setupUser))->toBeTrue();
    expect($policy->viewAny($plainUser))->toBeFalse();
    expect($policy->view($inactiveEditor, $content))->toBeFalse();
    expect($policy->view($admin, $otherContent))->toBeTrue();
    expect($policy->view($plainUser, $content))->toBeFalse();
    expect($policy->view($editor, $content))->toBeTrue();
    expect($policy->view($editor, $otherContent))->toBeFalse();
    expect($policy->setup($setupUser, $content))->toBeTrue();
    expect($policy->setup($setupUser, $otherContent))->toBeFalse();
    expect($policy->create($admin))->toBeTrue();
    expect($policy->create($creator))->toBeTrue();
    expect($policy->create($inactiveCreator))->toBeFalse();
    expect($policy->update($admin, $otherContent))->toBeTrue();
    expect($policy->update($setupUser, $content))->toBeFalse();
    expect($policy->delete($inactiveEditor, $content))->toBeFalse();
    expect($policy->delete($admin, $otherContent))->toBeTrue();
    expect($policy->delete($deleter, $content))->toBeTrue();
    expect($policy->delete($deleter, $otherContent))->toBeFalse();
    expect($policy->delete($plainUser, $content))->toBeFalse();
});

test('display validation checks a compatible display without changing content settings', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create([
        'base_width' => 800,
        'base_height' => 600,
        'allowed_width_min' => 800,
        'allowed_width_max' => 2000,
        'allowed_height_min' => 450,
        'allowed_height_max' => 1200,
        'aspect_ratio' => '16:9',
        'aspect_ratio_tolerance' => 5,
    ]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.settings', ['content' => $content])
        ->assertSee(__('Check display compatibility'))
        ->assertSee(__('Display validation'))
        ->set('name', 'Unsaved name')
        ->set('allowedWidthMin', 900)
        ->set('displayCheckWidth', 1400)
        ->set('displayCheckHeight', 1000)
        ->call('checkDisplayCompatibility')
        ->assertHasNoErrors()
        ->assertSet('displayCheckResult.compatible', true)
        ->assertSet('displayCheckResult.aspectRatio', '7:5')
        ->assertSet('displayCheckResult.reference', 'base')
        ->assertSet('name', 'Unsaved name')
        ->assertSet('allowedWidthMin', 900)
        ->assertSee('Display OK')
        ->assertSee(__('Required aspect ratio'))
        ->assertSee(__('Accept tolerance'))
        ->assertDontSee('16:9')
        ->assertSee('4:3')
        ->assertSee('5.00%');

    expect($content->refresh()->name)->not->toBe('Unsaved name')
        ->and($content->allowed_width_min)->toBe(800);
});

test('display validation compares physical dimensions in the rotated content orientation', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create([
        'base_width' => 480, 'base_height' => 800,
        'allowed_width_min' => 480, 'allowed_width_max' => 480,
        'allowed_height_min' => 800, 'allowed_height_max' => 800,
        'rotation' => 90,
    ]);
    $content->users()->attach($user);

    Livewire::actingAs($user)->test('pages::contents.settings', ['content' => $content])
        ->assertSet('displayCheckWidth', 800)
        ->assertSet('displayCheckHeight', 480)
        ->call('checkDisplayCompatibility')
        ->assertHasNoErrors()
        ->assertSet('displayCheckResult.compatible', true)
        ->set('rotation', 0)
        ->call('checkDisplayCompatibility')
        ->assertSet('displayCheckResult.compatible', false);
});

test('display validation reports an incompatible display with its aspect ratio deviation', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create([
        'allowed_width_min' => 1,
        'allowed_width_max' => 4000,
        'allowed_height_min' => 1,
        'allowed_height_max' => 4000,
        'aspect_ratio' => '16:9',
        'aspect_ratio_tolerance' => 5,
    ]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.settings', ['content' => $content])
        ->set('displayCheckWidth', 800)
        ->set('displayCheckHeight', 600)
        ->call('checkDisplayCompatibility')
        ->assertHasNoErrors()
        ->assertSet('displayCheckResult.compatible', false)
        ->assertSee('Display not OK')
        ->assertSee(__('Accept tolerance'))
        ->assertSee('5.00%')
        ->assertSee('4:3')
        ->assertSee('5:3')
        ->assertSee('20.00%');
});

test('display validation explains when a dimension exceeds its allowed range despite fitting ratio tolerance', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create([
        'base_width' => 800,
        'base_height' => 480,
        'allowed_width_min' => 800,
        'allowed_width_max' => 800,
        'allowed_height_min' => 480,
        'allowed_height_max' => 480,
        'aspect_ratio_tolerance' => 1,
    ]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.settings', ['content' => $content])
        ->set('displayCheckWidth', 800)
        ->set('displayCheckHeight', 481)
        ->call('checkDisplayCompatibility')
        ->assertHasNoErrors()
        ->assertSet('displayCheckResult.compatible', false)
        ->assertSee('Display not OK')
        ->assertSee(__('Allowed display height'))
        ->assertSee('480 - 480 px')
        ->assertSee(__('Display height too high; max. :max px allowed.', ['max' => 480]))
        ->assertSee('0.21%');
});

test('content settings update and save the aspect ratio from the base content dimensions', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create([
        'base_width' => 800,
        'base_height' => 600,
        'aspect_ratio' => '16:9',
    ]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.settings', ['content' => $content])
        ->assertSee('4:3')
        ->set('baseWidth', 1000)
        ->set('baseHeight', 500)
        ->assertSee('2:1')
        ->call('save')
        ->assertRedirect();

    expect($content->refresh()->aspect_ratio)->toBe('2:1')
        ->and($content->base_width)->toBe(1000)
        ->and($content->base_height)->toBe(500);
});

test('content editor previews and saves form-based elements', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create([
        'layout' => ['theme' => 'paper', 'elements' => []],
    ]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->assertSeeHtmlInOrder([__('Back to content'), __('Settings'), 'wire:click="save"', __('Layout preview')])
        ->call('addElement')
        ->set('elements.0.settings.text', 'Welcome')
        ->set('elements.0.x', 24)
        ->call('preview')
        ->assertHasNoErrors()
        ->assertSee(__('Layout preview'))
        ->call('save')
        ->assertHasNoErrors()
        ->assertNoRedirect();

    expect($content->refresh()->layout['theme'])->toBe('paper')
        ->and($content->layout['elements'][0]['type'])->toBe('text')
        ->and($content->layout['elements'][0]['settings']['text'])->toBe('Welcome')
        ->and($content->layout['elements'][0]['x'])->toBe(24);
});

test('element dithering and image palette settings have defaults, validate, and persist', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    $editor = Livewire::actingAs($user)->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->assertSet('elements.0.settings.dithering', 'none')
        ->call('changeElementType', 0, 'image')
        ->assertSet('elements.0.settings.dithering', 'blue-noise')
        ->assertSet('elements.0.settings.palette_mode', 'all')
        ->set('elements.0.settings.palette_mode', 'single')
        ->call('setImagePaletteColor', 0, 'red')
        ->set('elements.0.settings.dithering', 'invalid')
        ->call('save')
        ->assertHasErrors('elements.0.settings.dithering')
        ->set('elements.0.settings.dithering', 'stucki')
        ->call('save')
        ->assertHasNoErrors();

    expect($content->refresh()->layout['elements'][0]['settings'])
        ->toMatchArray(['dithering' => 'stucki', 'palette_mode' => 'single', 'palette_color' => '#FF0000']);
});

test('content editor previews and saves QR code elements', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'qr')
        ->assertSet('elements.0.width', 160)
        ->assertSet('elements.0.height', 160)
        ->set('elements.0.settings.value', 'https://example.test/display')
        ->assertSee(__('QR code value'))
        ->call('preview')
        ->assertHasNoErrors()
        ->call('save')
        ->assertHasNoErrors()
        ->assertNoRedirect();

    expect($content->refresh()->layout['elements'][0]['type'])->toBe('qr')
        ->and($content->layout['elements'][0]['settings']['value'])->toBe('https://example.test/display');
});

test('content editor previews and saves barcode elements', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'barcode')
        ->set('elements.0.settings.value', '400638133393')
        ->set('elements.0.settings.format', 'ean')
        ->set('elements.0.style.color', '#1267AB')
        ->assertSee(__('Barcode value'))
        ->assertSee(__('Color (HEX)'))
        ->assertDontSee(__('Size'))
        ->assertDontSee(__('Horizontal alignment'))
        ->assertDontSee(__('Bold'))
        ->assertDontSee(__('Italic'))
        ->assertSet('elements.0.settings.show_text', true)
        ->set('elements.0.settings.show_text', false)
        ->call('preview')
        ->assertHasNoErrors()
        ->call('save')
        ->assertHasNoErrors()
        ->assertNoRedirect();

    expect($content->refresh()->layout['elements'][0]['type'])->toBe('barcode')
        ->and($content->layout['elements'][0]['settings']['value'])->toBe('400638133393')
        ->and($content->layout['elements'][0]['settings']['format'])->toBe('ean')
        ->and($content->layout['elements'][0]['style']['color'])->toBe('#1267AB')
        ->and($content->layout['elements'][0]['settings']['show_text'])->toBeFalse();
});

test('content editor rejects invalid barcode values and values that do not fit', function (string $value, string $format, int $width, string $field): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'barcode')
        ->set('elements.0.width', $width)
        ->set('elements.0.settings.value', $value)
        ->set('elements.0.settings.format', $format)
        ->call('preview')
        ->assertHasErrors(["elements.0.settings.$field"]);

    expect($content->refresh()->layout['elements'])->toBe([]);
})->with([
    'invalid EAN check digit' => ['4006381333932', 'ean', 160, 'value'],
    'invalid EAN-8 check digit' => ['96385075', 'ean', 160, 'value'],
    'unsupported Code 128 character' => ["bad\nvalue", 'code128', 160, 'value'],
    'too narrow for Code 128' => ['12345', 'code128', 60, 'value'],
]);

test('content editor converts the previous EAN-13 setting to EAN', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => [[
        'type' => 'barcode',
        'width' => 160,
        'height' => 48,
        'settings' => ['value' => '400638133393', 'format' => 'ean13'],
    ]]]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->assertSet('elements.0.settings.format', 'ean')
        ->assertSet('elements.0.settings.show_text', true)
        ->call('preview')
        ->assertHasNoErrors();
});

test('content editor rejects QR code content above the UTF-8 byte limit', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'qr')
        ->set('elements.0.settings.value', str_repeat('é', 1001))
        ->call('save')
        ->assertHasErrors(['elements.0.settings.value'])
        ->assertSee('QR code content must be valid UTF-8 and no more than 2000 bytes.');

    expect($content->refresh()->layout['elements'])->toBe([]);
});

test('content editor previews and saves QR color and inversion', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'qr')
        ->assertSet('elements.0.settings.color', '#000000')
        ->assertSet('elements.0.settings.inverted', false)
        ->assertSee(__('Color (HEX)'))
        ->assertSee(__('Inverted'))
        ->assertSee(__('Colored or inverted QR codes may not be readable by every scanner. Ensure sufficient contrast and test the code.'))
        ->call('setQrColor', 0, 'red')
        ->assertSet('elements.0.settings.color', '#FF0000')
        ->set('elements.0.settings.color', '#1267AB')
        ->set('elements.0.settings.inverted', true)
        ->set('elements.0.settings.value', 'hello')
        ->call('preview')
        ->assertHasNoErrors()
        ->call('save')
        ->assertHasNoErrors();

    expect($content->refresh()->layout['elements'][0]['settings'])
        ->toMatchArray(['color' => '#1267AB', 'inverted' => true]);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->assertSet('elements.0.settings.color', '#1267AB')
        ->assertSet('elements.0.settings.inverted', true);
});

test('content editor rejects invalid QR appearance settings', function (string $field, mixed $value): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'qr')
        ->set("elements.0.settings.$field", $value)
        ->call('save')
        ->assertHasErrors(["elements.0.settings.$field"]);

    expect($content->refresh()->layout['elements'])->toBe([]);
})->with([
    'invalid color' => ['color', 'not-a-color'],
    'invalid inversion' => ['inverted', 'invalid'],
]);

test('content editor validates structured QR data', function (string $type, array $data, string $field): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'qr')
        ->set('elements.0.settings.qr_type', $type)
        ->set('elements.0.settings.qr_data', $data)
        ->call('preview')
        ->assertHasErrors(["elements.0.settings.$field"]);

    expect($content->refresh()->layout['elements'])->toBe([]);
})->with([
    'invalid URL' => ['url', ['url' => 'not a URL'], 'qr_data.url'],
    'invalid phone' => ['call', ['phone' => 'abc'], 'qr_data.phone'],
    'invalid coordinates' => ['geo', ['latitude' => '91', 'longitude' => '0'], 'qr_data.latitude'],
    'missing name' => ['vcard', [], 'qr_data.first_name'],
    'invalid event order' => ['event', ['title' => 'Meeting', 'start' => '2026-12-02T10:00', 'end' => '2026-12-02T09:00'], 'qr_data.end'],
    'missing Wi-Fi password' => ['wifi', ['ssid' => 'Home', 'security' => 'WPA', 'hidden' => false], 'qr_data.password'],
    'Wi-Fi network name exceeds 32 bytes' => ['wifi', ['ssid' => str_repeat('é', 17), 'security' => 'nopass', 'hidden' => false], 'qr_data.ssid'],
    'invalid type' => ['unknown', [], 'qr_type'],
    'payload too long' => ['event', ['title' => 'Meeting', 'start' => '2026-12-02T09:00', 'end' => '2026-12-02T10:00', 'description' => str_repeat('a', 1980)], 'qr_type'],
]);

test('content editor previews and saves a structured QR code', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'qr')
        ->set('elements.0.settings.qr_type', 'wifi')
        ->set('elements.0.settings.qr_data.ssid', 'Guest')
        ->set('elements.0.settings.qr_data.security', 'nopass')
        ->assertSee(__('Network name (SSID)'))
        ->assertDontSee(__('Password'))
        ->call('preview')
        ->assertHasNoErrors()
        ->call('save')
        ->assertHasNoErrors();

    expect($content->refresh()->layout['elements'][0]['settings']['qr_type'])->toBe('wifi')
        ->and($content->layout['elements'][0]['settings']['qr_data']['ssid'])->toBe('Guest');
});

test('QR editor switches forms without losing entered values', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'qr')
        ->set('elements.0.settings.value', "First line\nSecond line")
        ->set('elements.0.settings.qr_type', 'url')
        ->assertSee(__('URL'))
        ->set('elements.0.settings.qr_data.url', 'https://example.test')
        ->set('elements.0.settings.qr_type', 'vcard')
        ->assertSee(__('First name'))
        ->set('elements.0.settings.qr_type', 'call')
        ->assertSee(__('Phone number'))
        ->set('elements.0.settings.qr_type', 'geo')
        ->assertSee(__('Latitude'))
        ->set('elements.0.settings.qr_type', 'event')
        ->assertSee(__('Event title'))
        ->set('elements.0.settings.qr_type', 'text')
        ->assertSet('elements.0.settings.value', "First line\nSecond line")
        ->set('elements.0.settings.qr_type', 'url')
        ->assertSet('elements.0.settings.qr_data.url', 'https://example.test');
});

test('legacy QR text remains editable and renderable', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => [[
        'type' => 'qr', 'width' => 160, 'height' => 160, 'settings' => ['value' => 'Legacy QR text'],
    ]]]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->assertSet('elements.0.settings.qr_type', 'text')
        ->assertSet('elements.0.settings.value', 'Legacy QR text')
        ->assertSet('elements.0.settings.color', '#000000')
        ->assertSet('elements.0.settings.inverted', false)
        ->call('preview')
        ->assertHasNoErrors();
});

test('content editor reports a QR code that does not fit', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'qr')
        ->set('elements.0.settings.value', 'Hello')
        ->set('elements.0.width', 10)
        ->call('preview')
        ->assertHasErrors(['elements.0.settings.qr_type'])
        ->assertSee('The QR code does not fit within its element. Increase its width and height.');
});

test('editor switches between borderless and bordered previews without changing final preview', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create([
        'base_width' => 60, 'base_height' => 40,
        'layout' => ['elements' => [[
            'type' => 'text', 'x' => 5, 'y' => 5, 'width' => 20, 'height' => 15,
            'settings' => ['text' => ''],
        ]]],
    ]);
    $content->users()->attach($user);
    $images = resolve(PreviewImageStore::class);
    $decoder = resolve(ImageManagerInterface::class);
    $editor = Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->assertSeeHtmlInOrder(['wire:click="preview"', 'wire:click="preview(true)"', 'wire:click="openFinalView"'])
        ->call('preview', true)
        ->assertHasNoErrors();

    $bordered = $decoder->decodeBinary($images->get($content->id, $user->id, $editor->get('renderedPreviewToken')));
    expect($bordered->colorAt(5, 5)->toHex())->toBe('000000');

    $editor->call('preview')->assertHasNoErrors();
    $plain = $decoder->decodeBinary($images->get($content->id, $user->id, $editor->get('renderedPreviewToken')));
    expect($plain->colorAt(5, 5)->toHex())->toBe('ffffff');

    $editor->call('preview', true)->call('openFinalView')->assertHasNoErrors();
    $final = $decoder->decodeBinary($images->get($content->id, $user->id, $editor->get('renderedPreviewToken')));
    expect($final->colorAt(5, 5)->toHex())->toBe('ffffff');
});

test('editor shape guides appear only in the bordered preview', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create([
        'base_width' => 101, 'base_height' => 101,
        'layout' => ['elements' => [[
            'type' => 'shape', 'x' => 10, 'y' => 10, 'width' => 81, 'height' => 81,
            'settings' => ['shape' => 'star', 'inner_radius_ratio' => 0.5, 'stroke_color' => '#FFFFFF', 'fill_color' => '#FFFFFF'],
        ]]],
    ]);
    $content->users()->attach($user);
    $images = resolve(PreviewImageStore::class);
    $decoder = resolve(ImageManagerInterface::class);
    $editor = Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('preview', true)
        ->assertHasNoErrors();

    $bordered = $decoder->decodeBinary($images->get($content->id, $user->id, $editor->get('renderedPreviewToken')));
    expect($bordered->colorAt(50, 10)->toHex())->toBe('ff0000')
        ->and($bordered->colorAt(50, 29)->toHex())->toBe('00ff00');

    $editor->call('openFinalView')->assertHasNoErrors();
    $final = $decoder->decodeBinary($images->get($content->id, $user->id, $editor->get('renderedPreviewToken')));
    expect($final->colorAt(50, 10)->toHex())->toBe('ffffff')
        ->and($final->colorAt(50, 29)->toHex())->toBe('ffffff');
});

test('content editor previews and saves a styled Lucide icon', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'icon')
        ->assertSeeHtmlInOrder([
            __('Size'), __('Color (HEX)'), __('Horizontal alignment'), __('Vertical alignment'),
            __('Lucide icon name'), __('Browse Lucide icons'),
        ])
        ->assertSee('https://lucide.dev/icons/', false)
        ->assertDontSee(__('Font family'))
        ->assertDontSee(__('Bold'))
        ->set('elements.0.settings.icon', 'sun')
        ->set('elements.0.style.font_size', 36)
        ->set('elements.0.style.color', '#FF0000')
        ->set('elements.0.style.align', 'center')
        ->set('elements.0.style.vertical_align', 'middle')
        ->call('preview')
        ->assertHasNoErrors()
        ->call('save')
        ->assertHasNoErrors();

    $element = $content->refresh()->layout['elements'][0];
    expect($element['settings']['icon'])->toBe('sun');
    expect($element['style'])->toMatchArray([
        'font_size' => 36, 'color' => '#FF0000', 'align' => 'center', 'vertical_align' => 'middle',
    ]);
});

test('content editor configures previews and saves shape options', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'shape')
        ->assertDontSee(__('Shape (not ready)'))
        ->assertDontSee(__('Fill color 2'))
        ->set('elements.0.settings.shape', 'star')
        ->set('elements.0.settings.fill_type', 'gradient')
        ->assertSeeHtmlInOrder([
            __('Corners / points'), __('Inner / outer radius ratio'), __('Stroke width'), __('Stroke color'),
            __('Fill'), __('Fill color 1'), __('Fill color 2'), __('Gradient type'), __('Gradient angle (degrees)'),
        ])
        ->assertSee(__('Fill color 2'))
        ->assertSee(__('Corners / points'))
        ->assertSee(__('Inner / outer radius ratio'))
        ->assertDontSee(__('Corner radius (px)'))
        ->set('elements.0.settings.gradient_type', 'radial')
        ->assertSeeHtmlInOrder([
            __('Gradient type'), __('Gradient center X (%)'), __('Gradient center Y (%)'),
        ])
        ->assertDontSee(__('Gradient angle (degrees)'))
        ->set('elements.0.settings.corners', 7)
        ->set('elements.0.settings.inner_radius_ratio', 0.3)
        ->set('elements.0.settings.fill_color_2', '#123456')
        ->call('setShapeColor', 0, 'stroke_color', 'red')
        ->call('preview')
        ->assertHasNoErrors()
        ->call('save')
        ->assertHasNoErrors();

    expect($content->refresh()->layout['elements'][0]['settings'])->toMatchArray([
        'shape' => 'star', 'fill_type' => 'gradient', 'gradient_type' => 'radial',
        'corners' => 7, 'inner_radius_ratio' => 0.3, 'fill_color_2' => '#123456', 'stroke_color' => '#FF0000',
    ]);
});

test('content editor rejects invalid shape options', function (string $field, mixed $value): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'shape')
        ->set('elements.0.settings.shape', 'star')
        ->set('elements.0.settings.fill_type', 'gradient')
        ->set('elements.0.settings.'.$field, $value)
        ->call('save')
        ->assertHasErrors(['elements.0.settings.'.$field]);

    expect($content->refresh()->layout['elements'])->toBe([]);
})->with([
    ['corners', 2], ['inner_radius_ratio', 1], ['fill_color_2', 'invalid'], ['gradient_type', 'other'], ['stroke_width', -1],
]);

test('zero stroke width hides its color and can be previewed and saved', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'shape')
        ->set('elements.0.settings.shape', 'star')
        ->assertSee(__('Stroke color'))
        ->set('elements.0.settings.stroke_color', '')
        ->set('elements.0.settings.stroke_width', '0')
        ->assertDontSee(__('Stroke color'))
        ->call('preview', true)
        ->assertHasNoErrors()
        ->call('save')
        ->assertHasNoErrors()
        ->set('elements.0.settings.stroke_width', 1)
        ->assertSee(__('Stroke color'))
        ->call('save')
        ->assertHasErrors(['elements.0.settings.stroke_color']);

    expect($content->refresh()->layout['elements'][0]['settings']['stroke_width'])->toBe('0');

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->assertSet('elements.0.settings.stroke_width', '0')
        ->assertDontSee(__('Stroke color'))
        ->call('preview', true)
        ->assertHasNoErrors();
});

test('the obsolete shape corner radius is removed when loading and saving a layout', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => [[
        'type' => 'shape', 'settings' => ['shape' => 'rectangle', 'corner_radius' => 12],
    ]]]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->assertDontSee(__('Corner radius (px)'))
        ->call('save')
        ->assertHasNoErrors();

    expect($content->refresh()->layout['elements'][0]['settings'])->not->toHaveKey('corner_radius');
});

test('inactive shape settings do not prevent previewing or saving', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'shape')
        ->set('elements.0.settings.fill_type', 'gradient')
        ->set('elements.0.settings.fill_color_2', '')
        ->set('elements.0.settings.fill_type', 'none')
        ->call('preview')
        ->assertHasNoErrors()
        ->call('save')
        ->assertHasNoErrors();

    expect($content->refresh()->layout['elements'][0]['settings']['fill_type'])->toBe('none');
});

test('content editor rejects invalid Lucide icon names', function (string $name): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'icon')
        ->set('elements.0.settings.icon', $name)
        ->call('preview')
        ->assertHasErrors(['elements.0.settings.icon'])
        ->call('save')
        ->assertHasErrors(['elements.0.settings.icon']);

    expect($content->refresh()->layout['elements'])->toBe([]);
})->with(['', 'not-an-icon', '../home']);

test('legacy home icon elements are normalized to the current Lucide name', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => [[
        'type' => 'icon', 'settings' => ['icon' => 'home'],
    ]]]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->assertSet('elements.0.settings.icon', 'house')
        ->call('preview')
        ->assertHasNoErrors()
        ->call('save')
        ->assertHasNoErrors();

    expect($content->refresh()->layout['elements'][0]['settings']['icon'])->toBe('house');
});

test('content editor previews and saves the text formatting options', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->assertSeeHtmlInOrder([
            __('Element name'),
            __('Type'),
            __('X position'),
            __('Y position'),
            __('Width'),
            __('Height'),
            __('Anchor'),
            __('Rotation (degrees)'),
            __('Enabled'),
            __('Font family'),
            __('Bold'),
            __('Italic'),
            __('Underlined'),
            __('Size'),
            __('Color (HEX)'),
            __('Horizontal alignment'),
            __('Vertical alignment'),
            __('Character spacing (px)'),
            __('Line spacing (px)'),
            __('Maximum lines'),
            __('Wrap text'),
            __('Text'),
        ])
        ->set('elements.0.settings.text', "First line\nSecond line")
        ->call('setLogicalColor', 0, 'red')
        ->assertSet('elements.0.style.color', '#FF0000')
        ->set('elements.0.style.color', '#A1b2C3')
        ->set('elements.0.style.font_family', 'tinos')
        ->set('elements.0.style.underline', true)
        ->set('elements.0.style.align', 'center')
        ->set('elements.0.style.vertical_align', 'middle')
        ->set('elements.0.style.line_spacing', 4)
        ->set('elements.0.style.character_spacing', 0.75)
        ->set('elements.0.style.wrap', true)
        ->set('elements.0.style.max_lines', 2)
        ->call('preview')
        ->assertHasNoErrors()
        ->assertSee(__('Font family'))
        ->assertSee(__('Vertical alignment'))
        ->assertSee(__('Line spacing (px)'))
        ->assertSee(__('Character spacing (px)'))
        ->assertSee(__('Maximum lines'))
        ->assertSee('aria-label="Choose logical color"', false)
        ->assertDontSee(__('Logical color helper'))
        ->assertSee(__('Color (HEX)'))
        ->assertSee('data-flux-input-group', false)
        ->assertSee('wire:click="setLogicalColor(0, \'red\')"', false)
        ->assertSee(__('Red'))
        ->assertDontSee('image-rendering: pixelated', false)
        ->assertSee('preview-image/', false)
        ->set('elements.0.style.wrap', false)
        ->call('preview')
        ->assertSee('preview-image/', false)
        ->set('elements.0.style.wrap', true)
        ->call('preview')
        ->call('save')
        ->assertHasNoErrors()
        ->assertNoRedirect();

    expect($content->refresh()->layout['elements'][0]['style'])->toMatchArray([
        'color' => '#A1b2C3',
        'font_family' => 'tinos',
        'underline' => true,
        'align' => 'center',
        'vertical_align' => 'middle',
        'line_spacing' => 4,
        'character_spacing' => 0.75,
        'wrap' => true,
        'max_lines' => 2,
    ]);
});

test('image editor shows alignment only for applicable display modes', function (string $mode, bool $showsAlignment): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    $editor = Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'image')
        ->set('elements.0.settings.mode', $mode)
        ->assertSeeHtmlInOrder([__('Image display mode'), __('Image source'), __('Image upload')])
        ->assertDontSee(__('Size'))
        ->assertDontSee(__('Color (HEX)'))
        ->assertDontSee(__('Bold'))
        ->assertDontSee(__('Italic'))
        ->assertDontSee('value="scale-down"', false)
        ->assertDontSee('value="crop"', false)
        ->assertDontSee('value="fit"', false);

    if ($showsAlignment) {
        $editor->assertSee(__('Horizontal alignment'))->assertSee(__('Vertical alignment'));
    } else {
        $editor->assertDontSee(__('Horizontal alignment'))->assertDontSee(__('Vertical alignment'));
    }

    $editor->set('elements.0.style.align', 'right')
        ->set('elements.0.style.vertical_align', 'bottom')
        ->call('save')
        ->assertHasNoErrors();

    $saved = $content->refresh()->layout['elements'][0];
    expect($saved['settings']['mode'])->toBe($mode)
        ->and($saved['style']['align'])->toBe('right')
        ->and($saved['style']['vertical_align'])->toBe('bottom');
})->with([
    'fill' => ['fill', false],
    'contain' => ['contain', true],
    'cover' => ['cover', true],
    'none' => ['none', true],
]);

test('legacy image display modes remain editable', function (string $oldMode, string $newMode): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => [[
        'type' => 'image', 'settings' => ['mode' => $oldMode],
    ]]]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->assertSet('elements.0.settings.mode', $newMode)
        ->call('save')
        ->assertHasNoErrors();

    expect($content->refresh()->layout['elements'][0]['settings']['mode'])->toBe($newMode);
})->with([
    'crop' => ['crop', 'cover'],
    'fit' => ['fit', 'contain'],
]);

test('image uploads are normalized stored with their content and rendered after saving', function (): void {
    Storage::fake('local');
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['base_width' => 80, 'base_height' => 60, 'layout' => ['elements' => []]]);
    $content->users()->attach($user);

    $editor = Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'image')
        ->set('imageUploads.0', UploadedFile::fake()->image('photo.jpg', 200, 100))
        ->assertHasNoErrors()
        ->assertSee(__('Save the layout to apply the uploaded image.'))
        ->assertDontSee(__('Save the layout to apply removal.'))
        ->assertDontSee('photo.jpg')
        ->call('preview')
        ->assertHasNoErrors()
        ->call('save')
        ->assertHasNoErrors();

    $path = $content->refresh()->layout['elements'][0]['settings']['asset'];
    Storage::disk('local')->assertExists($path);
    $image = resolve(ImageManagerInterface::class)->decodeBinary(Storage::disk('local')->get($path));
    expect([$image->width(), $image->height()])->toBe([120, 60])
        ->and($editor->get('renderedPreviewToken'))->not->toBeNull();
    expect(fn () => resolve(ContentImages::class)->read('another-content', $path))->toThrow(RuntimeException::class);
});

test('invalid image uploads are rejected without replacing the existing image', function (): void {
    Storage::fake('local');
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    $editor = Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'image')
        ->set('imageUploads.0', UploadedFile::fake()->image('existing.png'));
    $path = $editor->get('elements.0.settings.asset');

    $editor
        ->set('imageUploads.0', UploadedFile::fake()->createWithContent('not-image.txt', '<html>not an image</html>'))
        ->assertHasErrors(['imageUploads.0'])
        ->assertSet('elements.0.settings.asset', $path);
});

test('an oversized upload reports an error and finishes the upload interaction', function (): void {
    Storage::fake('local');
    config(['images.max_bytes' => 1024]);
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'image')
        ->set('imageUploads.0', UploadedFile::fake()->createWithContent('large.png', str_repeat('x', 2048)))
        ->assertHasErrors(['imageUploads.0'])
        ->assertDispatched('upload:finished')
        ->assertSet('elements.0.settings.asset', '');
});

test('a selected image is uploaded to the draft and remains attached when reordering', function (): void {
    Storage::fake('local');
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    $editor = Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'image')
        ->call('addElement')
        ->set('imageUploads.0', UploadedFile::fake()->image('photo.png'))
        ->assertDontSee(__('Discard selected upload'))
        ->assertHasNoErrors()
        ->assertSee(__('Save the layout to apply the uploaded image.'))
        ->call('moveElementDown', 0)
        ->assertSet('elements.1.type', 'image')
        ->assertSet('imageChangeNotices.1', 'uploaded')
        ->call('save')
        ->assertHasNoErrors();

    expect($content->refresh()->layout['elements'][1]['settings']['asset'])->toBe($editor->get('elements.1.settings.asset'));
    $editor->assertDontSee(__('Save the layout to apply the uploaded image.'));
});

test('uploaded images can be inspected and removed from the draft without deleting saved assets', function (): void {
    Storage::fake('local');
    $user = User::factory()->create(['permission_edit' => true]);
    $other = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);
    $editor = Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'image')
        ->set('imageUploads.0', UploadedFile::fake()->image('photo.png'))
        ->assertSee(__('Uploaded image'))
        ->assertDontSee(__('Save the layout to apply removal.'))
        ->assertSee('wire:click="deleteImage(0)"', false)
        ->call('save');
    $path = $editor->get('elements.0.settings.asset');
    $url = route('contents.uploaded-image', ['content' => $content, 'asset' => basename($path, '.png')]);

    auth()->logout();
    $this->get($url)->assertRedirect(route('login'));
    $this->actingAs($user)->get($url)->assertOk()->assertHeader('Content-Type', 'image/png');
    $this->get(route('contents.uploaded-image', ['content' => $content, 'asset' => 'invalid']))->assertNotFound();
    $this->actingAs($other)->get($url)->assertForbidden();

    $this->actingAs($user);
    $editor->call('deleteImage', 0)->assertSet('elements.0.settings.asset', '')
        ->assertSee(__('Save the layout to apply removal.'))
        ->assertDontSee(__('Save the layout to apply the uploaded image.'));
    expect($content->refresh()->layout['elements'][0]['settings']['asset'])->toBe($path);
    Storage::disk('local')->assertExists($path);
    $editor->call('save')->assertHasNoErrors();
    $editor->assertDontSee(__('Save the layout to apply removal.'));
    expect($content->refresh()->layout['elements'][0]['settings']['asset'])->toBe('');
    Storage::disk('local')->assertExists($path);
});

test('requesting a missing uploaded image reports the error and returns not found', function (): void {
    Storage::fake('local');
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create();
    $content->users()->attach($user);
    Log::spy();

    $this->actingAs($user)->get(route('contents.uploaded-image', ['content' => $content, 'asset' => (string) Str::uuid()]))
        ->assertNotFound();

    Log::shouldHaveReceived('error')->once();
});

test('image change notices remain attached to their elements across final view and reordering', function (): void {
    Storage::fake('local');
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'image')
        ->set('imageUploads.0', UploadedFile::fake()->image('photo.png'))
        ->call('addElement')
        ->call('moveElementDown', 0)
        ->call('openFinalView')
        ->assertRedirect(route('contents.preview', $content));

    Livewire::actingAs($user)->test('pages::contents.preview', ['content' => $content])
        ->call('backToEditor');
    Livewire::actingAs($user)->test('pages::contents.editor', ['content' => $content])
        ->assertSet('imageChangeNotices.1', 'uploaded')
        ->assertSee(__('Save the layout to apply the uploaded image.'))
        ->call('deleteImage', 1)
        ->call('deleteElement', 0)
        ->assertSet('imageChangeNotices.0', 'removed')
        ->assertSee(__('Save the layout to apply removal.'));
});

test('missing images appear only in the editor preview and survive a final view round trip', function (string $source, string $url, string $warning): void {
    Http::preventStrayRequests();
    Http::fake(['http://8.8.8.8/unavailable' => Http::response('', 503)]);
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create([
        'base_width' => 40, 'base_height' => 30,
        'layout' => ['elements' => [[
            'type' => 'image', 'x' => 5, 'y' => 5, 'width' => 20, 'height' => 20,
            'settings' => ['source_type' => $source, 'url' => $url],
        ]]],
    ]);
    $content->users()->attach($user);
    $store = resolve(PreviewImageStore::class);
    $decoder = resolve(ImageManagerInterface::class);
    $editor = Livewire::actingAs($user)->test('pages::contents.editor', ['content' => $content])
        ->call('preview')->assertSee($warning);
    $editorToken = $editor->get('renderedPreviewToken');
    $preview = $decoder->decodeBinary($store->get($content->id, $user->id, $editorToken));
    expect($preview->colorAt(6, 8)->toHex())->not->toBe('ffffff');

    $editor->call('openFinalView')->assertRedirect(route('contents.preview', $content));
    $final = Livewire::actingAs($user)->test('pages::contents.preview', ['content' => $content])
        ->assertOk()->assertDontSee($warning)->assertNotSet('editorPreviewWarnings', []);
    $output = $decoder->decodeBinary($store->get($content->id, $user->id, $final->get('imageToken')));
    expect($output->colorAt(6, 8)->toHex())->toBe('ffffff');

    $final->call('backToEditor');
    Livewire::actingAs($user)->test('pages::contents.editor', ['content' => $content])
        ->assertSet('renderedPreviewToken', $editorToken)
        ->assertSee($warning);
})->with([
    'no upload' => ['upload', '', 'No image source has been selected.'],
    'no URL' => ['url', '', 'No image source has been selected.'],
    'failed URL' => ['url', 'http://8.8.8.8/unavailable', 'server returned an error'],
]);

test('editor image preview retains the last good external image on refresh failure', function (): void {
    Http::preventStrayRequests();
    $url = 'http://8.8.8.8/stale-image';
    $painter = resolve(RasterPainter::class);
    $image = $painter->canvas(20, 20, false);
    $painter->shape($image, 'rectangle', '#FF0000', '#FF0000', 0, []);
    Http::fake([$url => Http::sequence()->push($image->png())->push('', 503)]);
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create([
        'base_width' => 40, 'base_height' => 30,
        'layout' => ['elements' => [[
            'type' => 'image', 'width' => 20, 'height' => 20,
            'settings' => ['source_type' => 'url', 'url' => $url],
        ]]],
    ]);
    $content->users()->attach($user);
    $editor = Livewire::actingAs($user)->test('pages::contents.editor', ['content' => $content])
        ->call('preview')->assertHasNoErrors();
    $key = 'external-image:'.hash('sha256', $url.':40:30');
    $cached = Cache::get($key);
    $cached['checked_at'] = time() - 3601;
    Cache::forever($key, $cached);

    $editor->call('preview')->assertSee('server returned an error')->assertSet('previewHasMissingImages', false);
    $png = resolve(PreviewImageStore::class)->get($content->id, $user->id, $editor->get('renderedPreviewToken'));
    expect(resolve(ImageManagerInterface::class)->decodeBinary($png)->colorAt(10, 10)->toHex())->toBe('ff0000');
});

test('external images are fetched and cached while unsafe redirects are refused', function (): void {
    Http::preventStrayRequests();
    Cache::flush();
    $file = UploadedFile::fake()->image('source.png', 10, 10);
    $bytes = file_get_contents($file->getRealPath());
    Http::fake([
        'http://8.8.8.8/image' => Http::response($bytes),
        'http://8.8.8.8/redirect' => Http::response('', 302, ['Location' => 'http://127.0.0.1/private']),
    ]);

    $images = resolve(ExternalImages::class);
    $first = $images->get('http://8.8.8.8/image', 80, 60);
    $second = $images->get('http://8.8.8.8/image', 80, 60);
    $unsafe = $images->get('http://8.8.8.8/redirect', 80, 60);

    expect($first['image'])->toStartWith("\x89PNG")
        ->and($second['image'])->toBe($first['image'])
        ->and($unsafe['image'])->toBeNull()
        ->and($unsafe['warning'])->toContain('non-public');
    Http::assertSentCount(2);
});

test('external images reject non-public addresses without making requests', function (string $url): void {
    Http::preventStrayRequests();
    Http::fake();

    $result = resolve(ExternalImages::class)->get($url, 80, 60);

    expect($result['image'])->toBeNull()->and($result['warning'])->not->toBeNull();
    Http::assertNothingSent();
})->with([
    'localhost' => 'http://127.0.0.1/image',
    'link local' => 'http://169.254.169.254/image',
    'carrier NAT' => 'http://100.64.0.1/image',
    'mapped IPv6' => 'http://[::ffff:127.0.0.1]/image',
]);

test('external image failures use the last good image and show a warning', function (): void {
    Http::preventStrayRequests();
    $url = 'http://8.8.8.8/image';
    $file = UploadedFile::fake()->image('source.png', 10, 10);
    $bytes = file_get_contents($file->getRealPath());
    Http::fake([$url => Http::sequence()->push($bytes)->push('unavailable', 503)]);
    $images = resolve(ExternalImages::class);
    $first = $images->get($url, 80, 60);
    $key = 'external-image:'.hash('sha256', $url.':80:60');
    $cached = Cache::get($key);
    $cached['checked_at'] = time() - 3601;
    Cache::forever($key, $cached);
    $result = $images->get($url, 80, 60);

    expect($result['image'])->toBe($first['image'])
        ->and($result['warning'])->toContain('server returned an error');
});

test('external images revalidate a cached image with its ETag', function (): void {
    Http::preventStrayRequests();
    $url = 'http://8.8.8.8/revalidated';
    $file = UploadedFile::fake()->image('source.png', 10, 10);
    $bytes = file_get_contents($file->getRealPath());
    Http::fake([$url => Http::sequence()->push($bytes, 200, ['ETag' => '"version-1"'])->push('', 304)]);
    $images = resolve(ExternalImages::class);
    $first = $images->get($url, 80, 60);
    $key = 'external-image:'.hash('sha256', $url.':80:60');
    $cached = Cache::get($key);
    $cached['checked_at'] = time() - 3601;
    Cache::forever($key, $cached);

    $second = $images->get($url, 80, 60);

    expect($second['image'])->toBe($first['image'])->and($second['warning'])->toBeNull();
    Http::assertSent(fn ($request) => $request->hasHeader('If-None-Match', '"version-1"'));
});

test('external image refresh replaces cached chunks and uses Last-Modified', function (): void {
    Http::preventStrayRequests();
    $url = 'http://8.8.8.8/changed-image';
    $painter = resolve(RasterPainter::class);
    $firstImage = $painter->canvas(10, 10, false);
    $secondImage = $painter->canvas(10, 10, false);
    $painter->shape($secondImage, 'rectangle', '#FF0000', '#FF0000', 0, []);
    $modified = 'Wed, 21 Oct 2015 07:28:00 GMT';
    Http::fake([$url => Http::sequence()->push($firstImage->png(), 200, ['Last-Modified' => $modified])->push($secondImage->png())]);
    $images = resolve(ExternalImages::class);
    $first = $images->get($url, 80, 60);
    $key = 'external-image:'.hash('sha256', $url.':80:60');
    $cached = Cache::get($key);
    $oldChunkKey = "$key:{$cached['version']}:0";
    $cached['checked_at'] = time() - 3601;
    Cache::forever($key, $cached);

    $second = $images->get($url, 80, 60);

    expect($second['image'])->not->toBe($first['image'])
        ->and(Cache::has($oldChunkKey))->toBeFalse();
    Http::assertSent(fn ($request) => $request->hasHeader('If-Modified-Since', $modified));
});

test('damaged external image cache is rejected and reported before refresh', function (bool $missing): void {
    Http::preventStrayRequests();
    $url = 'http://8.8.8.8/damaged-cache';
    Http::fake([$url => Http::response('', 503)]);
    $key = 'external-image:'.hash('sha256', $url.':80:60');
    $version = hash('sha256', 'expected-image');
    Cache::forever($key, ['version' => $version, 'parts' => 1, 'checked_at' => time()]);
    if (! $missing) {
        Cache::forever("$key:$version:0", base64_encode('wrong-image'));
    }
    Log::spy();

    $result = resolve(ExternalImages::class)->get($url, 80, 60);

    expect($result['image'])->toBeNull()->and($result['warning'])->toContain('server returned an error');
    Log::shouldHaveReceived('warning')->with($missing ? 'The cached external image is incomplete.' : 'The cached external image is invalid.')->once();
    Http::assertSentCount(1);
})->with([true, false]);

test('external image redirects are limited and malformed locations are rejected', function (string $location, string $warning): void {
    Http::preventStrayRequests();
    $url = 'http://8.8.8.8/redirect-loop';
    Http::fake([$url => Http::response('', 302, ['Location' => $location])]);

    $result = resolve(ExternalImages::class)->get($url, 80, 60);

    expect($result['image'])->toBeNull()->and($result['warning'])->toContain($warning);
})->with([
    'loop' => ['/redirect-loop', 'too many redirects'],
    'invalid port' => ['http://example.com:999999/image', 'redirect is invalid'],
]);

test('external images permit public IPv6 addresses', function (): void {
    Http::preventStrayRequests();
    $url = 'http://[2001:4860:4860::8888]/image';
    $file = UploadedFile::fake()->image('source.png', 10, 10);
    Http::fake([$url => Http::response(file_get_contents($file->getRealPath()))]);
    $images = resolve(ExternalImages::class);

    $public = $images->get($url, 80, 60);

    expect($public['image'])->toStartWith("\x89PNG");
    Http::assertSentCount(1);
});

test('external images refuse localhost when DNS resolves it to a private address', function (): void {
    Http::preventStrayRequests();

    $result = resolve(ExternalImages::class)->get('http://localhost/image', 80, 60);

    expect($result['image'])->toBeNull();
    expect($result['warning'])->toContain('non-public');
    Http::assertNothingSent();
});

test('external image downloads are stopped when the size limit is exceeded', function (bool $knownTotal): void {
    Http::preventStrayRequests();
    $url = 'http://8.8.8.8/large-image';
    $called = false;
    $limit = config()->integer('images.max_bytes');
    Http::fake([$url => function ($request, array $options) use (&$called, $knownTotal, $limit) {
        $called = true;
        $options['progress']($knownTotal ? $limit + 1 : 0, $knownTotal ? 0 : $limit + 1);

        return Http::response();
    }]);

    $result = resolve(ExternalImages::class)->get($url, 80, 60);

    expect($called)->toBeTrue();
    expect($result['image'])->toBeNull();
    expect($result['warning'])->toBe('The image exceeds the maximum size.');
})->with([true, false]);

test('image normalization rejects damaged GIF structures and decoder errors', function (): void {
    $images = resolve(ContentImages::class);
    $gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7', true);
    $frame = strpos($gif, "\x2c", 19);
    $file = UploadedFile::fake()->image('source.png', 10, 10);
    $png = file_get_contents($file->getRealPath());

    expect($images->normalize($gif, 80, 60))->toStartWith("\x89PNG")
        ->and(fn () => $images->normalize(substr_replace($gif, "\0", $frame, 1), 80, 60))
        ->toThrow(RuntimeException::class, 'The image could not be decoded.')
        ->and(fn () => $images->normalize(substr($gif, 0, -1), 80, 60))
        ->toThrow(RuntimeException::class, 'The image could not be decoded.')
        ->and(fn () => $images->normalize(substr($png, 0, 40), 80, 60))
        ->toThrow(RuntimeException::class, 'The image could not be decoded.');
});

test('AVIF animation tracks are rejected with extended and open-ended box sizes', function (string $box): void {
    $image = resolve(ImageManagerInterface::class)->createImage(10, 10);
    if (! $image->driver()->supports(Format::AVIF)) {
        test()->markTestSkipped('The configured image driver does not support AVIF.');
    }
    $avif = (string) $image->encodeUsingFormat(Format::AVIF);

    expect(fn () => resolve(ContentImages::class)->normalize($avif.$box, 80, 60))
        ->toThrow(RuntimeException::class, 'Animated images are not supported.');
})->with([
    'extended' => [pack('N', 1).'moov'.pack('NN', 0, 16)],
    'open ended' => [pack('N', 0).'moov'],
]);

test('animated GIF and PNG images are rejected', function (): void {
    $images = resolve(ContentImages::class);
    $gif = base64_decode('R0lGODlhAQABAIAAAAAAAP///yH5BAEAAAAALAAAAAABAAEAAAIBRAA7', true);
    $frame = strpos($gif, "\x2c", 19);
    $animatedGif = substr($gif, 0, -1).substr($gif, $frame, -1)."\x3b";
    $file = UploadedFile::fake()->image('source.png', 10, 10);
    $png = file_get_contents($file->getRealPath());
    $chunkData = pack('NN', 2, 0);
    $chunk = pack('N', strlen($chunkData)).'acTL'.$chunkData.pack('N', crc32('acTL'.$chunkData));
    $animatedPng = substr($png, 0, 33).$chunk.substr($png, 33);

    expect(fn () => $images->normalize($animatedGif, 80, 60))->toThrow(RuntimeException::class, 'Animated images are not supported.')
        ->and(fn () => $images->normalize($animatedPng, 80, 60))->toThrow(RuntimeException::class, 'Animated images are not supported.');
});

test('image dimensions are checked before decoding', function (): void {
    $file = UploadedFile::fake()->image('source.png', 10, 10);
    $png = file_get_contents($file->getRealPath());
    $oversized = substr_replace($png, pack('N', 20001), 16, 4);
    config(['images.max_pixels' => 99]);
    $images = resolve(ContentImages::class);

    expect(fn () => $images->normalize($png, 80, 60))->toThrow(RuntimeException::class, 'The image dimensions exceed the permitted limit.')
        ->and(fn () => $images->normalize($oversized, 80, 60))->toThrow(RuntimeException::class, 'The image dimensions exceed the permitted limit.');
});

test('AVIF images use the configured driver and reject animation tracks', function (): void {
    $image = resolve(ImageManagerInterface::class)->createImage(10, 10);
    if (! $image->driver()->supports(Format::AVIF)) {
        test()->markTestSkipped('The configured image driver does not support AVIF.');
    }
    $avif = (string) $image->fill('#ff0000')->encodeUsingFormat(Format::AVIF);
    $images = resolve(ContentImages::class);

    $png = $images->normalize($avif, 80, 60);
    $decoded = resolve(ImageManagerInterface::class)->decodeBinary($png);

    expect([$decoded->width(), $decoded->height()])->toBe([10, 10])
        ->and(fn () => $images->normalize($avif.pack('N', 8).'moov', 80, 60))->toThrow(RuntimeException::class, 'Animated images are not supported.')
        ->and(fn () => $images->normalize(substr_replace($avif, 'avis', 8, 4), 80, 60))->toThrow(RuntimeException::class, 'Animated images are not supported.');
});

test('image normalization preserves transparency and applies the upload scaling formula', function (int $width, int $height, int $expectedWidth, int $expectedHeight): void {
    $painter = resolve(RasterPainter::class);
    $source = $painter->canvas($width, $height, true);
    $red = $painter->canvas(intdiv($width, 2), $height, true);
    $painter->shape($red, 'rectangle', '#FF0000', '#FF0000', 0, []);
    $source->insert($red, 0, 0);

    $png = resolve(ContentImages::class)->normalize($source->png(), 80, 60);
    $image = resolve(ImageManagerInterface::class)->decodeBinary($png);

    expect([$image->width(), $image->height()])->toBe([$expectedWidth, $expectedHeight])
        ->and($image->colorAt(1, 1)->toHex())->toBe('ff0000')
        ->and($image->colorAt($expectedWidth - 2, 1)->isClear())->toBeTrue();
})->with([[200, 100, 120, 60], [20, 10, 20, 10]]);

test('image normalization applies EXIF orientation and removes metadata', function (): void {
    $file = UploadedFile::fake()->image('photo.jpg', 30, 10);
    $jpeg = file_get_contents($file->getRealPath());
    $exif = "Exif\0\0II\x2A\x00\x08\x00\x00\x00\x01\x00\x12\x01\x03\x00\x01\x00\x00\x00\x06\x00\x00\x00\x00\x00\x00\x00";
    $jpeg = substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);

    $png = resolve(ContentImages::class)->normalize($jpeg, 80, 80);
    $image = resolve(ImageManagerInterface::class)->decodeBinary($png);

    expect([$image->width(), $image->height()])->toBe([10, 30])
        ->and($png)->not->toContain('Exif');
});

test('embedded color profiles are ignored and removed during normalization', function (): void {
    $file = UploadedFile::fake()->image('photo.jpg', 10, 10);
    $jpeg = file_get_contents($file->getRealPath());
    $profile = "ICC_PROFILE\0\x01\x01".'test profile';
    $withProfile = substr($jpeg, 0, 2)."\xFF\xE2".pack('n', strlen($profile) + 2).$profile.substr($jpeg, 2);
    $images = resolve(ContentImages::class);

    $png = $images->normalize($withProfile, 80, 60);

    expect($png)->toBe($images->normalize($jpeg, 80, 60))
        ->and($png)->not->toContain('iCCP');
});

test('normalization removes embedded color profiles with the optional Imagick driver', function (): void {
    $profilePath = '/usr/share/color/icc/ghostscript/srgb.icc';
    if (! extension_loaded('imagick') || ! is_file($profilePath)) {
        test()->markTestSkipped('Optional Imagick or test color profile is unavailable.');
    }
    $manager = ImageManager::usingDriver(ImagickDriver::class);
    app()->instance(ImageManagerInterface::class, $manager);
    $image = $manager->createImage(10, 10)->fill('red')->setProfile(Profile::fromPath($profilePath));
    $source = (string) $image->encodeUsingFormat(Format::PNG);

    $png = resolve(ContentImages::class)->normalize($source, 80, 60);

    expect($source)->toContain('iCCP')
        ->and($png)->not->toContain('iCCP')
        ->and($manager->decodeBinary($png)->colorAt(5, 5)->toHex())->toBe('ff0000');
});

test('switching image sources replaces the upload field and retains the URL', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'image')
        ->assertSeeHtml('wire:key="image-source-fields-0-upload"')
        ->set('elements.0.settings.source_type', 'url')
        ->assertSeeHtml('wire:key="image-source-fields-0-url"')
        ->assertSee(__('Direct image URL'))
        ->assertDontSee('wire:model="imageUploads.0"', false)
        ->set('elements.0.settings.url', 'https://example.com/image.png')
        ->set('elements.0.settings.source_type', 'upload')
        ->assertSeeHtml('wire:key="image-source-fields-0-upload"')
        ->assertSee(__('Image upload'))
        ->set('elements.0.settings.source_type', 'url')
        ->assertSet('elements.0.settings.url', 'https://example.com/image.png');
});

test('the editor saves and previews a direct image URL', function (): void {
    Http::preventStrayRequests();
    $url = 'http://8.8.8.8/editor-image';
    $file = UploadedFile::fake()->image('source.png', 10, 10);
    Http::fake([$url => Http::response(file_get_contents($file->getRealPath()))]);
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'image')
        ->set('elements.0.settings.source_type', 'url')
        ->assertSee(__('Direct image URL'))
        ->set('elements.0.settings.url', $url)
        ->call('preview')
        ->assertHasNoErrors()
        ->call('save')
        ->assertHasNoErrors();

    expect($content->refresh()->layout['elements'][0]['settings']['url'])->toBe($url);
    Http::assertSentCount(1);
});

test('a failed image URL leaves the preview available and displays guidance', function (): void {
    Http::preventStrayRequests();
    $url = 'http://8.8.8.8/page';
    Http::fake([$url => Http::response('<html>Not an image</html>')]);
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'image')
        ->set('elements.0.settings.source_type', 'url')
        ->set('elements.0.settings.url', $url)
        ->call('preview')
        ->assertHasErrors(['preview'])
        ->assertSee('Use a direct image URL')
        ->assertSee('preview-image/', false);

    Http::assertSentCount(1);
});

test('save as new requires a preview without missing images', function (): void {
    $user = User::factory()->create(['permission_edit' => true, 'permission_create' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'image')
        ->call('preview')
        ->call('saveAsNew')
        ->assertHasErrors(['preview'])
        ->assertSee(__('Resolve missing images before saving as new.'))
        ->assertNoRedirect();

    expect(Content::query()->count())->toBe(1);
});

test('duplicating content copies uploaded image assets independently', function (): void {
    Storage::fake('local');
    $admin = User::factory()->create(['permission_admin' => true, 'permission_create' => true]);
    $original = Content::factory()->create(['layout' => ['elements' => []]]);
    $file = UploadedFile::fake()->image('source.png', 10, 10);
    $path = resolve(ContentImages::class)->store($original->id, file_get_contents($file->getRealPath()));
    $original->layout = ['elements' => [['type' => 'image', 'settings' => ['asset' => $path]]]];
    $original->save();

    Livewire::actingAs($admin)
        ->test('pages::contents.show', ['content' => $original])
        ->call('duplicate')
        ->assertRedirect();

    $copy = Content::query()->whereKeyNot($original->id)->sole();
    $copyPath = $copy->layout['elements'][0]['settings']['asset'];
    expect($copyPath)->not->toBe($path)
        ->and(Storage::disk('local')->get($copyPath))->toBe(Storage::disk('local')->get($path));
    Storage::disk('local')->assertExists($copyPath);
});

test('save as new copies images from the current draft', function (): void {
    Storage::fake('local');
    $user = User::factory()->create(['permission_edit' => true, 'permission_create' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'image')
        ->set('imageUploads.0', UploadedFile::fake()->image('photo.png', 10, 10))
        ->call('preview')
        ->set('newContentName', 'Independent copy')
        ->call('saveAsNew')
        ->assertHasNoErrors()
        ->assertRedirect();

    $copy = Content::query()->where('name', 'Independent copy')->sole();
    $copyPath = $copy->layout['elements'][0]['settings']['asset'];
    expect($copyPath)->toStartWith('content-images/'.$copy->id.'/');
    Storage::disk('local')->assertExists($copyPath);
});

test('date and time elements expose text styling and save custom formatting', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'datetime')
        ->assertSeeHtmlInOrder([
            __('Font family'), __('Bold'), __('Italic'), __('Underlined'),
            __('Size'), __('Color (HEX)'), __('Horizontal alignment'),
            __('Vertical alignment'), __('Date/time value'), __('Format'), __('Prefix'), __('Suffix'),
        ])
        ->assertDontSee(__('Wrap text'))
        ->call('changeDateTimeValue', 0, 'time')
        ->assertSet('elements.0.settings.date_time_format', 'H:i')
        ->assertSee('16:05:09')
        ->call('changeDateTimeValue', 0, 'custom')
        ->assertSee(__('PHP date format'))
        ->set('elements.0.settings.date_time_format', 'D, d.m.Y H:i')
        ->set('elements.0.settings.prefix', 'Before: ')
        ->set('elements.0.settings.suffix', ' end')
        ->set('elements.0.style.font_family', 'tinos')
        ->set('elements.0.style.bold', true)
        ->set('elements.0.style.italic', true)
        ->set('elements.0.style.underline', true)
        ->set('elements.0.style.font_size', 18)
        ->set('elements.0.style.color', '#FF0000')
        ->set('elements.0.style.align', 'right')
        ->set('elements.0.style.vertical_align', 'bottom')
        ->call('preview')
        ->assertHasNoErrors()
        ->call('save')
        ->assertHasNoErrors()
        ->assertNoRedirect();

    $element = $content->refresh()->layout['elements'][0];
    expect($element['settings'])->toMatchArray([
        'date_time_value' => 'custom', 'date_time_format' => 'D, d.m.Y H:i',
        'prefix' => 'Before: ', 'suffix' => ' end',
    ])->and($element['style'])->toMatchArray([
        'font_family' => 'tinos', 'bold' => true, 'italic' => true, 'underline' => true,
        'font_size' => 18, 'color' => '#FF0000', 'align' => 'right', 'vertical_align' => 'bottom',
    ]);
});

test('changing date and time rejects malformed element settings', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    $editor = Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'datetime');
    $editor->instance()->elements[0]['settings'] = 'invalid';

    expect(fn () => $editor->instance()->changeDateTimeValue(0, 'time'))
        ->toThrow(HttpException::class, 'Element settings must be an array.');
});

test('custom date and time format links to PHP documentation', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'datetime')
        ->assertDontSee('https://www.php.net/manual/en/datetime.format.php')
        ->call('changeDateTimeValue', 0, 'custom')
        ->assertSeeHtmlInOrder([
            'href="https://www.php.net/manual/en/datetime.format.php"',
            __('PHP date format'),
            '</a>',
        ]);
});

test('date and time preset formats show examples and save the selected format', function (string $value, string $format, array $examples): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => []]]);
    $content->users()->attach($user);

    $editor = Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'datetime')
        ->call('changeDateTimeValue', 0, $value)
        ->assertSee(__('Format (examples)'));

    foreach ($examples as $example) {
        $editor->assertSeeHtml('>'.$example.'</option>');
    }

    $editor->set('elements.0.settings.date_time_format', $format)
        ->call('save')
        ->assertHasNoErrors();

    expect($content->refresh()->layout['elements'][0]['settings']['date_time_format'])->toBe($format);
})->with([
    'weekday' => ['weekday', 'D', ['Tuesday', 'Tue']],
    'date' => ['date', 'd.m.Y', ['2026-07-14', '14.07.2026', '07/14/2026', '14/07/2026']],
    'time' => ['time', 'g:i A', ['16:05', '16:05:09', '4:05 PM', '4:05:09 PM']],
    'date and time' => ['datetime', 'm/d/Y g:i A', ['2026-07-14 16:05', '2026-07-14 16:05:09', '14.07.2026 16:05', '07/14/2026 4:05 PM']],
]);

test('month name presets can be selected saved and rendered', function (string $category, string $format, string $example, string $language, string $expected): void {
    config(['app.timezone' => 'UTC']);
    $this->travelTo(Date::parse('2026-03-02 16:05:09', 'UTC'));
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create([
        'language' => $language, 'base_width' => 500, 'base_height' => 80, 'layout' => ['elements' => []],
    ]);
    $content->users()->attach($user);

    $editor = Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'datetime')
        ->call('changeDateTimeValue', 0, $category)
        ->assertSeeHtml('>'.$example.'</option>')
        ->set('elements.0.settings.date_time_format', $format)
        ->set('elements.0.width', 500)
        ->call('preview')
        ->assertHasNoErrors();
    $elements = $editor->get('elements');
    $elements[0]['type'] = 'text';
    $elements[0]['settings'] = ['text' => $expected];
    $png = resolve(ContentLayoutRenderer::class)->render($elements, 500, 80);

    expect(resolve(PreviewImageStore::class)->get($content->id, $user->id, $editor->get('renderedPreviewToken')))->toBe($png);

    $editor->call('save')->assertHasNoErrors();
    expect($content->refresh()->layout['elements'][0]['settings']['date_time_format'])->toBe($format);
})->with([
    'Austrian date' => ['date', 'j. F Y', '14. July 2026', 'de', '2. März 2026'],
    'US date' => ['date', 'F j, Y', 'July 14, 2026', 'en', 'March 2, 2026'],
    'Austrian date and time' => ['datetime', 'j. F Y H:i', '14. July 2026 16:05', 'de', '2. März 2026 16:05'],
    'US date and time' => ['datetime', 'F j, Y g:i A', 'July 14, 2026 4:05 PM', 'en', 'March 2, 2026 4:05 PM'],
    'Austrian long date' => ['date', 'l, j. F Y', 'Tuesday, 14. July 2026', 'de', 'Montag, 2. März 2026'],
    'US long date' => ['date', 'l, F j, Y', 'Tuesday, July 14, 2026', 'en', 'Monday, March 2, 2026'],
    'Austrian long date and time' => ['datetime', 'l, j. F Y H:i', 'Tuesday, 14. July 2026 16:05', 'de', 'Montag, 2. März 2026 16:05'],
    'US long date and time' => ['datetime', 'l, F j, Y g:i A', 'Tuesday, July 14, 2026 4:05 PM', 'en', 'Monday, March 2, 2026 4:05 PM'],
]);

test('British month name presets remain usable for existing elements but are not offered for new elements', function (string $category, string $format, string $example, string $expected): void {
    config(['app.timezone' => 'UTC']);
    $this->travelTo(Date::parse('2026-03-02 16:05:09', 'UTC'));
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create([
        'base_width' => 500, 'base_height' => 80,
        'layout' => ['elements' => [[
            'type' => 'datetime', 'width' => 500,
            'settings' => ['date_time_value' => $category, 'date_time_format' => $format],
        ]]],
    ]);
    $content->users()->attach($user);

    $editor = Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->assertSeeHtml('>'.$example.'</option>')
        ->call('preview')
        ->assertHasNoErrors();
    $elements = $editor->get('elements');
    $elements[0]['type'] = 'text';
    $elements[0]['settings'] = ['text' => $expected];
    $png = resolve(ContentLayoutRenderer::class)->render($elements, 500, 80);

    expect(resolve(PreviewImageStore::class)->get($content->id, $user->id, $editor->get('renderedPreviewToken')))->toBe($png);

    $editor->call('save')->assertHasNoErrors();
    expect($content->refresh()->layout['elements'][0]['settings']['date_time_format'])->toBe($format);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('changeDateTimeValue', 0, $category)
        ->assertDontSeeHtml('>'.$example.'</option>');
})->with([
    'date' => ['date', 'j F Y', '14 July 2026', '2 March 2026'],
    'date and time' => ['datetime', 'j F Y H:i', '14 July 2026 16:05', '2 March 2026 16:05'],
]);

test('date and time elements reject formats outside the selected category', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create();
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'datetime')
        ->set('elements.0.settings.date_time_format', 'H:i')
        ->call('save')
        ->assertHasErrors(['elements.0.settings.date_time_format']);

    expect($content->refresh()->layout)->toBeNull();
});

test('date and time elements require a custom format', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create();
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'datetime')
        ->call('changeDateTimeValue', 0, 'custom')
        ->set('elements.0.settings.date_time_format', '')
        ->call('preview')
        ->assertHasErrors(['elements.0.settings.date_time_format']);
});

test('legacy date and time settings remain editable', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['layout' => ['elements' => [[
        'type' => 'datetime', 'settings' => ['format' => 'time', 'prefix' => 'At'],
    ]]]]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->assertSet('elements.0.settings.date_time_value', 'time')
        ->assertSet('elements.0.settings.date_time_format', 'H:i')
        ->assertSet('elements.0.settings.prefix', 'At ')
        ->call('save')
        ->assertHasNoErrors();

    expect($content->refresh()->layout['elements'][0]['settings'])->toMatchArray([
        'date_time_value' => 'time', 'date_time_format' => 'H:i', 'prefix' => 'At ', 'suffix' => '',
    ]);
});

test('date and time rendering matches the formatted text in the application timezone', function (array $settings, string $expected): void {
    config(['app.timezone' => 'Europe/Vienna']);
    $this->travelTo(Date::parse('2026-07-14 12:34:56', 'UTC'));
    $renderer = resolve(ContentLayoutRenderer::class);
    $element = [
        'width' => 500, 'height' => 80,
        'style' => [
            'font_family' => 'tinos', 'font_size' => 20, 'bold' => true, 'italic' => true,
            'underline' => true, 'align' => 'right', 'vertical_align' => 'bottom',
        ],
    ];

    $actual = $renderer->render([array_merge($element, ['type' => 'datetime', 'settings' => $settings])], 500, 80);
    $text = $renderer->render([array_merge($element, ['type' => 'text', 'settings' => ['text' => $expected]])], 500, 80);

    expect($actual)->toBe($text);
})->with([
    'weekday' => [['date_time_value' => 'weekday', 'date_time_format' => 'D'], 'Tue'],
    'date' => [['date_time_value' => 'date', 'date_time_format' => 'd.m.Y'], '14.07.2026'],
    'time' => [['date_time_value' => 'time', 'date_time_format' => 'H:i:s'], '14:34:56'],
    'date and time' => [['date_time_value' => 'datetime', 'date_time_format' => 'Y-m-d H:i'], '2026-07-14 14:34'],
    'custom and literals' => [['date_time_value' => 'custom', 'date_time_format' => 'Y \\W W', 'prefix' => 'Week: ', 'suffix' => '!'], 'Week: 2026 W 29!'],
    'legacy' => [['format' => 'time', 'prefix' => 'At'], 'At 14:34'],
]);

test('date and time rendering respects content language and PHP format literals', function (string $language, string $format, string $expected): void {
    config(['app.timezone' => 'UTC']);
    $this->travelTo(Date::parse('2026-03-02 12:34:56', 'UTC'));
    $renderer = resolve(ContentLayoutRenderer::class);
    $element = ['width' => 500, 'height' => 80, 'style' => ['font_size' => 18]];

    $actual = $renderer->render([array_merge($element, [
        'type' => 'datetime',
        'settings' => ['date_time_value' => 'custom', 'date_time_format' => $format],
    ])], 500, 80, language: $language);
    $text = $renderer->render([array_merge($element, [
        'type' => 'text', 'settings' => ['text' => $expected],
    ])], 500, 80);

    expect($actual)->toBe($text);
})->with([
    'German names' => ['de', 'l D F M', 'Montag Mo. März Mär'],
    'English names' => ['en', 'l D F M', 'Monday Mon March Mar'],
    'German custom literals' => ['de', 'l, j. F Y [\\D] \\F H:i', 'Montag, 2. März 2026 [D] F 12:34'],
    'Individual defaults to English' => ['individual', 'l F', 'Monday March'],
]);

test('individual content offers a language choice only for language-dependent elements', function (string $type, bool $hasLanguage): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['language' => 'individual', 'layout' => ['elements' => []]]);
    $content->users()->attach($user);

    $editor = Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, $type);

    if ($hasLanguage) {
        $editor->assertSee('wire:model="elements.0.settings.language"', false)
            ->assertSet('elements.0.settings.language', 'en')
            ->set('elements.0.settings.language', 'de')
            ->call('save')
            ->assertHasNoErrors();

        expect($content->refresh()->layout['elements'][0]['settings']['language'])->toBe('de');
    } else {
        $editor->assertDontSee('wire:model="elements.0.settings.language"', false);
    }
})->with([
    'date and time' => ['datetime', true],
    'weather' => ['weather', true],
    'calendar' => ['calendar', true],
    'news' => ['news', true],
    'fixed text' => ['text', false],
    'shape' => ['shape', false],
    'image' => ['image', false],
]);

test('fixed content language hides and overrides the saved element choice', function (string $language, string $expected): void {
    config(['app.timezone' => 'UTC']);
    $this->travelTo(Date::parse('2026-03-02 12:34:56', 'UTC'));
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create([
        'language' => $language, 'base_width' => 500, 'base_height' => 80,
        'layout' => ['elements' => [[
            'type' => 'datetime', 'width' => 400, 'height' => 60,
            'settings' => ['date_time_value' => 'weekday', 'date_time_format' => 'l', 'language' => $language === 'de' ? 'en' : 'de'],
        ]]],
    ]);
    $content->users()->attach($user);

    $editor = Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->assertDontSee('wire:model="elements.0.settings.language"', false)
        ->call('preview')
        ->assertHasNoErrors();
    $elements = $editor->get('elements');
    $elements[0]['type'] = 'text';
    $elements[0]['settings'] = ['text' => $expected];
    $png = resolve(ContentLayoutRenderer::class)->render($elements, 500, 80);

    expect(resolve(PreviewImageStore::class)->get($content->id, $user->id, $editor->get('renderedPreviewToken')))->toBe($png);
})->with([
    'German content' => ['de', 'Montag'],
    'English content' => ['en', 'Monday'],
]);

test('individual content saves and renders different languages per date element', function (): void {
    config(['app.timezone' => 'UTC']);
    $this->travelTo(Date::parse('2026-03-02 12:34:56', 'UTC'));
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create([
        'language' => 'individual', 'base_width' => 500, 'base_height' => 120, 'layout' => ['elements' => []],
    ]);
    $content->users()->attach($user);

    $editor = Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'datetime')
        ->call('changeDateTimeValue', 0, 'weekday')
        ->set('elements.0.settings.language', 'de')
        ->call('addElement')
        ->call('changeElementType', 1, 'datetime')
        ->call('changeDateTimeValue', 1, 'weekday')
        ->set('elements.1.y', 60)
        ->call('preview')
        ->assertHasNoErrors();
    $elements = $editor->get('elements');
    $elements[0]['type'] = 'text';
    $elements[0]['settings'] = ['text' => 'Montag'];
    $elements[1]['type'] = 'text';
    $elements[1]['settings'] = ['text' => 'Monday'];
    $renderer = resolve(ContentLayoutRenderer::class);
    $images = resolve(PreviewImageStore::class);

    expect($images->get($content->id, $user->id, $editor->get('renderedPreviewToken')))
        ->toBe($renderer->render($elements, 500, 120));

    $editor->call('openFinalView')->assertHasNoErrors();
    $expectedFinal = $renderer->render($elements, 500, 120);
    expect($images->get($content->id, $user->id, $editor->get('renderedPreviewToken')))->toBe($expectedFinal);

    $draftView = Livewire::actingAs($user)->test('pages::contents.preview', ['content' => $content])->assertOk();
    expect($images->get($content->id, $user->id, $draftView->get('imageToken')))->toBe($expectedFinal);

    $editor->call('save')->assertHasNoErrors();
    expect($content->refresh()->layout['elements'][0]['settings']['language'])->toBe('de')
        ->and($content->layout['elements'][1]['settings']['language'])->toBe('en');

    $finalView = Livewire::actingAs($user)->test('pages::contents.preview', ['content' => $content])->assertOk();
    expect($images->get($content->id, $user->id, $finalView->get('imageToken')))
        ->toBe($expectedFinal);

    $content->update(['language' => 'de']);
    Livewire::actingAs($user)->test('pages::contents.editor', ['content' => $content])
        ->assertDontSee('wire:model="elements.0.settings.language"', false)
        ->call('save')->assertHasNoErrors();
    $content->update(['language' => 'individual']);
    Livewire::actingAs($user)->test('pages::contents.editor', ['content' => $content])
        ->assertSet('elements.0.settings.language', 'de')
        ->assertSet('elements.1.settings.language', 'en');
});

test('individual content rejects invalid element languages', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['language' => 'individual']);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->call('changeElementType', 0, 'datetime')
        ->set('elements.0.settings.language', 'fr')
        ->call('preview')
        ->assertHasErrors(['elements.0.settings.language'])
        ->call('save')
        ->assertHasErrors(['elements.0.settings.language']);

    expect($content->refresh()->layout)->toBeNull();
});

test('renderer rejects invalid individual element languages', function (): void {
    $renderer = resolve(ContentLayoutRenderer::class);
    $element = [
        'type' => 'datetime',
        'settings' => ['date_time_value' => 'weekday', 'date_time_format' => 'l', 'language' => 'individual'],
    ];

    expect(fn () => $renderer->render([$element], 500, 80, language: 'individual'))
        ->toThrow(RuntimeException::class, 'Invalid element language in content layout.');
});

test('editor detects content language changes before saving', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create(['language' => 'individual']);
    $content->users()->attach($user);
    $editor = Livewire::actingAs($user)->test('pages::contents.editor', ['content' => $content])->call('addElement');
    $content->update(['language' => 'de']);

    $editor->call('preview')->assertHasNoErrors()
        ->assertSet('contentLanguage', 'de')
        ->call('save')->assertHasErrors(['conflict']);

    expect($content->refresh()->layout)->toBeNull();
});

test('editor and final previews render the content language', function (): void {
    config(['app.timezone' => 'UTC']);
    $this->travelTo(Date::parse('2026-03-02 12:34:56', 'UTC'));
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create([
        'language' => 'de', 'base_width' => 500, 'base_height' => 80,
        'layout' => ['elements' => [[
            'type' => 'datetime', 'width' => 400, 'height' => 60,
            'settings' => ['date_time_value' => 'weekday', 'date_time_format' => 'l'],
        ]]],
    ]);
    $content->users()->attach($user);

    $editor = Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->assertSeeHtml('>Tuesday</option>')
        ->assertSeeHtml('>Tue</option>')
        ->assertDontSee('Dienstag')
        ->call('preview')
        ->assertHasNoErrors();
    $elements = $editor->get('elements');
    $elements[0]['type'] = 'text';
    $elements[0]['settings'] = ['text' => 'Montag'];
    $renderer = resolve(ContentLayoutRenderer::class);
    $images = resolve(PreviewImageStore::class);
    $expectedPreview = $renderer->render($elements, 500, 80);
    $expectedFinal = $renderer->render($elements, 500, 80);

    expect($images->get($content->id, $user->id, $editor->get('renderedPreviewToken')))->toBe($expectedPreview);

    $editor->call('openFinalView')->assertHasNoErrors();
    expect($images->get($content->id, $user->id, $editor->get('renderedPreviewToken')))->toBe($expectedFinal);

    $finalView = Livewire::actingAs($user)->test('pages::contents.preview', ['content' => $content])->assertOk();
    expect($images->get($content->id, $user->id, $finalView->get('imageToken')))->toBe($expectedFinal);

    $savedView = Livewire::actingAs($user)->test('pages::contents.preview', ['content' => $content])->assertOk();
    expect($images->get($content->id, $user->id, $savedView->get('imageToken')))->toBe($expectedFinal);
});

test('content previews draw the underline below text glyphs when enabled', function (): void {
    $renderer = resolve(ContentLayoutRenderer::class);
    $element = [
        'type' => 'text',
        'width' => 100,
        'height' => 48,
        'style' => [
            'color' => '#000000',
            'font_family' => 'lato',
            'font_size' => 24,
            'align' => 'left',
            'vertical_align' => 'top',
            'underline' => false,
        ],
        'settings' => ['text' => 'H'],
    ];

    $images = resolve(ImageManagerInterface::class);
    $plain = $images->decodeBinary($renderer->render([$element], 100, 48));
    $underlined = $images->decodeBinary($renderer->render([
        array_replace_recursive($element, ['style' => ['underline' => true]]),
    ], 100, 48));
    $plainDarkPixels = 0;
    $underlinedDarkPixels = 0;

    for ($y = 0; $y < $plain->height(); $y++) {
        for ($x = 0; $x < $plain->width(); $x++) {
            $plainPixel = hexdec(substr($plain->colorAt($x, $y)->toHex(), 0, 2));
            $underlinedPixel = hexdec(substr($underlined->colorAt($x, $y)->toHex(), 0, 2));
            $plainDarkPixels += $plainPixel < 64 ? 1 : 0;
            $underlinedDarkPixels += $underlinedPixel < 64 ? 1 : 0;
        }
    }

    expect($underlinedDarkPixels)->toBeGreaterThan($plainDarkPixels);

});

test('content editor rejects unsupported text formatting values', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create();
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->set('elements.0.style.font_family', 'url(https://example.com/font)')
        ->set('elements.0.style.color', 'red')
        ->set('elements.0.style.max_lines', 101)
        ->call('save')
        ->assertHasErrors([
            'elements.0.style.font_family',
            'elements.0.style.color',
            'elements.0.style.max_lines',
        ]);

    expect($content->refresh()->layout)->toBeNull();
});

test('content editor maps legacy font families to managed fonts', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create([
        'layout' => ['elements' => [[
            'name' => 'Legacy font',
            'type' => 'text',
            'settings' => ['text' => 'Legacy font'],
            'style' => ['font_family' => 'serif'],
        ]]],
    ]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->assertSet('elements.0.style.font_family', 'tinos')
        ->call('preview')
        ->assertHasNoErrors()
        ->assertSee('preview-image/', false);
});

test('rendered content previews are PNGs and are bound to the requesting user', function (): void {
    $owner = User::factory()->create(['permission_edit' => true]);
    $viewer = User::factory()->create(['permission_setup' => true]);
    $content = Content::factory()->create([
        'base_width' => 120,
        'base_height' => 80,
        'rotation' => 90,
    ]);
    $content->users()->attach([$owner->id, $viewer->id]);

    $png = resolve(ContentLayoutRenderer::class)->render([[
        'type' => 'text',
        'x' => 0,
        'y' => 0,
        'width' => 120,
        'height' => 80,
        'anchor' => 'top-left',
        'rotation' => 0,
        'enabled' => true,
        'style' => [
            'color' => '#FF0000',
            'font_family' => 'serif',
            'font_size' => 24,
            'bold' => false,
            'italic' => false,
            'align' => 'left',
            'vertical_align' => 'top',
            'line_spacing' => 0,
            'character_spacing' => 0,
            'wrap' => true,
            'max_lines' => null,
        ],
        'settings' => ['text' => 'Raster preview'],
    ]], 120, 80, 90, showElementBounds: true);
    $token = resolve(PreviewImageStore::class)->put($content->id, (string) $owner->id, $png);

    $response = $this->actingAs($owner)
        ->get(route('contents.preview-image', ['content' => $content, 'token' => $token]))
        ->assertOk()
        ->assertHeader('Content-Type', 'image/png');

    $image = resolve(ImageManagerInterface::class)->decodeBinary($response->getContent());
    $redPixels = 0;
    $boundaryPixels = 0;
    $edgePixels = ['top' => 0, 'right' => 0, 'bottom' => 0, 'left' => 0];
    for ($y = 0; $y < $image->height(); $y++) {
        for ($x = 0; $x < $image->width(); $x++) {
            $pixel = (int) hexdec(substr($image->colorAt($x, $y)->toHex(), 0, 6));
            $redPixels += (($pixel >> 16) & 0xFF) > 200 && (($pixel >> 8) & 0xFF) < 80 && ($pixel & 0xFF) < 80 ? 1 : 0;
            $isBoundary = $pixel === 0;
            $boundaryPixels += $isBoundary ? 1 : 0;
            if ($isBoundary && $y === 1) {
                $edgePixels['top']++;
            }
            if ($isBoundary && $x === $image->width() - 2) {
                $edgePixels['right']++;
            }
            if ($isBoundary && $y === $image->height() - 2) {
                $edgePixels['bottom']++;
            }
            if ($isBoundary && $x === 1) {
                $edgePixels['left']++;
            }
        }
    }

    expect(substr($response->getContent(), 0, 8))->toBe("\x89PNG\r\n\x1a\n")
        ->and(getimagesizefromstring($response->getContent())[0])->toBe(80)
        ->and(getimagesizefromstring($response->getContent())[1])->toBe(120)
        ->and($redPixels)->toBeGreaterThan(0)
        ->and($boundaryPixels)->toBeGreaterThan(0)
        ->and($edgePixels['top'])->toBeGreaterThan(0)
        ->and($edgePixels['right'])->toBeGreaterThan(0)
        ->and($edgePixels['bottom'])->toBeGreaterThan(0)
        ->and($edgePixels['left'])->toBeGreaterThan(0);

    $this->actingAs($viewer)
        ->get(route('contents.preview-image', ['content' => $content, 'token' => $token]))
        ->assertNotFound();
});

test('content editor preserves its draft when returning from the final view', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create([
        'rotation' => 90,
        'layout' => ['elements' => [[
            'name' => 'Saved text',
            'type' => 'text',
            'x' => 10,
            'y' => 20,
            'width' => 200,
            'height' => 50,
            'settings' => ['text' => 'Saved layout text'],
        ]]],
    ]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->assertSee(__('Final preview'))
        ->call('addElement')
        ->set('elements.1.settings.text', 'Draft layout text')
        ->set('newContentName', 'Draft copy name')
        ->call('openFinalView')
        ->assertRedirect(route('contents.preview', $content));

    Livewire::actingAs($user)
        ->test('pages::contents.preview', ['content' => $content])
        ->assertOk()
        ->assertSet('isDraft', true)
        ->assertSet('newContentName', 'Draft copy name')
        ->assertSee('<img', false)
        ->assertSee(__('Unsaved changes'))
        ->assertSee('width="800"', false)
        ->assertSee('height="480"', false)
        ->assertDontSee('border-dashed')
        ->call('backToEditor')
        ->assertRedirect(route('contents.editor', $content));

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->assertSet('elements.1.settings.text', 'Draft layout text')
        ->assertSet('newContentName', 'Draft copy name')
        ->call('save')
        ->assertHasNoErrors()
        ->assertNoRedirect()
        ->call('hasUnsavedChanges')
        ->assertReturned(true);

    expect($content->refresh()->layout['elements'][1]['settings']['text'])->toBe('Draft layout text');

    $this->actingAs($user)
        ->get(route('contents.preview', $content))
        ->assertOk()
        ->assertSee(__('Saved layout'))
        ->assertSee('<img', false)
        ->assertDontSee(__('Unsaved changes'));

    $viewer = User::factory()->create(['permission_setup' => true]);
    $content->users()->attach($viewer);

    $this->actingAs($viewer)
        ->get(route('contents.preview', $content))
        ->assertOk()
        ->assertSee(__('Back to content'))
        ->assertDontSee(__('Back to editor'));

    $this->actingAs(User::factory()->create(['permission_edit' => true]))
        ->get(route('contents.preview', $content))
        ->assertForbidden();
});

test('content editor asks whether to discard changes or stay before internal navigation', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create();
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->set('elements.0.settings.text', 'Unsaved text')
        ->call('requestNavigation', '/contents')
        ->assertSet('showNavigationConfirmation', true)
        ->assertSee(__('Discard changes'))
        ->assertSee(__('Stay'))
        ->assertSee(__('Discard your changes and leave, or stay to save them.'))
        ->assertSee('data-navigation-approved="true"', false)
        ->assertDontSee('saveAndContinue')
        ->call('stayOnEditor')
        ->assertSet('showNavigationConfirmation', false)
        ->assertSet('elements.0.settings.text', 'Unsaved text')
        ->call('requestNavigation', '/contents')
        ->call('discardChangesAndContinue')
        ->assertRedirect(route('contents.index'));

    expect($content->refresh()->layout)->toBeNull();
});

test('clean content editor navigates without a confirmation dialog', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create();
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('requestNavigation', '/contents')
        ->assertSet('showNavigationConfirmation', false)
        ->assertRedirect(route('contents.index'));
});

test('content editor confirms navigation when the client reports unsynced changes', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create();
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('requestNavigation', '/dashboard', true)
        ->assertSet('showNavigationConfirmation', true)
        ->assertSet('pendingNavigation', '/dashboard');
});

test('content editor rejects external navigation targets', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create();
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('requestNavigation', 'https://example.com')
        ->assertStatus(400);
});

test('content editor saves without a current preview', function (bool $previewFirst): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create();
    $content->users()->attach($user);

    $editor = Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->set('elements.0.settings.text', 'First version');

    if ($previewFirst) {
        $editor->call('preview');
    }

    $editor->set('elements.0.settings.text', 'Updated text');

    expect(preg_match('/<button\b[^>]*\bwire:click="save"[^>]*>/', $editor->html(), $matches))->toBe(1);
    expect($matches[0])->not->toMatch('/\sdisabled(?:\s|=|>)/');
    expect($matches[0])->toContain('x-bind:class="editorDirty ?');

    $editor
        ->call('save')
        ->assertHasNoErrors()
        ->assertNoRedirect()
        ->call('hasUnsavedChanges')
        ->assertReturned(false)
        ->call('save')
        ->assertHasNoErrors()
        ->assertNoRedirect();

    expect($content->refresh()->layout['elements'][0]['settings']['text'])->toBe('Updated text');
})->with([false, true]);

test('content editor still validates layout when saving without a preview', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create();
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->set('elements.0.height', 0)
        ->call('save')
        ->assertHasErrors(['elements.0.height' => 'min']);

    expect($content->refresh()->layout)->toBeNull();
});

test('content editor still detects conflicts when saving without a preview', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create();
    $content->users()->attach($user);

    $editor = Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('addElement')
        ->set('elements.0.settings.text', 'Unsaved text');

    $content->update(['name' => 'Changed by another user']);

    $editor->call('save')
        ->assertHasErrors('conflict')
        ->assertSet('elements.0.settings.text', 'Unsaved text');

    expect($content->refresh()->layout)->toBeNull();
});

test('content editor limits access to assigned content', function (): void {
    $content = Content::factory()->create();

    Livewire::actingAs(User::factory()->create(['permission_edit' => true]))
        ->test('pages::contents.editor', ['content' => $content])
        ->assertForbidden();
});

test('content editor changes element order and deletes elements', function (): void {
    $user = User::factory()->create(['permission_edit' => true]);
    $content = Content::factory()->create([
        'layout' => ['elements' => [
            ['name' => 'First', 'type' => 'text', 'settings' => ['text' => 'A']],
            ['name' => 'Second', 'type' => 'text', 'settings' => ['text' => 'B']],
        ]],
    ]);
    $content->users()->attach($user);

    Livewire::actingAs($user)
        ->test('pages::contents.editor', ['content' => $content])
        ->call('moveElementDown', 0)
        ->assertSet('elements.0.name', 'Second')
        ->call('moveElementUp', 1)
        ->assertSet('elements.0.name', 'First')
        ->call('deleteElement', 1)
        ->assertSet('elements.0.name', 'First')
        ->assertDontSee('Second');
});

test('preview storage reports cache write failures', function (): void {
    Cache::shouldReceive('put')->once()->andReturnFalse();

    expect(fn () => resolve(PreviewImageStore::class)->put('content-id', 'user-id', "\x89PNG\r\n\x1a\n"))
        ->toThrow(RuntimeException::class, 'Could not cache the rendered content preview.');
});

test('preview storage rejects malformed tokens', function (): void {
    expect(resolve(PreviewImageStore::class)->get('content-id', 'user-id', 'invalid-token'))->toBeNull();
});

test('content casts database values and tags normalize names on save', function (): void {
    $content = Content::factory()->create([
        'active' => 1,
        'base_width' => '800',
        'base_height' => '480',
        'allowed_width_min' => '640',
        'allowed_width_max' => '1280',
        'allowed_height_min' => '400',
        'allowed_height_max' => '800',
        'aspect_ratio_tolerance' => '2.50',
        'rotation' => '90',
        'schedule_interval' => '30',
        'data_source' => ['weather' => ['location' => 'Vienna']],
        'layout' => ['elements' => []],
        'last_changed_at' => now(),
    ]);
    $tag = Tag::create(['name' => '  E-paper Tags!  ']);
    $content->tags()->attach($tag);

    $content->refresh();
    $tag->refresh();

    expect($content->active)->toBeTrue()
        ->and($content->base_width)->toBe(800)
        ->and($content->base_height)->toBe(480)
        ->and($content->allowed_width_min)->toBe(640)
        ->and($content->allowed_width_max)->toBe(1280)
        ->and($content->allowed_height_min)->toBe(400)
        ->and($content->allowed_height_max)->toBe(800)
        ->and($content->aspect_ratio_tolerance)->toBe('2.50')
        ->and($content->rotation)->toBe(90)
        ->and($content->schedule_interval)->toBe(30)
        ->and($content->data_source)->toBe(['weather' => ['location' => 'Vienna']])
        ->and($content->layout)->toBe(['elements' => []])
        ->and($content->last_changed_at)->toBeInstanceOf(DateTimeInterface::class);
    expect($tag->name)->toBe('e-paper-tags');
    expect($tag->contents()->whereKey($content->id)->exists())->toBeTrue();
});

test('display API keys and contents relate in both directions', function (): void {
    $content = Content::factory()->create();
    $key = DisplayApiKey::create([
        'name' => 'Lobby display',
        'encrypted_key' => encrypt('display-key'),
        'key_hash' => hash('sha256', 'display-key'),
        'active' => true,
    ]);

    $content->displayApiKeys()->attach($key);

    expect($content->displayApiKeys()->whereKey($key->id)->exists())->toBeTrue();
    expect($key->contents()->whereKey($content->id)->exists())->toBeTrue();
});

test('admin can duplicate content as an independent new content', function (): void {
    $admin = User::factory()->create([
        'permission_admin' => true,
        'permission_create' => true,
    ]);
    $original = Content::factory()->create([
        'name' => 'Lobby',
        'base_width' => 800,
        'base_height' => 600,
        'layout' => ['elements' => [['x' => 10, 'y' => 20, 'width' => 100, 'height' => 50]]],
        'data_source' => ['weather' => ['location' => 'Vienna']],
    ]);

    Livewire::actingAs($admin)
        ->test('pages::contents.show', ['content' => $original])
        ->set('targetWidth', 400)
        ->set('targetHeight', 300)
        ->set('scaling', 'proportional')
        ->call('duplicate')
        ->assertRedirect();

    $duplicate = Content::query()->where('name', 'Lobby')->where('id', '!=', $original->id)->firstOrFail();
    expect($duplicate->id)->not->toBe($original->id)
        ->and($duplicate->base_width)->toBe(400)
        ->and($duplicate->base_height)->toBe(300)
        ->and($duplicate->aspect_ratio)->toBe('4:3')
        ->and($duplicate->layout)->toBe([
            'elements' => [['x' => 5, 'y' => 10, 'width' => 50, 'height' => 25]],
        ])
        ->and($duplicate->users()->whereKey($admin->id)->exists())->toBeTrue();
});

test('admin navigation exposes contents and setup links', function (): void {
    $admin = User::factory()->create([
        'permission_admin' => true,
        'permission_setup' => true,
    ]);

    $this->actingAs($admin)
        ->get('/dashboard')
        ->assertOk()
        ->assertSee(__('Contents'))
        ->assertSee(__('Setup'))
        ->assertSee(route('contents.index'))
        ->assertSee(route('setup'));

    $this->actingAs($admin)
        ->get(route('contents.index'))
        ->assertOk();

    $this->actingAs($admin)
        ->get(route('setup'))
        ->assertOk();
});
