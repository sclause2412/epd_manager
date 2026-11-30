<?php

declare(strict_types=1);

use App\Models\Content;
use App\Models\DisplayApiKey;
use App\Models\Tag;
use App\Models\User;
use App\Policies\ContentPolicy;
use App\Services\Epd2\ContentLayoutRenderer;
use App\Services\Epd2\PreviewImageStore;
use Illuminate\Support\Facades\Cache;
use Intervention\Image\Interfaces\ImageManagerInterface;
use Livewire\Livewire;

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
            __('Font size'),
            __('Text color (HEX)'),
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
        ->assertSee(__('Text color (HEX)'))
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
            $isBoundary = (($pixel >> 16) & 0xFF) === 128 && (($pixel >> 8) & 0xFF) === 128 && ($pixel & 0xFF) === 128;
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
        ->assertSee(__('Final view'))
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
        ->assertSee('width="480"', false)
        ->assertSee('height="800"', false)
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
