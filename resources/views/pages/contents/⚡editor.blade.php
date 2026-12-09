<?php

use App\Models\Content;
use App\Models\User;
use App\Services\Elements\BarcodePattern;
use App\Services\Elements\DateTimeFormats;
use App\Services\Elements\QrCodeMatrix;
use App\Services\Elements\QrCodePayload;
use App\Services\Fonts\LucideFont;
use App\Services\Fonts\ManagedFontCatalog;
use App\Services\Images\ContentImages;
use App\Services\Rendering\Colors\ElementDither;
use App\Services\Rendering\ContentLayoutRenderer;
use App\Services\Rendering\PreviewImageStore;
use App\Support\LogicalColors;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

new #[Title('Content editor')] class extends Component
{
    use WithFileUploads;

    private const ELEMENT_TYPES = [
        'text' => 'Fixed text',
        'datetime' => 'Date and time',
        'news' => 'News (not ready)',
        'weather' => 'Weather (not ready)',
        'calendar' => 'Calendar (not ready)',
        'image' => 'Image',
        'shape' => 'Shape',
        'icon' => 'Lucide icon',
        'qr' => 'QR code',
        'barcode' => 'Barcode',
        'chart' => 'Chart (not ready)',
    ];

    private const ANCHORS = [
        'top-left' => 'Top left',
        'top-center' => 'Top center',
        'top-right' => 'Top right',
        'center-left' => 'Center left',
        'center' => 'Center',
        'center-right' => 'Center right',
        'bottom-left' => 'Bottom left',
        'bottom-center' => 'Bottom center',
        'bottom-right' => 'Bottom right',
    ];

    private const LOCALIZED_ELEMENT_TYPES = ['datetime', 'weather', 'calendar', 'news'];

    #[Locked]
    public string $contentId = '';

    #[Locked]
    public string $loadedVersion = '';

    #[Locked]
    public ?string $previewSignature = null;

    #[Locked]
    public ?string $renderedPreviewToken = null;

    #[Locked]
    public bool $previewHasMissingImages = false;

    /** @var list<string> */
    #[Locked]
    public array $previewWarnings = [];

    #[Locked]
    public ?string $conflictMessage = null;

    #[Locked]
    public ?string $pendingNavigation = null;

    #[Locked]
    public string $originalElementsSignature = '';

    #[Locked]
    public string $originalNewContentName = '';

    public bool $showNavigationConfirmation = false;

    public string $contentName = '';

    #[Locked]
    public string $contentLanguage = 'en';

    public int $baseWidth = 800;

    public int $baseHeight = 480;

    public int $contentRotation = 0;

    public string $newContentName = '';

    /** @var array<string, mixed> */
    public array $layout = [];

    /** @var array<int, array<string, mixed>> */
    public array $elements = [];

    /** @var array<int, mixed> */
    public array $imageUploads = [];

    /** @var array<int, string> */
    #[Locked]
    public array $imageChangeNotices = [];

    public function mount(Content $content): void
    {
        Gate::authorize('update', $content);

        $this->loadContent($content);
        $this->restorePreviewDraft(session()->pull('content-layout-preview-'.$content->id));
    }

    /** @return array<string, string> */
    public function supportedElementTypes(): array
    {
        return self::ELEMENT_TYPES;
    }

    /** @return array<string, string> */
    public function anchors(): array
    {
        return self::ANCHORS;
    }

    /** @return array<string, string> */
    public function fontFamilies(): array
    {
        return ManagedFontCatalog::families();
    }

    /** @return array<string, string> */
    public function logicalColors(): array
    {
        return [
            'black' => (string) __('Black'),
            'white' => (string) __('White'),
            'red' => (string) __('Red'),
            'yellow' => (string) __('Yellow'),
        ];
    }

    public function setLogicalColor(int $index, string $color): void
    {
        $this->authorizeEditor();
        abort_unless(array_key_exists($index, $this->elements), 404);
        abort_unless(array_key_exists($color, LogicalColors::REFERENCE_HEX), 422);

        $style = $this->elements[$index]['style'] ?? null;
        abort_unless(is_array($style), 422, 'Element style must be an array.');
        $style = $this->normalizeElementData($style);
        $style['color'] = LogicalColors::REFERENCE_HEX[$color];
        $this->elements[$index]['style'] = $style;
    }

    public function setShapeColor(int $index, string $field, string $color): void
    {
        $this->authorizeEditor();
        abort_unless(isset($this->elements[$index]) && $this->elements[$index]['type'] === 'shape', 404);
        abort_unless(in_array($field, ['stroke_color', 'fill_color', 'fill_color_2'], true), 422);
        abort_unless(array_key_exists($color, LogicalColors::REFERENCE_HEX), 422);
        abort_unless(is_array($this->elements[$index]['settings'] ?? null), 422);

        $this->elements[$index]['settings'][$field] = LogicalColors::REFERENCE_HEX[$color];
    }

    public function setQrColor(int $index, string $color): void
    {
        $this->authorizeEditor();
        abort_unless(isset($this->elements[$index]) && $this->elements[$index]['type'] === 'qr', 404);
        abort_unless(array_key_exists($color, LogicalColors::REFERENCE_HEX), 422);
        abort_unless(is_array($this->elements[$index]['settings'] ?? null), 422);

        $this->elements[$index]['settings']['color'] = LogicalColors::REFERENCE_HEX[$color];
    }

    public function setImagePaletteColor(int $index, string $color): void
    {
        $this->authorizeEditor();
        abort_unless(isset($this->elements[$index]) && $this->elements[$index]['type'] === 'image', 404);
        abort_unless(array_key_exists($color, LogicalColors::REFERENCE_HEX), 422);
        abort_unless(is_array($this->elements[$index]['settings'] ?? null), 422);

        $this->elements[$index]['settings']['palette_color'] = LogicalColors::REFERENCE_HEX[$color];
    }

    public function addElement(): void
    {
        $this->authorizeEditor();

        $this->elements[] = $this->defaultElement('text', count($this->elements) + 1);
        $this->previewSignature = null;
    }

    public function changeElementType(int $index, string $type): void
    {
        $this->authorizeEditor();
        abort_unless(array_key_exists($index, $this->elements), 404);
        abort_unless(array_key_exists($type, self::ELEMENT_TYPES), 422);
        unset($this->imageUploads[$index], $this->imageChangeNotices[$index]);
        if ($type === 'qr') {
            $width = $this->elements[$index]['width'] ?? null;
            $height = $this->elements[$index]['height'] ?? null;
            abort_unless(is_numeric($width) && is_numeric($height), 422, 'Invalid element dimensions.');
            $this->elements[$index]['width'] = max(160, (int) $width);
            $this->elements[$index]['height'] = max(160, (int) $height);
        }
        $this->elements[$index]['type'] = $type;
        $this->elements[$index]['settings'] = $this->defaultSettings($type);
        $this->previewSignature = null;
    }

    public function changeDateTimeValue(int $index, string $value): void
    {
        $this->authorizeEditor();
        abort_unless(isset($this->elements[$index]) && $this->elements[$index]['type'] === 'datetime', 404);
        abort_unless(is_array($this->elements[$index]['settings'] ?? null), 422, 'Element settings must be an array.');
        abort_unless(array_key_exists($value, DateTimeFormats::VALUES), 422);

        $this->elements[$index]['settings']['date_time_value'] = $value;
        $this->elements[$index]['settings']['date_time_format'] = DateTimeFormats::FORMATS[$value][0];
        $this->previewSignature = null;
    }

    public function moveElementUp(int $index): void
    {
        $this->authorizeEditor();
        abort_unless(array_key_exists($index, $this->elements), 404);

        if ($index === 0) {
            return;
        }
        $this->swapImageUploads($index, $index - 1);
        $this->swapImageChangeNotices($index, $index - 1);
        [$this->elements[$index - 1], $this->elements[$index]] = [$this->elements[$index], $this->elements[$index - 1]];
        $this->elements = array_values($this->elements);
        $this->previewSignature = null;
    }

    public function moveElementDown(int $index): void
    {
        $this->authorizeEditor();
        abort_unless(array_key_exists($index, $this->elements), 404);

        if ($index >= count($this->elements) - 1) {
            return;
        }
        $this->swapImageUploads($index, $index + 1);
        $this->swapImageChangeNotices($index, $index + 1);
        [$this->elements[$index], $this->elements[$index + 1]] = [$this->elements[$index + 1], $this->elements[$index]];
        $this->elements = array_values($this->elements);
        $this->previewSignature = null;
    }

    public function deleteElement(int $index): void
    {
        $this->authorizeEditor();
        abort_unless(array_key_exists($index, $this->elements), 404);
        unset($this->imageUploads[$index]);
        $uploads = [];
        foreach ($this->imageUploads as $uploadIndex => $upload) {
            $uploads[$uploadIndex > $index ? $uploadIndex - 1 : $uploadIndex] = $upload;
        }
        $this->imageUploads = $uploads;
        unset($this->imageChangeNotices[$index]);
        $notices = [];
        foreach ($this->imageChangeNotices as $noticeIndex => $notice) {
            $notices[$noticeIndex > $index ? $noticeIndex - 1 : $noticeIndex] = $notice;
        }
        $this->imageChangeNotices = $notices;
        array_splice($this->elements, $index, 1);
        $this->previewSignature = null;
    }

    public function deleteImage(int $index): void
    {
        $this->authorizeEditor();
        abort_unless(isset($this->elements[$index]) && $this->elements[$index]['type'] === 'image', 404);
        abort_unless(is_array($this->elements[$index]['settings'] ?? null), 422);

        $this->elements[$index]['settings']['asset'] = '';
        $this->imageChangeNotices[$index] = 'removed';
        $this->previewSignature = null;
    }

    public function updatedImageUploads(mixed $value, ?string $key): void
    {
        abort_unless(is_string($key) && ctype_digit($key), 422, 'Invalid image upload index.');
        $this->useImageUpload((int) $key, resolve(ContentImages::class));
    }

    public function preview(ContentLayoutRenderer $renderer, PreviewImageStore $previewImages, bool $showElementBounds = false): void
    {
        $content = $this->authorizeEditor();
        if ($this->contentLanguage !== $content->language) {
            $this->contentLanguage = $content->language;
            $this->previewSignature = null;
        }
        $this->validateElements();
        $userId = Auth::id();
        abort_unless(is_string($userId), 403);

        $this->resetErrorBag('preview');
        $png = $renderer->render(array_values($this->elements), $this->baseWidth, $this->baseHeight, showElementBounds: $showElementBounds, language: $content->language, contentId: $content->id, showMissingImagePlaceholders: true);
        $this->previewWarnings = $renderer->imageWarnings();
        if ($this->previewWarnings !== []) {
            $this->addError('preview', implode(' ', $this->previewWarnings));
        }
        $this->renderedPreviewToken = $previewImages->put($content->id, $userId, $png);
        $this->previewSignature = $this->elementsSignature();
        $this->previewHasMissingImages = $renderer->hasMissingImages();
    }

    public function save(): mixed
    {
        return $this->persistLayout();
    }

    public function requestNavigation(string $destination, bool $clientHasUnsavedChanges = false): mixed
    {
        $this->authorizeEditor();
        abort_unless($this->isInternalNavigation($destination), 400, 'Navigation target must be an internal path.');

        if (! $clientHasUnsavedChanges && ! $this->hasUnsavedChanges()) {
            return $this->redirect($destination, navigate: true);
        }

        $this->pendingNavigation = $destination;
        $this->showNavigationConfirmation = true;

        return null;
    }

    public function stayOnEditor(): void
    {
        $this->pendingNavigation = null;
        $this->showNavigationConfirmation = false;
    }

    public function discardChangesAndContinue(): mixed
    {
        $this->authorizeEditor();
        $destination = $this->pendingNavigation;
        abort_unless(is_string($destination), 400, 'No pending navigation target exists.');

        $this->pendingNavigation = null;
        $this->showNavigationConfirmation = false;

        return $this->redirect($destination, navigate: true);
    }

    public function hasUnsavedChanges(): bool
    {
        return $this->elementsSignature() !== $this->originalElementsSignature || $this->newContentName !== $this->originalNewContentName;
    }

    public function reloadLatest(): void
    {
        $content = Content::query()->findOrFail($this->contentId);
        Gate::authorize('update', $content);

        $this->imageUploads = [];
        $this->imageChangeNotices = [];
        $this->previewWarnings = [];
        $this->loadContent($content);
        $this->dispatch('content-editor-clean');
    }

    public function saveAsNew(ContentImages $images): mixed
    {
        Gate::authorize('create', Content::class);
        $this->authorizeEditor();
        $this->validateElements();

        if ($this->previewSignature === null || ! hash_equals($this->previewSignature, $this->elementsSignature())) {
            $this->addError('preview', __('Preview the current layout before saving.'));

            return null;
        }
        if ($this->previewHasMissingImages) {
            $this->addError('preview', __('Resolve missing images before saving as new.'));

            return null;
        }

        $this->validate([
            'newContentName' => ['required', 'string', 'max:150'],
        ]);

        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $source = Content::query()->findOrFail($this->contentId);
        Gate::authorize('update', $source);

        $content = DB::transaction(function () use ($source, $user, $images): Content {
            $content = $source->replicate();
            $content->name = trim($this->newContentName);
            $content->layout = [];
            $content->last_editor_id = $user->id;
            $content->last_editor_name = $user->name;
            $content->last_changed_at = now();
            $content->save();
            $content->layout = $images->copyLayout(array_merge($this->layout, ['elements' => array_values($this->elements)]), $source->id, $content->id);
            $content->save();
            $content->users()->attach($user->id);

            return $content;
        });

        return $this->redirect(route('contents.editor', $content), navigate: true);
    }

    public function isPreviewCurrent(): bool
    {
        return $this->previewSignature !== null && hash_equals($this->previewSignature, $this->elementsSignature());
    }

    public function previewWidth(): int
    {
        return $this->baseWidth;
    }

    public function previewHeight(): int
    {
        return $this->baseHeight;
    }

    public function previewImageUrl(): ?string
    {
        if (! $this->isPreviewCurrent() || ! is_string($this->renderedPreviewToken)) {
            return null;
        }

        return route('contents.preview-image', [
            'content' => $this->contentId,
            'token' => $this->renderedPreviewToken,
        ]);
    }

    public function openFinalView(ContentLayoutRenderer $renderer, PreviewImageStore $previewImages): mixed
    {
        $content = $this->authorizeEditor();
        if ($this->contentLanguage !== $content->language) {
            $this->contentLanguage = $content->language;
            $this->previewSignature = null;
        }
        $this->validateElements();
        $userId = Auth::id();
        abort_unless(is_string($userId), 403);

        $editorPreviewToken = $this->renderedPreviewToken;
        $editorPreviewSignature = $this->previewSignature;
        $editorPreviewMissingImages = $this->previewHasMissingImages;
        $editorPreviewWarnings = $this->previewWarnings;
        $this->resetErrorBag('preview');
        $png = $renderer->render(array_values($this->elements), $this->baseWidth, $this->baseHeight, language: $content->language, contentId: $content->id);
        if ($renderer->imageWarnings() !== []) {
            $this->addError('preview', implode(' ', $renderer->imageWarnings()));
        }
        $imageToken = $previewImages->put($content->id, $userId, $png);
        $this->renderedPreviewToken = $imageToken;
        $this->previewSignature = $this->elementsSignature();
        $this->previewHasMissingImages = $renderer->hasMissingImages();

        session()->flash('content-layout-preview-'.$this->contentId, [
            'width' => $this->baseWidth,
            'height' => $this->baseHeight,
            'rotation' => $this->contentRotation,
            'imageToken' => $imageToken,
            'elements' => array_values($this->elements),
            'newContentName' => $this->newContentName,
            'loadedVersion' => $this->loadedVersion,
            'missingImages' => $this->previewHasMissingImages,
            'editorPreviewToken' => $editorPreviewToken,
            'editorPreviewSignature' => $editorPreviewSignature,
            'editorPreviewMissingImages' => $editorPreviewMissingImages,
            'editorPreviewWarnings' => $editorPreviewWarnings,
            'imageChangeNotices' => $this->imageChangeNotices,
        ]);

        return $this->redirect(route('contents.preview', $this->contentId), navigate: true);
    }

    private function useImageUpload(int $index, ContentImages $images): void
    {
        $content = $this->authorizeEditor();
        abort_unless(isset($this->elements[$index]) && $this->elements[$index]['type'] === 'image', 404);
        abort_unless(is_array($this->elements[$index]['settings'] ?? null), 422);
        $this->validate(["imageUploads.$index" => ['required', 'file', 'max:'.(int) ceil(config()->integer('images.max_bytes') / 1024)]]);
        $file = $this->imageUploads[$index];
        abort_unless($file instanceof TemporaryUploadedFile, 422);
        $bytes = $file->get();
        if (! is_string($bytes)) {
            $this->addError("imageUploads.$index", __('The uploaded image could not be read.'));

            return;
        }
        try {
            $png = $images->normalize($bytes, $content->base_width, $content->base_height);
            $path = $images->store($content->id, $png);
        } catch (\RuntimeException $exception) {
            $this->addError("imageUploads.$index", $exception->getMessage());

            return;
        }
        $this->elements[$index]['settings']['asset'] = $path;
        $this->elements[$index]['settings']['source_type'] = 'upload';
        unset($this->imageUploads[$index]);
        $this->imageChangeNotices[$index] = 'uploaded';
        $this->resetErrorBag('preview');
        $this->previewSignature = null;
    }

    private function persistLayout(): mixed
    {
        $this->authorizeEditor();
        $this->validateElements();

        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $content = DB::transaction(function () use ($user): Content {
            $content = Content::query()->lockForUpdate()->findOrFail($this->contentId);
            Gate::authorize('update', $content);

            if (! hash_equals($this->loadedVersion, $this->contentVersion($content))) {
                $lastChangedAt = $content->last_changed_at;
                $updatedAt = $content->updated_at;
                $name = is_string($content->last_editor_name) ? $content->last_editor_name : (string) __('Another user');
                $time = $lastChangedAt instanceof \DateTimeInterface ? $lastChangedAt->format('Y-m-d H:i:s') : ($updatedAt instanceof \DateTimeInterface ? $updatedAt->format('Y-m-d H:i:s') : (string) __('an unknown time'));
                $this->conflictMessage = (string) __(':name last saved changes at :time. Reload the latest version before saving.', [
                    'name' => $name,
                    'time' => $time,
                ]);
                $this->addError('conflict', $this->conflictMessage);

                return $content;
            }

            $content->layout = array_merge($this->layout, ['elements' => array_values($this->elements)]);
            $content->last_editor_id = $user->id;
            $content->last_editor_name = $user->name;
            $content->last_changed_at = now();
            $content->save();

            return $content;
        });

        if ($this->conflictMessage !== null) {
            return null;
        }

        $this->loadedVersion = $this->contentVersion($content);
        $this->originalElementsSignature = $this->elementsSignature();
        $this->imageChangeNotices = [];
        $this->showNavigationConfirmation = false;
        $this->pendingNavigation = null;
        $this->dispatch('content-editor-state', dirty: $this->hasUnsavedChanges());

        return null;
    }

    private function isInternalNavigation(string $destination): bool
    {
        $parts = parse_url($destination);

        return is_array($parts) && isset($parts['path']) && str_starts_with($parts['path'], '/') && ! isset($parts['scheme']) && ! isset($parts['host']) && ! str_contains($destination, '\\') && preg_match('/[\r\n]/', $destination) !== 1;
    }

    private function swapImageUploads(int $first, int $second): void
    {
        $firstUpload = $this->imageUploads[$first] ?? null;
        $secondUpload = $this->imageUploads[$second] ?? null;
        unset($this->imageUploads[$first], $this->imageUploads[$second]);
        if ($firstUpload !== null) {
            $this->imageUploads[$second] = $firstUpload;
        }
        if ($secondUpload !== null) {
            $this->imageUploads[$first] = $secondUpload;
        }
    }

    private function swapImageChangeNotices(int $first, int $second): void
    {
        $firstNotice = $this->imageChangeNotices[$first] ?? null;
        $secondNotice = $this->imageChangeNotices[$second] ?? null;
        unset($this->imageChangeNotices[$first], $this->imageChangeNotices[$second]);
        if ($firstNotice !== null) {
            $this->imageChangeNotices[$second] = $firstNotice;
        }
        if ($secondNotice !== null) {
            $this->imageChangeNotices[$first] = $secondNotice;
        }
    }

    private function restorePreviewDraft(mixed $draft): void
    {
        if ($draft === null) {
            return;
        }

        abort_unless(is_array($draft) && is_int($draft['width'] ?? null) && $draft['width'] > 0 && is_int($draft['height'] ?? null) && $draft['height'] > 0 && is_array($draft['elements'] ?? null) && is_string($draft['imageToken'] ?? null) && is_string($draft['newContentName'] ?? null) && is_string($draft['loadedVersion'] ?? null), 422, 'Content preview draft is invalid.');

        $this->elements = $this->normalizeElements($draft['elements']);
        $this->renderedPreviewToken = is_string($draft['editorPreviewToken'] ?? null) ? $draft['editorPreviewToken'] : null;
        $this->newContentName = $draft['newContentName'];
        $this->loadedVersion = $draft['loadedVersion'];
        $this->previewSignature = is_string($draft['editorPreviewSignature'] ?? null) ? $draft['editorPreviewSignature'] : null;
        $this->previewHasMissingImages = ($draft['editorPreviewMissingImages'] ?? false) === true;
        $warnings = $draft['editorPreviewWarnings'] ?? [];
        abort_unless(is_array($warnings) && array_is_list($warnings), 422, 'Editor preview warnings are invalid.');
        foreach ($warnings as $warning) {
            abort_unless(is_string($warning), 422, 'Editor preview warnings are invalid.');
        }
        $this->previewWarnings = $warnings;
        $notices = $draft['imageChangeNotices'] ?? [];
        abort_unless(is_array($notices), 422, 'Image change notices are invalid.');
        foreach ($notices as $index => $notice) {
            abort_unless(is_int($index) && in_array($notice, ['uploaded', 'removed'], true), 422, 'Image change notices are invalid.');
        }
        $this->imageChangeNotices = $notices;
    }

    /**
     * @return array{name: string, type: string, x: int, y: int, width: int, height: int, anchor: string, rotation: int, enabled: bool, style: array<string, mixed>, settings: array<string, mixed>}
     */
    private function defaultElement(string $type, int $number): array
    {
        return [
            'name' => (string) __('Element :number', ['number' => $number]),
            'type' => $type,
            'x' => 0,
            'y' => 0,
            'width' => 160,
            'height' => $type === 'qr' ? 160 : 48,
            'anchor' => 'top-left',
            'rotation' => 0,
            'enabled' => true,
            'style' => [
                'color' => '#000000',
                'font_family' => 'lato',
                'font_size' => 24,
                'bold' => false,
                'italic' => false,
                'underline' => false,
                'align' => 'left',
                'vertical_align' => 'top',
                'line_spacing' => 0,
                'character_spacing' => 0,
                'wrap' => true,
                'max_lines' => null,
            ],
            'settings' => $this->defaultSettings($type),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function defaultSettings(string $type): array
    {
        $settings = match ($type) {
            'text' => ['text' => ''],
            'datetime' => ['date_time_value' => 'date', 'date_time_format' => 'Y-m-d', 'prefix' => '', 'suffix' => ''],
            'news' => ['source' => '', 'items' => 5],
            'weather' => ['location' => '', 'units' => 'metric'],
            'calendar' => ['source' => '', 'days' => 7],
            'image' => ['source_type' => 'upload', 'asset' => '', 'url' => '', 'mode' => 'contain', 'palette_mode' => 'all', 'palette_color' => '#000000'],
            'shape' => [
                'shape' => 'rectangle',
                'fill_type' => 'solid',
                'fill_color' => '#000000',
                'fill_color_2' => '#FFFFFF',
                'stroke_color' => '#000000',
                'stroke_width' => 1,
                'gradient_type' => 'linear',
                'gradient_angle' => 0,
                'gradient_center_x' => 50,
                'gradient_center_y' => 50,
                'corners' => 5,
                'inner_radius_ratio' => 0.45,
            ],
            'icon' => ['icon' => 'house'],
            'qr' => ['value' => '', 'qr_type' => 'text', 'qr_data' => ['security' => 'WPA', 'hidden' => false], 'color' => '#000000', 'inverted' => false],
            'barcode' => ['value' => '', 'format' => 'code128', 'show_text' => true],
            'chart' => ['chart_type' => 'bar', 'data' => '1,2,3'],
            default => [],
        };

        if (in_array($type, self::LOCALIZED_ELEMENT_TYPES, true)) {
            $settings['language'] = 'en';
        }
        if (in_array($type, ['text', 'datetime', 'icon', 'shape', 'image'], true)) {
            $settings['dithering'] = in_array($type, ['text', 'datetime', 'icon'], true) ? 'none' : 'blue-noise';
        }

        return $settings;
    }

    private function validateElements(): void
    {
        $this->validate($this->elementRules());
        $errors = [];
        foreach ($this->elements as $index => $element) {
            if (($element['type'] ?? null) === 'barcode') {
                $settings = $element['settings'] ?? null;
                $width = $element['width'] ?? null;
                abort_unless(is_array($settings) && is_numeric($width), 422, 'Invalid barcode element.');

                try {
                    $value = $settings['value'] ?? '';
                    $format = $settings['format'] ?? 'code128';
                    throw_unless(is_string($value) && is_string($format), RuntimeException::class, 'Invalid barcode element.');
                    $modules = BarcodePattern::encode($value, $format);
                    if ($modules !== '' && strlen($modules) > (int) $width) {
                        $errors["elements.$index.settings.value"] = [__('The barcode does not fit within its element. Increase its width.')];
                    }
                } catch (ValidationException $exception) {
                    foreach ($exception->errors() as $field => $messages) {
                        $errors["elements.$index.settings.$field"] = $messages;
                    }
                }

                continue;
            }
            if (($element['type'] ?? null) !== 'qr') {
                continue;
            }

            $settings = $element['settings'] ?? null;
            $width = $element['width'] ?? null;
            $height = $element['height'] ?? null;
            abort_unless(is_array($settings) && is_numeric($width) && is_numeric($height), 422, 'Invalid QR code element.');

            try {
                $value = QrCodePayload::make($settings);
                if ($value !== '' && QrCodeMatrix::fromValue($value)->getWidth() + 8 > min((int) $width, (int) $height)) {
                    $errors["elements.$index.settings.qr_type"] = [__('The QR code does not fit within its element. Increase its width and height.')];
                }
            } catch (ValidationException $exception) {
                foreach ($exception->errors() as $field => $messages) {
                    $key = match ($field) {
                        'type' => 'qr_type',
                        'data' => 'qr_data',
                        default => str_starts_with($field, 'data.') ? 'qr_data.'.substr($field, 5) : $field,
                    };
                    $errors["elements.$index.settings.$key"] = $messages;
                }
            }
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @return array<string, array<int, string|\Closure|\Illuminate\Validation\Rules\In>>
     */
    private function elementRules(): array
    {
        $rules = [
            'elements' => ['array', 'max:100'],
            'elements.*' => ['array'],
            'elements.*.name' => ['required', 'string', 'max:150'],
            'elements.*.type' => ['required', 'string', Rule::in(array_keys(self::ELEMENT_TYPES))],
            'elements.*.x' => ['required', 'integer', 'min:-4000', 'max:4000'],
            'elements.*.y' => ['required', 'integer', 'min:-4000', 'max:4000'],
            'elements.*.width' => ['required', 'integer', 'min:1', 'max:4000'],
            'elements.*.height' => ['required', 'integer', 'min:1', 'max:4000'],
            'elements.*.anchor' => ['required', 'string', Rule::in(array_keys(self::ANCHORS))],
            'elements.*.rotation' => ['required', 'numeric', 'min:-3600', 'max:3600'],
            'elements.*.enabled' => ['required', 'boolean'],
            'elements.*.style' => ['required', 'array'],
            'elements.*.style.color' => ['required', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'elements.*.style.font_family' => ['required', 'string', Rule::in(array_keys(ManagedFontCatalog::families()))],
            'elements.*.style.font_size' => ['required', 'integer', 'min:1', 'max:512'],
            'elements.*.style.bold' => ['required', 'boolean'],
            'elements.*.style.italic' => ['required', 'boolean'],
            'elements.*.style.underline' => ['required', 'boolean'],
            'elements.*.style.align' => ['required', 'string', Rule::in(['left', 'center', 'right'])],
            'elements.*.style.vertical_align' => ['required', 'string', Rule::in(['top', 'middle', 'bottom'])],
            'elements.*.style.line_spacing' => ['required', 'integer', 'min:0', 'max:100'],
            'elements.*.style.character_spacing' => ['required', 'numeric', 'min:-20', 'max:100'],
            'elements.*.style.wrap' => ['required', 'boolean'],
            'elements.*.style.max_lines' => ['nullable', 'integer', 'min:1', 'max:100'],
            'elements.*.settings' => ['required', 'array'],
            'elements.*.settings.text' => ['nullable', 'string', 'max:4000'],
            'elements.*.settings.format' => ['nullable', 'string', Rule::in(['weekday', 'date', 'time', 'datetime', 'ean', 'ean13', 'code128'])],
            'elements.*.settings.prefix' => ['nullable', 'string', 'max:100'],
            'elements.*.settings.suffix' => ['nullable', 'string', 'max:100'],
            'elements.*.settings.source' => ['nullable', 'string', 'max:150'],
            'elements.*.settings.items' => ['nullable', 'integer', 'min:1', 'max:20'],
            'elements.*.settings.location' => ['nullable', 'string', 'max:150'],
            'elements.*.settings.units' => ['nullable', 'string', Rule::in(['metric', 'imperial'])],
            'elements.*.settings.days' => ['nullable', 'integer', 'min:1', 'max:30'],
            'elements.*.settings.asset' => ['nullable', 'string', 'max:255'],
            'elements.*.settings.source_type' => ['nullable', 'string', Rule::in(['upload', 'url'])],
            'elements.*.settings.url' => ['nullable', 'url:http,https', 'max:2048'],
            'elements.*.settings.mode' => ['nullable', 'string', Rule::in(['fill', 'contain', 'cover', 'none'])],
            'elements.*.settings.dithering' => ['nullable', 'string', Rule::in(ElementDither::METHODS)],
            'elements.*.settings.palette_mode' => ['nullable', 'string', Rule::in(['all', 'single'])],
            'elements.*.settings.palette_color' => ['nullable', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'elements.*.settings.icon' => ['nullable', 'string', 'max:100'],
            'elements.*.settings.value' => ['nullable', 'string', 'max:2000'],
            'elements.*.settings.chart_type' => ['nullable', 'string', Rule::in(['bar', 'line', 'pie'])],
            'elements.*.settings.data' => ['nullable', 'string', 'max:2000'],
        ];

        foreach ($this->elements as $index => $element) {
            if (in_array($element['type'] ?? null, ['text', 'datetime', 'icon', 'shape', 'image'], true)) {
                $rules["elements.$index.settings.dithering"] = ['required', 'string', Rule::in(ElementDither::METHODS)];
            }
            if (($element['type'] ?? null) === 'image') {
                $rules["elements.$index.settings.palette_mode"] = ['required', 'string', Rule::in(['all', 'single'])];
                $rules["elements.$index.settings.palette_color"] = ['required', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'];
            }
            if ($this->contentLanguage === 'individual' && in_array($element['type'] ?? null, self::LOCALIZED_ELEMENT_TYPES, true)) {
                $rules["elements.$index.settings.language"] = ['required', 'string', Rule::in(['en', 'de'])];
            }

            if (($element['type'] ?? null) === 'icon') {
                $rules["elements.$index.settings.icon"] = ['required', 'string', 'max:100', Rule::in(LucideFont::names())];
            }

            if (($element['type'] ?? null) === 'qr') {
                $rules["elements.$index.settings.color"] = ['required', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'];
                $rules["elements.$index.settings.inverted"] = ['required', 'boolean'];
                $rules["elements.$index.settings.value"][] = function (string $attribute, mixed $value, \Closure $fail): void {
                    if ($value !== null && $value !== '' && (! is_string($value) || ! QrCodeMatrix::supportsValue($value))) {
                        $fail(
                            (string) __('QR code content must be valid UTF-8 and no more than :bytes bytes.', [
                                'bytes' => QrCodeMatrix::MAX_VALUE_BYTES,
                            ]),
                        );
                    }
                };
            }

            if (($element['type'] ?? null) === 'barcode') {
                $rules["elements.$index.settings.format"] = ['required', 'string', Rule::in(['code128', 'ean'])];
                $rules["elements.$index.settings.show_text"] = ['required', 'boolean'];
            }

            if (($element['type'] ?? null) === 'shape') {
                $settings = is_array($element['settings'] ?? null) ? $element['settings'] : [];
                $fields = ['shape', 'stroke_width'];
                if (! is_numeric($settings['stroke_width'] ?? null) || (float) $settings['stroke_width'] !== 0.0) {
                    $fields[] = 'stroke_color';
                }
                if (($settings['shape'] ?? null) !== 'line') {
                    $fields[] = 'fill_type';
                    if (($settings['fill_type'] ?? null) !== 'none') {
                        $fields[] = 'fill_color';
                    }
                    if (($settings['fill_type'] ?? null) === 'gradient') {
                        $fields = array_merge($fields, ['fill_color_2', 'gradient_type']);
                        $fields = array_merge($fields, ($settings['gradient_type'] ?? null) === 'radial' ? ['gradient_center_x', 'gradient_center_y'] : ['gradient_angle']);
                    }
                }
                if (in_array($settings['shape'] ?? null, ['polygon', 'star'], true)) {
                    $fields[] = 'corners';
                }
                if (($settings['shape'] ?? null) === 'star') {
                    $fields[] = 'inner_radius_ratio';
                }
                $shapeRules = [
                    'shape' => ['required', 'string', Rule::in(['rectangle', 'circle', 'line', 'polygon', 'star'])],
                    'fill_type' => ['required', 'string', Rule::in(['none', 'solid', 'gradient'])],
                    'fill_color' => ['required', 'string', 'regex:/^(#[0-9A-Fa-f]{6}|black|white|red|yellow)$/'],
                    'fill_color_2' => ['required', 'string', 'regex:/^(#[0-9A-Fa-f]{6}|black|white|red|yellow)$/'],
                    'stroke_color' => ['required', 'string', 'regex:/^(#[0-9A-Fa-f]{6}|black|white|red|yellow)$/'],
                    'stroke_width' => ['required', 'integer', 'min:0', 'max:100'],
                    'gradient_type' => ['required', 'string', Rule::in(['linear', 'radial'])],
                    'gradient_angle' => ['required', 'numeric', 'min:-360', 'max:360'],
                    'gradient_center_x' => ['required', 'numeric', 'min:0', 'max:100'],
                    'gradient_center_y' => ['required', 'numeric', 'min:0', 'max:100'],
                    'corners' => ['required', 'integer', 'min:3', 'max:100'],
                    'inner_radius_ratio' => ['required', 'numeric', 'min:0.01', 'max:0.99'],
                ];
                foreach ($fields as $field) {
                    $rules["elements.$index.settings.$field"] = $shapeRules[$field];
                }
            }

            if (($element['type'] ?? null) !== 'datetime') {
                continue;
            }

            $settings = is_array($element['settings'] ?? null) ? $element['settings'] : [];
            $value = $settings['date_time_value'] ?? null;
            $rules["elements.$index.settings.date_time_value"] = ['required', 'string', Rule::in(array_keys(DateTimeFormats::VALUES))];
            $rules["elements.$index.settings.date_time_format"] = ['required', 'string', 'max:100'];
            if (is_string($value) && isset(DateTimeFormats::FORMATS[$value]) && $value !== 'custom') {
                $rules["elements.$index.settings.date_time_format"][] = Rule::in(DateTimeFormats::allowedFormats($value));
            }
        }

        return $rules;
    }

    private function authorizeEditor(): Content
    {
        $content = Content::query()->findOrFail($this->contentId);
        Gate::authorize('update', $content);

        return $content;
    }

    private function loadContent(Content $content): void
    {
        $this->contentId = $content->id;
        $this->loadedVersion = $this->contentVersion($content);
        $this->contentName = $content->name;
        $this->contentLanguage = $content->language;
        $this->baseWidth = $content->base_width;
        $this->baseHeight = $content->base_height;
        $this->contentRotation = $content->rotation;
        $this->newContentName = $content->name.' copy';
        $this->layout = is_array($content->layout) ? $content->layout : [];

        $elements = $this->layout['elements'] ?? [];
        abort_unless(is_array($elements), 422, 'Content layout elements must be an array.');

        $this->elements = [];
        foreach (array_values($elements) as $index => $element) {
            abort_unless(is_array($element), 422, 'Content layout elements must contain objects.');
            $element = $this->normalizeElementData($element);

            $type = $element['type'] ?? 'text';
            abort_unless(is_string($type) && array_key_exists($type, self::ELEMENT_TYPES), 422, 'Content layout contains an unsupported element type.');
            $default = $this->defaultElement($type, $index + 1);
            $normalized = array_merge($default, $element);
            $storedStyle = is_array($element['style'] ?? null) ? $this->normalizeElementData($element['style']) : [];
            $normalized['style'] = array_merge($default['style'], $storedStyle);
            $storedFontFamily = $normalized['style']['font_family'];
            if (is_string($storedFontFamily)) {
                $normalized['style']['font_family'] = ManagedFontCatalog::normalize($storedFontFamily);
            }
            $storedColor = $normalized['style']['color'];
            if (is_string($storedColor) && array_key_exists($storedColor, LogicalColors::REFERENCE_HEX)) {
                $normalized['style']['color'] = LogicalColors::REFERENCE_HEX[$storedColor];
            }
            $storedSettings = is_array($element['settings'] ?? null) ? $this->normalizeElementData($element['settings']) : [];
            if ($type === 'shape') {
                unset($storedSettings['corner_radius']);
            }
            $normalized['settings'] = array_merge($this->defaultSettings($type), $storedSettings);
            if ($type === 'barcode' && $normalized['settings']['format'] === 'ean13') {
                $normalized['settings']['format'] = 'ean';
            }
            if ($type === 'image') {
                $normalized['settings']['mode'] = match ($normalized['settings']['mode']) {
                    'crop' => 'cover',
                    'fit' => 'contain',
                    default => $normalized['settings']['mode'],
                };
            }
            if ($type === 'icon' && $normalized['settings']['icon'] === 'home') {
                $normalized['settings']['icon'] = 'house';
            }
            if ($type === 'datetime' && ! array_key_exists('date_time_value', $storedSettings)) {
                $legacyValue = $normalized['settings']['format'] ?? 'date';
                if (is_string($legacyValue) && isset(DateTimeFormats::FORMATS[$legacyValue])) {
                    $normalized['settings']['date_time_value'] = $legacyValue;
                    $normalized['settings']['date_time_format'] = DateTimeFormats::FORMATS[$legacyValue][0];
                    if (is_string($normalized['settings']['prefix']) && trim($normalized['settings']['prefix']) !== '') {
                        $normalized['settings']['prefix'] = trim($normalized['settings']['prefix']).' ';
                    }
                    unset($normalized['settings']['format']);
                }
            }
            $this->elements[] = $normalized;
        }

        $this->originalElementsSignature = $this->elementsSignature();
        $this->originalNewContentName = $this->newContentName;
        $this->previewSignature = null;
        $this->conflictMessage = null;
    }

    /**
     * @param  array<mixed, mixed>  $elements
     * @return array<int, array<string, mixed>>
     */
    private function normalizeElements(array $elements): array
    {
        $normalizedElements = [];
        foreach ($elements as $element) {
            abort_unless(is_array($element), 422, 'Content preview draft elements must contain objects.');
            $normalizedElements[] = $this->normalizeElementData($element);
        }

        return $normalizedElements;
    }

    /**
     * @param  array<mixed, mixed>  $element
     * @return array<string, mixed>
     */
    private function normalizeElementData(array $element): array
    {
        $normalized = [];
        foreach ($element as $key => $value) {
            abort_unless(is_string($key), 422, 'Content layout element keys must be strings.');
            $normalized[$key] = $value;
        }

        return $normalized;
    }

    private function contentVersion(Content $content): string
    {
        return hash(
            'sha256',
            json_encode(
                [
                    'name' => $content->name,
                    'base_width' => $content->base_width,
                    'base_height' => $content->base_height,
                    'rotation' => $content->rotation,
                    'language' => $content->language,
                    'layout' => $content->layout,
                ],
                JSON_THROW_ON_ERROR,
            ),
        );
    }

    private function elementsSignature(): string
    {
        return hash('sha256', serialize($this->elements));
    }
};
?>

<section class="flex flex-col gap-6" x-data="{ editorDirty: @js($this->hasUnsavedChanges()), navigationApproved: false, imageUploading: false }" x-on:input="editorDirty = true; navigationApproved = false"
    x-on:change="editorDirty = true; navigationApproved = false" x-on:livewire-upload-start="imageUploading = true"
    x-on:livewire-upload-finish="imageUploading = false" x-on:livewire-upload-error="imageUploading = false"
    x-on:livewire-upload-cancel="imageUploading = false"
    x-on:click="
        const target = $event.target instanceof Element ? $event.target : null;
        navigationApproved = target !== null && target.closest('[data-navigation-approved]') !== null;
        if (target !== null && target.closest('[data-editor-change]')) editorDirty = true;
    "
    x-on:content-editor-clean.window="editorDirty = false"
    x-on:content-editor-state.window="editorDirty = $event.detail.dirty"
    x-on:click.document.capture="
        const target = $event.target instanceof Element ? $event.target : null;
        const approvedAction = target?.closest('[data-navigation-approved]');
        if (approvedAction) {
            navigationApproved = true;
            return;
        }
        navigationApproved = false;
        const link = target?.closest('a[href]');
        if (!editorDirty || !link || $event.button !== 0 || $event.metaKey || $event.ctrlKey || $event.shiftKey || $event.altKey || link.target || link.hasAttribute('download')) return;
        const destination = new URL(link.href, window.location.href);
        if (destination.origin !== window.location.origin || (destination.pathname === window.location.pathname && destination.search === window.location.search)) return;
        $event.preventDefault();
        $event.stopImmediatePropagation();
        $wire.requestNavigation(destination.pathname + destination.search + destination.hash, true);
    "
    x-on:popstate.window="navigationApproved = false"
    x-on:livewire:navigate.document="
        if (navigationApproved) {
            navigationApproved = false;
            return;
        }
        if (!editorDirty) return;
        const destination = $event.detail.url;
        $event.preventDefault();
        $wire.requestNavigation(destination.pathname + destination.search + destination.hash, true);
    "
    x-on:beforeunload.window="
        if (!editorDirty) return;
        $event.preventDefault();
        $event.returnValue = '';
    ">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <flux:heading size="xl">{{ __('Content editor') }}: {{ $contentName }}</flux:heading>
            <flux:subheading>
                {{ __('Edit layout elements using forms. Their order controls front-to-back drawing order.') }}
            </flux:subheading>
        </div>
        <div class="flex flex-wrap gap-2">
            <flux:button variant="outline" href="{{ route('contents.show', $contentId) }}" wire:navigate>
                {{ __('Back to content') }}
            </flux:button>
            <flux:button variant="outline" href="{{ route('contents.settings', $contentId) }}" wire:navigate>
                {{ __('Settings') }}
            </flux:button>
            <flux:button icon="check" wire:click="save" x-bind:disabled="imageUploading"
                x-bind:class="editorDirty ? 'ring-2 ring-amber-500 ring-offset-2 dark:ring-amber-400' : ''">
                {{ __('Save layout') }}
            </flux:button>
        </div>
    </div>

    @if ($conflictMessage)
        <flux:callout variant="warning" icon="exclamation-triangle">
            <flux:callout.heading>{{ __('The content changed while you were editing.') }}</flux:callout.heading>
            <flux:callout.text>{{ $conflictMessage }}</flux:callout.text>
            <x-slot name="actions">
                <flux:button size="sm" variant="outline" wire:click="reloadLatest" x-bind:disabled="imageUploading"
                    wire:confirm="{{ __('Discard your unsaved changes and reload the latest version?') }}">
                    {{ __('Reload latest') }}
                </flux:button>
            </x-slot>
        </flux:callout>
    @endif

    @error('preview')
        <flux:callout variant="danger">{{ $message }}</flux:callout>
    @enderror
    @if (!$errors->has('preview') && $this->isPreviewCurrent() && $previewWarnings !== [])
        <flux:callout variant="warning">
            @foreach ($previewWarnings as $warning)
                <flux:callout.text>{{ $warning }}</flux:callout.text>
            @endforeach
        </flux:callout>
    @endif
    @error('conflict')
        <flux:callout variant="warning">{{ $message }}</flux:callout>
    @enderror

    <div class="grid gap-6 xl:grid-cols-[minmax(0,1.3fr)_minmax(20rem,0.7fr)]">
        <div class="flex flex-col gap-4">
            @forelse ($elements as $index => $element)
                <article wire:key="element-{{ $index }}"
                    class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
                        <div class="flex items-center gap-2">
                            <flux:heading size="lg">{{ $element['name'] }}</flux:heading>
                            <flux:badge>{{ $this->supportedElementTypes()[$element['type']] ?? $element['type'] }}
                            </flux:badge>
                        </div>
                        <div class="flex gap-1">
                            <flux:button size="sm" variant="ghost" icon="chevron-up"
                                aria-label="{{ __('Move element up') }}"
                                wire:click="moveElementUp({{ $index }})"
                                x-bind:disabled="imageUploading || @js($index === 0)"
                                data-editor-change="true" />
                            <flux:button size="sm" variant="ghost" icon="chevron-down"
                                aria-label="{{ __('Move element down') }}"
                                wire:click="moveElementDown({{ $index }})"
                                x-bind:disabled="imageUploading || @js($index === count($elements) - 1)"
                                data-editor-change="true" />
                            <flux:button size="sm" variant="danger" icon="trash"
                                aria-label="{{ __('Delete element') }}"
                                wire:click="deleteElement({{ $index }})" x-bind:disabled="imageUploading"
                                wire:confirm="{{ __('Delete this element?') }}" data-editor-change="true" />
                        </div>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <div class="lg:col-span-2">
                            <flux:input wire:model="elements.{{ $index }}.name"
                                label="{{ __('Element name') }}" required maxlength="150" />
                        </div>
                        <div class="lg:col-span-2">
                            <flux:select label="{{ __('Type') }}" x-bind:disabled="imageUploading"
                                wire:change="changeElementType({{ $index }}, $event.target.value)">
                                @foreach ($this->supportedElementTypes() as $type => $label)
                                    <flux:select.option :value="$type" :selected="$element['type'] === $type">
                                        {{ __($label) }}
                                    </flux:select.option>
                                @endforeach
                            </flux:select>
                        </div>
                    </div>

                    <div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <flux:input wire:model="elements.{{ $index }}.x" type="number"
                            label="{{ __('X position') }}" min="-4000" max="4000" />
                        <flux:input wire:model="elements.{{ $index }}.y" type="number"
                            label="{{ __('Y position') }}" min="-4000" max="4000" />
                        <flux:input wire:model="elements.{{ $index }}.width" type="number"
                            label="{{ __('Width') }}" min="1" max="4000" />
                        <flux:input wire:model="elements.{{ $index }}.height" type="number"
                            label="{{ __('Height') }}" min="1" max="4000" />
                    </div>

                    <div class="mt-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <flux:select wire:model="elements.{{ $index }}.anchor" label="{{ __('Anchor') }}">
                            @foreach ($this->anchors() as $anchor => $label)
                                <flux:select.option :value="$anchor">{{ __($label) }}</flux:select.option>
                            @endforeach
                        </flux:select>
                        <flux:input wire:model="elements.{{ $index }}.rotation" type="number" step="any"
                            label="{{ __('Rotation (degrees)') }}" min="-3600" max="3600" />
                        <div class="self-center">
                            <flux:checkbox wire:model="elements.{{ $index }}.enabled"
                                label="{{ __('Enabled') }}" />
                        </div>
                        @if ($contentLanguage === 'individual' && in_array($element['type'], self::LOCALIZED_ELEMENT_TYPES, true))
                            <flux:select wire:model="elements.{{ $index }}.settings.language"
                                label="{{ __('Element language') }}">
                                <flux:select.option value="en">{{ __('English') }}</flux:select.option>
                                <flux:select.option value="de">{{ __('German') }}</flux:select.option>
                            </flux:select>
                        @endif
                    </div>

                    <hr class="my-4 border-zinc-200 dark:border-zinc-700" />

                    @if (in_array($element['type'], ['text', 'datetime', 'icon', 'shape', 'image'], true) &&
                            ($element['type'] !== 'shape' || ($element['settings']['shape'] ?? 'rectangle') !== 'line'))
                        <div class="mb-4 grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                            <flux:select wire:model="elements.{{ $index }}.settings.dithering"
                                label="{{ $element['type'] === 'shape' ? __('Fill dithering') : __('Dithering') }}">
                                <flux:select.option value="none">{{ __('Off') }}</flux:select.option>
                                <flux:select.option value="blue-noise">{{ __('Blue Noise') }}</flux:select.option>
                                <flux:select.option value="floyd-steinberg">{{ __('Floyd–Steinberg') }}
                                </flux:select.option>
                                <flux:select.option value="ordered">{{ __('4×4 Bayer') }}</flux:select.option>
                                <flux:select.option value="atkinson">{{ __('Atkinson') }}</flux:select.option>
                                <flux:select.option value="jarvis">{{ __('Jarvis') }}</flux:select.option>
                                <flux:select.option value="stucki">{{ __('Stucki') }}</flux:select.option>
                            </flux:select>
                            <flux:error name="elements.{{ $index }}.settings.dithering" />
                        </div>
                    @endif

                    @if (in_array($element['type'], ['text', 'datetime', 'icon'], true))
                        @if ($element['type'] !== 'icon')
                            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                                <flux:select wire:model="elements.{{ $index }}.style.font_family"
                                    label="{{ __('Font family') }}">
                                    @foreach ($this->fontFamilies() as $family => $label)
                                        <flux:select.option :value="$family">{{ __($label) }}
                                        </flux:select.option>
                                    @endforeach
                                </flux:select>
                                <div class="self-center">
                                    <flux:checkbox wire:model="elements.{{ $index }}.style.bold"
                                        label="{{ __('Bold') }}" />
                                </div>
                                <div class="self-center">
                                    <flux:checkbox wire:model="elements.{{ $index }}.style.italic"
                                        label="{{ __('Italic') }}" />
                                </div>
                                <div class="self-center">
                                    <flux:checkbox wire:model="elements.{{ $index }}.style.underline"
                                        label="{{ __('Underlined') }}" />
                                </div>
                            </div>
                        @endif
                        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">

                            <flux:input wire:model="elements.{{ $index }}.style.font_size" type="number"
                                label="{{ __('Size') }}" min="1" max="512" />
                            <flux:field>
                                <flux:label>{{ __('Color (HEX)') }}</flux:label>
                                <flux:input.group>
                                    <flux:input wire:model="elements.{{ $index }}.style.color"
                                        placeholder="#000000" />
                                    <flux:dropdown position="bottom" align="end">
                                        <flux:button type="button" variant="outline" icon="chevron-down"
                                            aria-label="{{ __('Choose logical color') }}"
                                            title="{{ __('Choose logical color') }}" />
                                        <flux:menu>
                                            @foreach ($this->logicalColors() as $color => $label)
                                                <flux:menu.item as="button" type="button"
                                                    wire:click="setLogicalColor({{ $index }}, '{{ $color }}')"
                                                    data-editor-change="true">
                                                    {{ $label }}
                                                </flux:menu.item>
                                            @endforeach
                                        </flux:menu>
                                    </flux:dropdown>
                                </flux:input.group>
                                <flux:error name="elements.{{ $index }}.style.color" />
                            </flux:field>
                            <flux:select wire:model="elements.{{ $index }}.style.align"
                                label="{{ __('Horizontal alignment') }}">
                                <flux:select.option value="left">{{ __('Left') }}</flux:select.option>
                                <flux:select.option value="center">{{ __('Center') }}</flux:select.option>
                                <flux:select.option value="right">{{ __('Right') }}</flux:select.option>
                            </flux:select>
                            <flux:select wire:model="elements.{{ $index }}.style.vertical_align"
                                label="{{ __('Vertical alignment') }}">
                                <flux:select.option value="top">{{ __('Top') }}</flux:select.option>
                                <flux:select.option value="middle">{{ __('Middle') }}</flux:select.option>
                                <flux:select.option value="bottom">{{ __('Bottom') }}</flux:select.option>
                            </flux:select>
                        </div>
                        @if ($element['type'] === 'text')
                            <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                                <flux:input wire:model="elements.{{ $index }}.style.character_spacing"
                                    type="number" step="any" label="{{ __('Character spacing (px)') }}"
                                    min="-20" max="100" />
                                <flux:input wire:model="elements.{{ $index }}.style.line_spacing"
                                    type="number" label="{{ __('Line spacing (px)') }}" min="0"
                                    max="100" />
                                <flux:input wire:model="elements.{{ $index }}.style.max_lines" type="number"
                                    label="{{ __('Maximum lines') }}" min="1" max="100" />
                                <div class="self-center">
                                    <flux:checkbox wire:model="elements.{{ $index }}.style.wrap"
                                        label="{{ __('Wrap text') }}" />
                                </div>
                            </div>
                            <flux:textarea wire:model="elements.{{ $index }}.settings.text"
                                label="{{ __('Text') }}" maxlength="4000" />
                        @endif
                    @elseif (!in_array($element['type'], ['shape', 'image', 'qr', 'barcode'], true))
                        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                            <flux:input wire:model="elements.{{ $index }}.style.font_size" type="number"
                                label="{{ __('Size') }}" min="1" max="512" />
                            <flux:field>
                                <flux:label>{{ __('Color (HEX)') }}</flux:label>
                                <flux:input.group>
                                    <flux:input wire:model="elements.{{ $index }}.style.color"
                                        placeholder="#000000" />
                                    <flux:dropdown position="bottom" align="end">
                                        <flux:button type="button" variant="outline" icon="chevron-down"
                                            aria-label="{{ __('Choose logical color') }}"
                                            title="{{ __('Choose logical color') }}" />
                                        <flux:menu>
                                            @foreach ($this->logicalColors() as $color => $label)
                                                <flux:menu.item as="button" type="button"
                                                    wire:click="setLogicalColor({{ $index }}, '{{ $color }}')"
                                                    data-editor-change="true">
                                                    {{ $label }}
                                                </flux:menu.item>
                                            @endforeach
                                        </flux:menu>
                                    </flux:dropdown>
                                </flux:input.group>
                                <flux:error name="elements.{{ $index }}.style.color" />
                            </flux:field>
                            <flux:select wire:model="elements.{{ $index }}.style.align"
                                label="{{ __('Horizontal alignment') }}">
                                <flux:select.option value="left">{{ __('Left') }}</flux:select.option>
                                <flux:select.option value="center">{{ __('Center') }}</flux:select.option>
                                <flux:select.option value="right">{{ __('Right') }}</flux:select.option>
                            </flux:select>
                            <div class="flex flex-wrap items-end gap-4">
                                <flux:checkbox wire:model="elements.{{ $index }}.style.bold"
                                    label="{{ __('Bold') }}" />
                                <flux:checkbox wire:model="elements.{{ $index }}.style.italic"
                                    label="{{ __('Italic') }}" />
                            </div>
                        </div>
                    @endif

                    @if ($element['type'] !== 'text')
                        <div class="mt-4">
                            @if ($element['type'] === 'datetime')
                                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                                    <flux:select label="{{ __('Date/time value') }}"
                                        wire:change="changeDateTimeValue({{ $index }}, $event.target.value)">
                                        @foreach (DateTimeFormats::VALUES as $value => $label)
                                            <flux:select.option :value="$value"
                                                :selected="$element['settings']['date_time_value'] === $value">
                                                {{ __($label) }}
                                            </flux:select.option>
                                        @endforeach
                                    </flux:select>
                                    @if ($element['settings']['date_time_value'] === 'custom')
                                        <flux:field>
                                            <flux:label>{{ __('Format') }}</flux:label>
                                            <flux:description>
                                                <flux:link href="https://www.php.net/manual/en/datetime.format.php"
                                                    target="_blank" rel="noopener noreferrer">
                                                    {{ __('PHP date format') }}</flux:link>
                                            </flux:description>
                                            <flux:input
                                                wire:model="elements.{{ $index }}.settings.date_time_format"
                                                wire:key="date-time-format-{{ $index }}-custom"
                                                maxlength="100" />
                                            <flux:error
                                                name="elements.{{ $index }}.settings.date_time_format" />
                                        </flux:field>
                                    @else
                                        @php($formatExample = new DateTimeImmutable('2026-07-14 16:05:09 UTC'))
                                        <flux:select
                                            wire:model="elements.{{ $index }}.settings.date_time_format"
                                            wire:key="date-time-format-{{ $index }}-{{ $element['settings']['date_time_value'] }}"
                                            label="{{ __('Format (examples)') }}">
                                            @foreach (DateTimeFormats::selectableFormats($element['settings']['date_time_value'], $element['settings']['date_time_format']) as $format)
                                                <flux:select.option :value="$format">
                                                    {{ $formatExample->format($format) }}</flux:select.option>
                                            @endforeach
                                        </flux:select>
                                    @endif
                                    <flux:input wire:model="elements.{{ $index }}.settings.prefix"
                                        label="{{ __('Prefix') }}" maxlength="100" />
                                    <flux:input wire:model="elements.{{ $index }}.settings.suffix"
                                        label="{{ __('Suffix') }}" maxlength="100" />
                                </div>
                            @elseif ($element['type'] === 'news')
                                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                                    <flux:input wire:model="elements.{{ $index }}.settings.source"
                                        label="{{ __('Data source key') }}" maxlength="150" />
                                    <flux:input wire:model="elements.{{ $index }}.settings.items"
                                        type="number" label="{{ __('Number of items') }}" min="1"
                                        max="20" />
                                </div>
                            @elseif ($element['type'] === 'weather')
                                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                                    <flux:input wire:model="elements.{{ $index }}.settings.location"
                                        label="{{ __('Location') }}" maxlength="150" />
                                    <flux:select wire:model="elements.{{ $index }}.settings.units"
                                        label="{{ __('Units') }}">
                                        <flux:select.option value="metric">{{ __('Metric') }}</flux:select.option>
                                        <flux:select.option value="imperial">{{ __('Imperial') }}
                                        </flux:select.option>
                                    </flux:select>
                                </div>
                            @elseif ($element['type'] === 'calendar')
                                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                                    <flux:input wire:model="elements.{{ $index }}.settings.source"
                                        label="{{ __('Calendar source key') }}" maxlength="150" />
                                    <flux:input wire:model="elements.{{ $index }}.settings.days"
                                        type="number" label="{{ __('Days to show') }}" min="1"
                                        max="30" />
                                </div>
                            @elseif ($element['type'] === 'image')
                                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                                    <flux:select wire:model.live="elements.{{ $index }}.settings.palette_mode"
                                        label="{{ __('Image colors') }}">
                                        <flux:select.option value="all">{{ __('All display colors') }}
                                        </flux:select.option>
                                        <flux:select.option value="single">{{ __('One color and background') }}
                                        </flux:select.option>
                                    </flux:select>
                                    @if (($element['settings']['palette_mode'] ?? 'all') === 'single')
                                        <flux:field>
                                            <flux:label>{{ __('Image color (HEX)') }}</flux:label>
                                            <flux:input.group>
                                                <flux:input
                                                    wire:model="elements.{{ $index }}.settings.palette_color"
                                                    placeholder="#000000" />
                                                <flux:dropdown position="bottom" align="end">
                                                    <flux:button type="button" variant="outline" icon="chevron-down"
                                                        aria-label="{{ __('Choose logical color') }}" />
                                                    <flux:menu>
                                                        @foreach ($this->logicalColors() as $color => $label)
                                                            <flux:menu.item as="button" type="button"
                                                                wire:click="setImagePaletteColor({{ $index }}, '{{ $color }}')"
                                                                data-editor-change="true">{{ $label }}
                                                            </flux:menu.item>
                                                        @endforeach
                                                    </flux:menu>
                                                </flux:dropdown>
                                            </flux:input.group>
                                            <flux:error name="elements.{{ $index }}.settings.palette_color" />
                                        </flux:field>
                                    @endif
                                    <flux:select wire:model.live="elements.{{ $index }}.settings.mode"
                                        label="{{ __('Image display mode') }}">
                                        <flux:select.option value="fill">{{ __('Fill') }}</flux:select.option>
                                        <flux:select.option value="contain">{{ __('Contain') }}</flux:select.option>
                                        <flux:select.option value="cover">{{ __('Cover') }}</flux:select.option>
                                        <flux:select.option value="none">{{ __('None') }}</flux:select.option>
                                    </flux:select>
                                    @if (($element['settings']['mode'] ?? 'contain') !== 'fill')
                                        <flux:select wire:model="elements.{{ $index }}.style.align"
                                            label="{{ __('Horizontal alignment') }}">
                                            <flux:select.option value="left">{{ __('Left') }}
                                            </flux:select.option>
                                            <flux:select.option value="center">{{ __('Center') }}
                                            </flux:select.option>
                                            <flux:select.option value="right">{{ __('Right') }}
                                            </flux:select.option>
                                        </flux:select>
                                        <flux:select wire:model="elements.{{ $index }}.style.vertical_align"
                                            label="{{ __('Vertical alignment') }}">
                                            <flux:select.option value="top">{{ __('Top') }}
                                            </flux:select.option>
                                            <flux:select.option value="middle">{{ __('Middle') }}
                                            </flux:select.option>
                                            <flux:select.option value="bottom">{{ __('Bottom') }}
                                            </flux:select.option>
                                        </flux:select>
                                    @endif
                                    <flux:select wire:model.live="elements.{{ $index }}.settings.source_type"
                                        x-bind:disabled="imageUploading" label="{{ __('Image source') }}">
                                        <flux:select.option value="upload">{{ __('Upload') }}</flux:select.option>
                                        <flux:select.option value="url">{{ __('URL') }}</flux:select.option>
                                    </flux:select>
                                    <div class="contents"
                                        wire:key="image-source-fields-{{ $index }}-{{ $element['settings']['source_type'] ?? 'upload' }}">
                                        @if (($element['settings']['source_type'] ?? 'upload') === 'url')
                                            <div class="col-span-full">
                                                <flux:input wire:model="elements.{{ $index }}.settings.url"
                                                    type="url" label="{{ __('Direct image URL') }}"
                                                    maxlength="2048" />
                                            </div>
                                        @else
                                            <div>
                                                <flux:input type="file"
                                                    wire:model="imageUploads.{{ $index }}"
                                                    x-bind:disabled="imageUploading"
                                                    wire:key="image-upload-{{ $index }}"
                                                    x-on:livewire-upload-finish="$el.value = ''"
                                                    x-on:livewire-upload-error="$el.value = ''"
                                                    label="{{ __('Image upload') }}" accept="image/*" />
                                                <flux:text wire:loading
                                                    wire:target="imageUploads.{{ $index }}">
                                                    {{ __('Uploading image...') }}
                                                </flux:text>
                                                <flux:error name="imageUploads.{{ $index }}" />
                                            </div>
                                            @if (is_string($element['settings']['asset'] ?? null) && $element['settings']['asset'] !== '')
                                                <div>
                                                    <flux:text>{{ __('Uploaded image') }}</flux:text>
                                                    <img src="{{ route('contents.uploaded-image', ['content' => $contentId, 'asset' => basename($element['settings']['asset'], '.png')]) }}"
                                                        alt="{{ __('Uploaded image') }}"
                                                        class="h-20 w-20 rounded border border-zinc-200 object-contain dark:border-zinc-700" />
                                                </div>
                                            @endif
                                            <div class="flex flex-col items-start gap-2">
                                                @if (is_string($element['settings']['asset'] ?? null) && $element['settings']['asset'] !== '')
                                                    <flux:button size="sm"
                                                        wire:click="deleteImage({{ $index }})"
                                                        x-bind:disabled="imageUploading">
                                                        {{ __('Delete') }}
                                                    </flux:button>
                                                @endif
                                                @if (($imageChangeNotices[$index] ?? null) === 'uploaded')
                                                    <flux:text>
                                                        {{ __('Save the layout to apply the uploaded image.') }}
                                                    </flux:text>
                                                @elseif (($imageChangeNotices[$index] ?? null) === 'removed')
                                                    <flux:text>{{ __('Save the layout to apply removal.') }}
                                                    </flux:text>
                                                @endif
                                            </div>
                                        @endif
                                    </div>
                                </div>
                            @elseif ($element['type'] === 'shape')
                                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                                    <flux:select wire:model.live="elements.{{ $index }}.settings.shape"
                                        label="{{ __('Shape') }}">
                                        <flux:select.option value="rectangle">{{ __('Rectangle') }}
                                        </flux:select.option>
                                        <flux:select.option value="circle">{{ __('Circle') }}</flux:select.option>
                                        <flux:select.option value="line">{{ __('Line') }}</flux:select.option>
                                        <flux:select.option value="polygon">{{ __('Polygon') }}</flux:select.option>
                                        <flux:select.option value="star">{{ __('Star') }}</flux:select.option>
                                    </flux:select>
                                    @if (in_array($element['settings']['shape'], ['polygon', 'star'], true))
                                        <flux:input wire:model="elements.{{ $index }}.settings.corners"
                                            type="number" min="3" max="100"
                                            label="{{ __('Corners / points') }}" />
                                    @endif
                                    @if ($element['settings']['shape'] === 'star')
                                        <flux:input
                                            wire:model="elements.{{ $index }}.settings.inner_radius_ratio"
                                            type="number" step="0.01" min="0.01" max="0.99"
                                            label="{{ __('Inner / outer radius ratio') }}" />
                                    @endif
                                    <flux:input wire:model.live="elements.{{ $index }}.settings.stroke_width"
                                        type="number" label="{{ __('Stroke width') }}" min="0"
                                        max="100" />
                                    @if (!is_numeric($element['settings']['stroke_width']) || (float) $element['settings']['stroke_width'] !== 0.0)
                                        <flux:field>
                                            <flux:label>{{ __('Stroke color') }}</flux:label>
                                            <flux:input.group>
                                                <flux:input
                                                    wire:model="elements.{{ $index }}.settings.stroke_color"
                                                    placeholder="#000000" />
                                                <flux:dropdown position="bottom" align="end">
                                                    <flux:button type="button" variant="outline" icon="chevron-down"
                                                        aria-label="{{ __('Choose logical color') }}" />
                                                    <flux:menu>
                                                        @foreach ($this->logicalColors() as $color => $colorLabel)
                                                            <flux:menu.item as="button" type="button"
                                                                wire:click="setShapeColor({{ $index }}, 'stroke_color', '{{ $color }}')"
                                                                data-editor-change="true">{{ $colorLabel }}
                                                            </flux:menu.item>
                                                        @endforeach
                                                    </flux:menu>
                                                </flux:dropdown>
                                            </flux:input.group>
                                            <flux:error name="elements.{{ $index }}.settings.stroke_color" />
                                        </flux:field>
                                    @endif
                                    @if ($element['settings']['shape'] !== 'line')
                                        <flux:select
                                            wire:model.live="elements.{{ $index }}.settings.fill_type"
                                            label="{{ __('Fill') }}">
                                            <flux:select.option value="none">{{ __('None') }}
                                            </flux:select.option>
                                            <flux:select.option value="solid">{{ __('Solid') }}
                                            </flux:select.option>
                                            <flux:select.option value="gradient">{{ __('Gradient') }}
                                            </flux:select.option>
                                        </flux:select>
                                    @endif
                                    @foreach (['fill_color' => __('Fill color 1'), 'fill_color_2' => __('Fill color 2')] as $field => $label)
                                        @if (
                                            $element['settings']['shape'] !== 'line' &&
                                                $element['settings']['fill_type'] !== 'none' &&
                                                ($field !== 'fill_color_2' || $element['settings']['fill_type'] === 'gradient'))
                                            <flux:field>
                                                <flux:label>{{ $label }}</flux:label>
                                                <flux:input.group>
                                                    <flux:input
                                                        wire:model="elements.{{ $index }}.settings.{{ $field }}"
                                                        placeholder="#000000" />
                                                    <flux:dropdown position="bottom" align="end">
                                                        <flux:button type="button" variant="outline"
                                                            icon="chevron-down"
                                                            aria-label="{{ __('Choose logical color') }}" />
                                                        <flux:menu>
                                                            @foreach ($this->logicalColors() as $color => $colorLabel)
                                                                <flux:menu.item as="button" type="button"
                                                                    wire:click="setShapeColor({{ $index }}, '{{ $field }}', '{{ $color }}')"
                                                                    data-editor-change="true">{{ $colorLabel }}
                                                                </flux:menu.item>
                                                            @endforeach
                                                        </flux:menu>
                                                    </flux:dropdown>
                                                </flux:input.group>
                                                <flux:error
                                                    name="elements.{{ $index }}.settings.{{ $field }}" />
                                            </flux:field>
                                        @endif
                                    @endforeach
                                    @if ($element['settings']['shape'] !== 'line' && $element['settings']['fill_type'] === 'gradient')
                                        <flux:select
                                            wire:model.live="elements.{{ $index }}.settings.gradient_type"
                                            label="{{ __('Gradient type') }}">
                                            <flux:select.option value="linear">{{ __('Linear') }}
                                            </flux:select.option>
                                            <flux:select.option value="radial">{{ __('Radial') }}
                                            </flux:select.option>
                                        </flux:select>
                                        @if ($element['settings']['gradient_type'] === 'linear')
                                            <flux:input
                                                wire:model="elements.{{ $index }}.settings.gradient_angle"
                                                type="number" step="any" min="-360" max="360"
                                                label="{{ __('Gradient angle (degrees)') }}" />
                                        @else
                                            <flux:input
                                                wire:model="elements.{{ $index }}.settings.gradient_center_x"
                                                type="number" step="any" min="0" max="100"
                                                label="{{ __('Gradient center X (%)') }}" />
                                            <flux:input
                                                wire:model="elements.{{ $index }}.settings.gradient_center_y"
                                                type="number" step="any" min="0" max="100"
                                                label="{{ __('Gradient center Y (%)') }}" />
                                        @endif
                                    @endif
                                </div>
                            @elseif ($element['type'] === 'icon')
                                <flux:field>
                                    <flux:label>{{ __('Lucide icon name') }}</flux:label>
                                    <flux:description>
                                        <flux:link href="https://lucide.dev/icons/" target="_blank"
                                            rel="noopener noreferrer">
                                            {{ __('Browse Lucide icons') }}</flux:link>
                                    </flux:description>
                                    <flux:input wire:model="elements.{{ $index }}.settings.icon"
                                        maxlength="100" />
                                    <flux:error name="elements.{{ $index }}.settings.icon" />
                                </flux:field>
                            @elseif ($element['type'] === 'qr')
                                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                                    <flux:select wire:model.live="elements.{{ $index }}.settings.qr_type"
                                        label="{{ __('QR code type') }}">
                                        @foreach (QrCodePayload::TYPES as $qrType => $label)
                                            <flux:select.option :value="$qrType">{{ __($label) }}
                                            </flux:select.option>
                                        @endforeach
                                    </flux:select>
                                    <flux:field>
                                        <flux:label>{{ __('Color (HEX)') }}</flux:label>
                                        <flux:input.group>
                                            <flux:input wire:model="elements.{{ $index }}.settings.color"
                                                placeholder="#000000" />
                                            <flux:dropdown position="bottom" align="end">
                                                <flux:button type="button" variant="outline" icon="chevron-down"
                                                    aria-label="{{ __('Choose logical color') }}"
                                                    title="{{ __('Choose logical color') }}" />
                                                <flux:menu>
                                                    @foreach ($this->logicalColors() as $color => $label)
                                                        <flux:menu.item as="button" type="button"
                                                            wire:click="setQrColor({{ $index }}, '{{ $color }}')"
                                                            data-editor-change="true">
                                                            {{ $label }}
                                                        </flux:menu.item>
                                                    @endforeach
                                                </flux:menu>
                                            </flux:dropdown>
                                        </flux:input.group>
                                        <flux:error name="elements.{{ $index }}.settings.color" />
                                    </flux:field>
                                    <div class="self-center">
                                        <flux:checkbox wire:model="elements.{{ $index }}.settings.inverted"
                                            label="{{ __('Inverted') }}" />
                                        <flux:error name="elements.{{ $index }}.settings.inverted" />
                                    </div>
                                    <div class="col-span-full">
                                        <flux:text>
                                            {{ __('Colored or inverted QR codes may not be readable by every scanner. Ensure sufficient contrast and test the code.') }}
                                        </flux:text>
                                    </div>
                                    <div wire:key="qr-fields-{{ $index }}-{{ $element['settings']['qr_type'] ?? 'text' }}"
                                        class="contents">
                                        @switch($element['settings']['qr_type'] ?? 'text')
                                            @case('text')
                                                <div class="col-span-full">
                                                    <flux:textarea wire:model="elements.{{ $index }}.settings.value"
                                                        label="{{ __('QR code value') }}" maxlength="2000" />
                                                </div>
                                            @break

                                            @case('url')
                                                <div class="col-span-full">
                                                    <flux:input
                                                        wire:model="elements.{{ $index }}.settings.qr_data.url"
                                                        type="url" label="{{ __('URL') }}" placeholder="https://"
                                                        maxlength="2000" />
                                                </div>
                                            @break

                                            @case('call')
                                                <flux:input wire:model="elements.{{ $index }}.settings.qr_data.phone"
                                                    type="tel" label="{{ __('Phone number') }}"
                                                    placeholder="+43 123 456789" maxlength="50" />
                                            @break

                                            @case('geo')
                                                <flux:input
                                                    wire:model="elements.{{ $index }}.settings.qr_data.latitude"
                                                    type="number" step="any" min="-90" max="90"
                                                    label="{{ __('Latitude') }}" />
                                                <flux:input
                                                    wire:model="elements.{{ $index }}.settings.qr_data.longitude"
                                                    type="number" step="any" min="-180" max="180"
                                                    label="{{ __('Longitude') }}" />
                                            @break

                                            @case('vcard')
                                                <flux:input
                                                    wire:model="elements.{{ $index }}.settings.qr_data.first_name"
                                                    label="{{ __('First name') }}" maxlength="200" />
                                                <flux:input
                                                    wire:model="elements.{{ $index }}.settings.qr_data.last_name"
                                                    label="{{ __('Last name') }}" maxlength="200" />
                                                <flux:input
                                                    wire:model="elements.{{ $index }}.settings.qr_data.organization"
                                                    label="{{ __('Organization') }}" maxlength="200" />
                                                <flux:input wire:model="elements.{{ $index }}.settings.qr_data.phone"
                                                    type="tel" label="{{ __('Phone number') }}" maxlength="50" />
                                                <div class="lg:col-span-2">
                                                    <flux:input
                                                        wire:model="elements.{{ $index }}.settings.qr_data.email"
                                                        type="email" label="{{ __('Email') }}" maxlength="254" />
                                                </div>
                                                <div class="col-span-full">
                                                    <flux:input
                                                        wire:model="elements.{{ $index }}.settings.qr_data.url"
                                                        type="url" label="{{ __('URL') }}" maxlength="2000" />
                                                </div>
                                            @break

                                            @case('event')
                                                <div class="lg:col-span-2">
                                                    <flux:input
                                                        wire:model="elements.{{ $index }}.settings.qr_data.title"
                                                        label="{{ __('Event title') }}" maxlength="200" />
                                                </div>
                                                <flux:input
                                                    wire:model="elements.{{ $index }}.settings.qr_data.location"
                                                    label="{{ __('Location') }}" maxlength="500" />
                                                <div class="sm:col-start-1 lg:col-span-2">
                                                    <flux:input
                                                        wire:model="elements.{{ $index }}.settings.qr_data.start"
                                                        type="datetime-local" label="{{ __('Start') }}" />
                                                </div>
                                                <div class="lg:col-span-2">
                                                    <flux:input
                                                        wire:model="elements.{{ $index }}.settings.qr_data.end"
                                                        type="datetime-local" label="{{ __('End') }}" />
                                                </div>
                                                <div class="col-span-full">
                                                    <flux:text>{{ __('Event times are local times without a time zone.') }}
                                                    </flux:text>
                                                </div>
                                                <div class="col-span-full">
                                                    <flux:textarea
                                                        wire:model="elements.{{ $index }}.settings.qr_data.description"
                                                        label="{{ __('Description') }}" maxlength="2000" />
                                                </div>
                                            @break

                                            @case('wifi')
                                                <flux:input wire:model="elements.{{ $index }}.settings.qr_data.ssid"
                                                    label="{{ __('Network name (SSID)') }}" maxlength="32" />
                                                <flux:select
                                                    wire:model.live="elements.{{ $index }}.settings.qr_data.security"
                                                    label="{{ __('Security') }}">
                                                    <flux:select.option value="WPA">WPA / WPA2</flux:select.option>
                                                    <flux:select.option value="WEP">WEP</flux:select.option>
                                                    <flux:select.option value="nopass">{{ __('Open network') }}
                                                    </flux:select.option>
                                                </flux:select>
                                                @if (($element['settings']['qr_data']['security'] ?? 'WPA') !== 'nopass')
                                                    <flux:input
                                                        wire:model="elements.{{ $index }}.settings.qr_data.password"
                                                        label="{{ __('Password') }}" maxlength="255" />
                                                @endif
                                                <div class="self-center">
                                                    <flux:checkbox
                                                        wire:model="elements.{{ $index }}.settings.qr_data.hidden"
                                                        label="{{ __('Hidden network') }}" />
                                                </div>
                                                <div class="col-span-full">
                                                    <flux:text>
                                                        {{ __('The Wi-Fi password is embedded in the QR code and visible to anyone who can scan it.') }}
                                                    </flux:text>
                                                </div>
                                            @break
                                        @endswitch
                                    </div>
                                </div>
                            @elseif ($element['type'] === 'barcode')
                                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                                    <flux:input wire:model="elements.{{ $index }}.settings.value"
                                        label="{{ __('Barcode value') }}" maxlength="2000" />
                                    <flux:select wire:model="elements.{{ $index }}.settings.format"
                                        label="{{ __('Barcode format') }}">
                                        <flux:select.option value="code128">Code 128</flux:select.option>
                                        <flux:select.option value="ean">EAN</flux:select.option>
                                    </flux:select>
                                    <flux:error name="elements.{{ $index }}.settings.value" />
                                    <flux:error name="elements.{{ $index }}.settings.format" />
                                    <flux:field>
                                        <flux:label>{{ __('Color (HEX)') }}</flux:label>
                                        <flux:input.group>
                                            <flux:input wire:model="elements.{{ $index }}.style.color"
                                                placeholder="#000000" />
                                            <flux:dropdown position="bottom" align="end">
                                                <flux:button type="button" variant="outline" icon="chevron-down"
                                                    aria-label="{{ __('Choose logical color') }}"
                                                    title="{{ __('Choose logical color') }}" />
                                                <flux:menu>
                                                    @foreach ($this->logicalColors() as $color => $colorLabel)
                                                        <flux:menu.item as="button" type="button"
                                                            wire:click="setLogicalColor({{ $index }}, '{{ $color }}')"
                                                            data-editor-change="true">
                                                            {{ $colorLabel }}
                                                        </flux:menu.item>
                                                    @endforeach
                                                </flux:menu>
                                            </flux:dropdown>
                                        </flux:input.group>
                                        <flux:error name="elements.{{ $index }}.style.color" />
                                    </flux:field>
                                    <div class="self-center">
                                        <flux:checkbox wire:model="elements.{{ $index }}.settings.show_text"
                                            label="{{ __('Show human-readable text') }}" />
                                        <flux:error name="elements.{{ $index }}.settings.show_text" />
                                    </div>
                                    <div class="col-span-full">
                                        <flux:text>
                                            {{ __('EAN accepts 7 or 8 digits for EAN-8, or 12 or 13 digits for EAN-13. Missing check digits are added automatically. Code 128 supports printable ASCII characters.') }}
                                        </flux:text>
                                    </div>
                                </div>
                            @elseif ($element['type'] === 'chart')
                                <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                                    <flux:select wire:model="elements.{{ $index }}.settings.chart_type"
                                        label="{{ __('Chart type') }}">
                                        <flux:select.option value="bar">{{ __('Bar') }}</flux:select.option>
                                        <flux:select.option value="line">{{ __('Line') }}</flux:select.option>
                                        <flux:select.option value="pie">{{ __('Pie') }}</flux:select.option>
                                    </flux:select>
                                    <flux:input wire:model="elements.{{ $index }}.settings.data"
                                        label="{{ __('Data values') }}" maxlength="2000" />
                                </div>
                            @endif
                        </div>
                    @endif
                </article>
                @empty
                    <div
                        class="rounded-xl border border-dashed border-zinc-300 p-8 text-center text-zinc-500 dark:border-zinc-700">
                        {{ __('No elements yet. Add an element to begin building this content.') }}
                    </div>
                @endforelse

                <flux:button variant="outline" icon="plus" wire:click="addElement" data-editor-change="true">
                    {{ __('Add element') }}
                </flux:button>
            </div>

            <aside class="flex flex-col gap-4">
                <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                    <flux:heading size="lg">{{ __('Layout preview') }}</flux:heading>
                    <flux:subheading>
                        {{ __('This preview is rendered as a PNG with the selected fonts and typography settings.') }}
                    </flux:subheading>

                    @if ($this->isPreviewCurrent() && $this->previewImageUrl() !== null)
                        <div class="mt-4 overflow-auto rounded-lg bg-zinc-100 p-3 dark:bg-zinc-900">
                            <x-content-layout-canvas :src="$this->previewImageUrl()" :width="$this->previewWidth()" :height="$this->previewHeight()"
                                show-canvas-border />
                        </div>
                    @else
                        <div
                            class="mt-4 rounded-lg border border-dashed border-zinc-300 p-6 text-center text-sm text-zinc-500 dark:border-zinc-700">
                            {{ __('Press Preview to inspect the current element positions.') }}
                        </div>
                    @endif

                    <div class="mt-4 flex flex-wrap gap-3">
                        <flux:button variant="outline" icon="eye" wire:click="preview"
                            x-bind:disabled="imageUploading">
                            {{ __('Preview') }}
                        </flux:button>
                        <flux:button variant="outline" icon="eye" wire:click="preview(true)"
                            x-bind:disabled="imageUploading">
                            {{ __('Preview with border') }}
                        </flux:button>
                        <flux:button variant="outline" icon="eye" wire:click="openFinalView"
                            x-bind:disabled="imageUploading" data-navigation-approved="true">
                            {{ __('Final preview') }}
                        </flux:button>
                    </div>
                </div>

                @can('create', App\Models\Content::class)
                    <details class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                        <summary class="cursor-pointer font-medium">{{ __('Save as new content') }}</summary>
                        <form wire:submit="saveAsNew" x-on:submit="navigationApproved = true"
                            class="mt-4 flex flex-col gap-4">
                            <flux:input wire:model="newContentName" label="{{ __('New content name') }}" required
                                maxlength="150" />
                            <flux:button type="submit" variant="outline"
                                x-bind:disabled="imageUploading || @js(!$this->isPreviewCurrent())">
                                {{ __('Create copy') }}
                            </flux:button>
                        </form>
                    </details>
                @endcan
            </aside>
        </div>

        <flux:modal name="unsaved-navigation" wire:model="showNavigationConfirmation" :dismissible="false"
            :escapable="false" :closable="false" class="md:min-w-md">
            <div class="space-y-6">
                <div class="space-y-2">
                    <flux:heading size="lg">{{ __('Unsaved changes') }}</flux:heading>
                    <flux:text>
                        {{ __('Discard your changes and leave, or stay to save them.') }}
                    </flux:text>
                </div>

                @if ($errors->any())
                    <flux:callout variant="danger">
                        <ul class="list-inside list-disc space-y-1">
                            @foreach ($errors->all() as $message)
                                <li>{{ $message }}</li>
                            @endforeach
                        </ul>
                    </flux:callout>
                @endif

                <div class="flex flex-wrap justify-end gap-3">
                    <flux:button variant="outline" wire:click="stayOnEditor">
                        {{ __('Stay') }}
                    </flux:button>
                    <flux:button variant="danger" wire:click="discardChangesAndContinue" data-navigation-approved="true">
                        {{ __('Discard changes') }}
                    </flux:button>
                </div>
            </div>
        </flux:modal>
    </section>
