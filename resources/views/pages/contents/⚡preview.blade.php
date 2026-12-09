<?php

declare(strict_types=1);

use App\Models\Content;
use App\Models\DisplayProfile;
use App\Services\Epd2\DisplayRasterEncoder;
use App\Services\Rendering\BaseContentRenderer;
use App\Services\Rendering\ContentLayoutRenderer;
use App\Services\Rendering\PreviewImageStore;
use App\Support\ContentDimensionValidator;
use App\Support\LogicalColors;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Session;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Final view')] class extends Component
{
    private const STAGES = [
        'original' => 'Original / Final preview',
        'base' => 'Base rendering',
        'resized' => 'Resize rendering',
        'reduced' => 'Palette / Dithering rendering',
        'composite' => 'Composite rendering',
    ];

    /** @var array<string, bool> */
    #[Locked]
    #[Session(key: 'final-preview-collapsed-stages')]
    public array $collapsedStages = [];

    public string $selectedProfileId = '';

    #[Locked]
    public string $baseImageToken = '';

    #[Locked]
    public string $dithering = 'none';

    /** @var array<string, string> */
    #[Locked]
    public array $stageImages = [];

    /** @var array{width: int, height: int, colors: list<string>}|null */
    #[Locked]
    public ?array $simulatedProfile = null;

    #[Locked]
    public string $contentId = '';

    #[Locked]
    public string $contentName = '';

    #[Locked]
    public string $newContentName = '';

    #[Locked]
    public string $loadedVersion = '';

    #[Locked]
    public int $baseWidth = 800;

    #[Locked]
    public int $baseHeight = 480;

    #[Locked]
    public int $contentRotation = 0;

    #[Locked]
    public int $canvasWidth = 800;

    #[Locked]
    public int $canvasHeight = 480;

    /** @var array<int, array<string, mixed>> */
    #[Locked]
    public array $elements = [];

    #[Locked]
    public bool $isDraft = false;

    #[Locked]
    public bool $canEdit = false;

    #[Locked]
    public bool $missingImages = false;

    #[Locked]
    public string $imageToken = '';

    #[Locked]
    public ?string $editorPreviewToken = null;

    #[Locked]
    public ?string $editorPreviewSignature = null;

    #[Locked]
    public bool $editorPreviewMissingImages = false;

    /** @var list<string> */
    #[Locked]
    public array $editorPreviewWarnings = [];

    /** @var array<int, string> */
    #[Locked]
    public array $imageChangeNotices = [];

    public function mount(Content $content, ContentLayoutRenderer $renderer, PreviewImageStore $previewImages, BaseContentRenderer $baseRenderer): void
    {
        Gate::authorize('view', $content);

        $this->contentId = $content->id;
        $this->contentName = $content->name;
        $this->canEdit = Gate::allows('update', $content);
        $this->dithering = $content->dithering;
        $draft = session()->pull('content-layout-preview-'.$content->id);

        if ($draft !== null) {
            abort_unless(is_array($draft) && is_int($draft['width'] ?? null) && is_int($draft['height'] ?? null) && is_int($draft['rotation'] ?? null) && is_array($draft['elements'] ?? null) && is_string($draft['newContentName'] ?? null) && is_string($draft['loadedVersion'] ?? null), 422, 'Content preview draft is invalid.');
            $this->baseWidth = $draft['width'];
            $this->baseHeight = $draft['height'];
            $this->contentRotation = $draft['rotation'];
            $this->elements = $this->normalizeElements($draft['elements']);
            $this->newContentName = $draft['newContentName'];
            $this->loadedVersion = $draft['loadedVersion'];
            $this->editorPreviewToken = is_string($draft['editorPreviewToken'] ?? null) ? $draft['editorPreviewToken'] : null;
            $this->editorPreviewSignature = is_string($draft['editorPreviewSignature'] ?? null) ? $draft['editorPreviewSignature'] : null;
            $this->editorPreviewMissingImages = ($draft['editorPreviewMissingImages'] ?? false) === true;
            $warnings = $draft['editorPreviewWarnings'] ?? [];
            abort_unless(is_array($warnings) && array_is_list($warnings), 422, 'Editor preview warnings are invalid.');
            foreach ($warnings as $warning) {
                abort_unless(is_string($warning), 422, 'Editor preview warnings are invalid.');
            }
            $this->editorPreviewWarnings = $warnings;
            $notices = $draft['imageChangeNotices'] ?? [];
            abort_unless(is_array($notices), 422, 'Image change notices are invalid.');
            foreach ($notices as $index => $notice) {
                abort_unless(is_int($index) && in_array($notice, ['uploaded', 'removed'], true), 422, 'Image change notices are invalid.');
            }
            $this->imageChangeNotices = $notices;
            $this->isDraft = true;
        } else {
            $this->baseWidth = $content->base_width;
            $this->baseHeight = $content->base_height;
            $this->contentRotation = $content->rotation;
            $layoutElements = $content->layout['elements'] ?? [];
            abort_unless(is_array($layoutElements), 422, 'Content layout elements must be an array.');

            $this->elements = $this->normalizeElements($layoutElements);
        }

        abort_unless(in_array($this->contentRotation, [0, 90, 180, 270], true), 422, 'Content rotation is invalid.');
        $this->canvasWidth = $this->baseWidth;
        $this->canvasHeight = $this->baseHeight;

        $userId = Auth::id();
        abort_unless(is_string($userId), 403);
        $width = $this->baseWidth;
        $height = $this->baseHeight;
        abort_unless($width >= 1 && $width <= 4000 && $height >= 1 && $height <= 4000, 422, 'Invalid preview dimensions.');
        $snapshotContent = clone $content;
        $snapshotContent->base_width = $width;
        $snapshotContent->base_height = $height;
        $snapshotContent->rotation = $this->contentRotation;
        $snapshotContent->layout = ['elements' => $this->elements];
        try {
            $snapshot = $baseRenderer->previewSnapshot($snapshotContent);
            throw_unless(is_string($snapshot->previewPng), RuntimeException::class, 'The original preview is missing.');
            $png = $snapshot->previewPng;
            $this->missingImages = $snapshot->missingImages;
            $this->baseImageToken = $previewImages->put($content->id, $userId, $snapshot->png, $snapshot->layers);
        } catch (RuntimeException $exception) {
            report($exception);
            $this->addError('simulation', __('The display pipeline could not prepare this layout. Original preview is still available.'));
            $png = $renderer->render($this->elements, $this->baseWidth, $this->baseHeight, language: $content->language, contentId: $content->id);
            $this->missingImages = $renderer->hasMissingImages();
        }
        $this->imageToken = $previewImages->put($content->id, $userId, $png);
    }

    public function simulateDisplay(DisplayRasterEncoder $encoder, PreviewImageStore $previewImages): void
    {
        $content = Content::query()->findOrFail($this->contentId);
        Gate::authorize('update', $content);
        $this->stageImages = [];
        $this->simulatedProfile = null;
        $this->resetErrorBag('simulation');
        $this->validate(['selectedProfileId' => ['required', 'string', \Illuminate\Validation\Rule::exists(DisplayProfile::class, 'id')]]);
        $profile = DisplayProfile::query()->findOrFail($this->selectedProfileId);
        if (! ContentDimensionValidator::isCompatible($this->baseWidth, $this->baseHeight, $content->allowed_width_min, $content->allowed_width_max, $content->allowed_height_min, $content->allowed_height_max, $content->aspect_ratio, (float) $content->aspect_ratio_tolerance, $profile->width, $profile->height, $this->contentRotation)) {
            $this->addError('selectedProfileId', __('This display profile is incompatible with the content dimensions or aspect ratio.'));

            return;
        }
        $userId = Auth::id();
        abort_unless(is_string($userId), 403);
        try {
            $snapshot = $previewImages->snapshot($this->contentId, $userId, $this->baseImageToken);
            if ($snapshot === null) {
                $this->addError('simulation', __('The preview snapshot is unavailable or has expired. Open Final preview again from the editor.'));

                return;
            }
            throw_unless(in_array($this->dithering, ['ordered', 'none'], true), RuntimeException::class, 'The content dithering setting is invalid.');
            $images = $encoder->previewStages($snapshot['png'], $profile->width, $profile->height, $this->contentRotation, array_map(LogicalColors::toHex(...), $profile->colors), $this->dithering === 'ordered', $snapshot['layers']);
            $tokens = [];
            foreach ($images as $stage => $png) {
                $tokens[$stage] = $previewImages->put($this->contentId, $userId, $png);
            }
        } catch (JsonException|RuntimeException $exception) {
            report($exception);
            $this->addError('simulation', __('Display simulation failed. Please try again or contact an administrator.'));

            return;
        }
        $this->stageImages = $tokens;
        $this->simulatedProfile = ['width' => $profile->width, 'height' => $profile->height, 'colors' => $profile->colors];
    }

    public function updatedSelectedProfileId(): void
    {
        Gate::authorize('update', Content::query()->findOrFail($this->contentId));
        $this->stageImages = [];
        $this->simulatedProfile = null;
        $this->resetErrorBag('selectedProfileId');
    }

    public function toggleStage(string $stage): void
    {
        Gate::authorize('view', Content::query()->findOrFail($this->contentId));
        abort_unless(array_key_exists($stage, self::STAGES), 422);
        if (isset($this->collapsedStages[$stage])) {
            unset($this->collapsedStages[$stage]);
        } else {
            $this->collapsedStages[$stage] = true;
        }
    }

    /** @return array<string, array{label: string, token: ?string, width: int, height: int}> */
    public function stages(): array
    {
        [$width, $height] = $this->simulatedProfile === null ? [$this->baseWidth, $this->baseHeight] : ContentDimensionValidator::contentOrientedDisplayDimensions($this->simulatedProfile['width'], $this->simulatedProfile['height'], $this->contentRotation);
        $stages = [];
        foreach (self::STAGES as $stage => $label) {
            $baseSize = in_array($stage, ['original', 'base'], true);
            $stages[$stage] = [
                'label' => $label,
                'token' => match ($stage) {
                    'original' => $this->imageToken,
                    'base' => $this->baseImageToken !== '' ? $this->baseImageToken : null,
                    default => $this->stageImages[$stage] ?? null,
                },
                'width' => $baseSize ? $this->baseWidth : $width,
                'height' => $baseSize ? $this->baseHeight : $height,
            ];
        }

        return $stages;
    }

    /** @return array{profiles: \Illuminate\Database\Eloquent\Collection<int, DisplayProfile>} */
    public function with(): array
    {
        $content = Content::query()->findOrFail($this->contentId);
        Gate::authorize('view', $content);

        return ['profiles' => Gate::allows('update', $content) ? DisplayProfile::query()->orderBy('width')->orderBy('height')->orderBy('id')->get() : new \Illuminate\Database\Eloquent\Collection];
    }

    public function imageUrl(): string
    {
        return route('contents.preview-image', [
            'content' => $this->contentId,
            'token' => $this->imageToken,
        ]);
    }

    public function backToEditor(): mixed
    {
        $content = Content::query()->findOrFail($this->contentId);
        Gate::authorize('update', $content);

        if ($this->isDraft) {
            session()->flash('content-layout-preview-'.$content->id, [
                'width' => $this->baseWidth,
                'height' => $this->baseHeight,
                'rotation' => $this->contentRotation,
                'imageToken' => $this->imageToken,
                'elements' => $this->elements,
                'newContentName' => $this->newContentName,
                'loadedVersion' => $this->loadedVersion,
                'missingImages' => $this->missingImages,
                'editorPreviewToken' => $this->editorPreviewToken,
                'editorPreviewSignature' => $this->editorPreviewSignature,
                'editorPreviewMissingImages' => $this->editorPreviewMissingImages,
                'editorPreviewWarnings' => $this->editorPreviewWarnings,
                'imageChangeNotices' => $this->imageChangeNotices,
            ]);
        }

        return $this->redirect(route('contents.editor', $content), navigate: true);
    }

    /**
     * @param  array<mixed, mixed>  $elements
     * @return array<int, array<string, mixed>>
     */
    private function normalizeElements(array $elements): array
    {
        $normalizedElements = [];
        foreach ($elements as $element) {
            abort_unless(is_array($element), 422, 'Content layout elements must contain objects.');

            $normalizedElement = [];
            foreach ($element as $key => $value) {
                abort_unless(is_string($key), 422, 'Content layout element keys must be strings.');
                $normalizedElement[$key] = $value;
            }

            $normalizedElements[] = $normalizedElement;
        }

        return $normalizedElements;
    }
};
?>

<section class="flex flex-col gap-6">
    <div class="flex flex-wrap items-center justify-between gap-4">
        <div>
            <flux:heading size="xl">{{ __('Final view') }}: {{ $contentName }}</flux:heading>
            <flux:subheading>
                {{ $isDraft ? __('Unsaved changes') : __('Saved layout') }}
                · {{ $canvasWidth }} × {{ $canvasHeight }} px
            </flux:subheading>
            <p class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">
                {{ __('Dynamic elements are shown as placeholders in this rendered layout preview.') }}
            </p>
        </div>
        @if ($canEdit)
            <flux:button variant="ghost" wire:click="backToEditor">
                {{ __('Back to editor') }}
            </flux:button>
        @else
            <flux:button variant="ghost" href="{{ route('contents.show', $contentId) }}" wire:navigate>
                {{ __('Back to content') }}
            </flux:button>
        @endif
    </div>

    @if ($canEdit)
        <form wire:submit="simulateDisplay"
            class="flex flex-col gap-4 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:select wire:model.live="selectedProfileId" label="{{ __('Simulated display') }}"
                placeholder="{{ __('Choose a display profile') }}">
                @foreach ($profiles as $profile)
                    <option value="{{ $profile->id }}" wire:key="display-option-{{ $profile->id }}">
                        {{ $profile->width }} × {{ $profile->height }} px · {{ implode(', ', $profile->colors) }}
                    </option>
                @endforeach
            </flux:select>
            <flux:text>
                {{ __('Choose one profile, then press Simulate display. Previews remain in unrotated content orientation.') }}
            </flux:text>
            @if ($profiles->isEmpty())
                <flux:text>{{ __('No display profiles are available. Ask an administrator to create one.') }}
                </flux:text>
            @endif
            <div class="flex flex-wrap gap-3">
                <flux:button type="submit" variant="primary" :disabled="$profiles->isEmpty()"
                    wire:loading.attr="disabled" wire:target="simulateDisplay">
                    {{ __('Simulate display') }}
                </flux:button>
                @can('manage-display-profiles')
                    <flux:button href="{{ route('display-profiles.index') }}" target="_blank" rel="noopener">
                        {{ __('Manage display profiles') }}
                    </flux:button>
                @endcan
            </div>
            <flux:text wire:loading wire:target="simulateDisplay" role="status">{{ __('Rendering display stages…') }}
            </flux:text>
        </form>
    @endif

    @error('simulation')
        <flux:callout variant="danger">{{ $message }}</flux:callout>
    @enderror

    @if ($simulatedProfile !== null)
        <flux:text>
            {{ __('Simulated display') }}: {{ $simulatedProfile['width'] }} × {{ $simulatedProfile['height'] }} px
            · {{ implode(', ', $simulatedProfile['colors']) }}
            · {{ __('Dithering') }}: {{ $dithering }}
        </flux:text>
    @endif

    @foreach ($this->stages() as $stage => $details)
        <div wire:key="preview-stage-{{ $stage }}"
            class="rounded-xl border border-zinc-200 dark:border-zinc-700">
            <flux:button variant="ghost" wire:click="toggleStage('{{ $stage }}')"
                :aria-expanded="isset($collapsedStages[$stage]) ? 'false' : 'true'"
                aria-controls="preview-stage-{{ $stage }}" class="w-full justify-start">
                {{ __(isset($collapsedStages[$stage]) ? 'Expand' : 'Collapse') }}: {{ __($details['label']) }}
            </flux:button>
            <div id="preview-stage-{{ $stage }}">
                @if (!isset($collapsedStages[$stage]))
                    <div class="flex flex-col gap-3 p-4">
                        @if ($details['token'] !== null)
                            <flux:text>{{ $details['width'] }} × {{ $details['height'] }} px</flux:text>
                            @if ($stage === 'reduced')
                                <flux:text>
                                    {{ __('Normal content without codes. Final composition preserves the original foreground/background layer order.') }}
                                </flux:text>
                            @endif
                            <div class="overflow-auto rounded-lg bg-zinc-100 p-4 dark:bg-zinc-900">
                                <x-content-layout-canvas :src="route('contents.preview-image', [
                                    'content' => $contentId,
                                    'token' => $details['token'],
                                ])" :width="$details['width']" :height="$details['height']"
                                    native-size />
                            </div>
                        @elseif ($stage === 'base')
                            <flux:text>{{ __('Base rendering is unavailable for this layout.') }}</flux:text>
                        @else
                            <flux:text>
                                {{ $canEdit ? __('Choose a display profile and press Simulate display.') : __('Display simulation requires edit permission.') }}
                            </flux:text>
                        @endif
                    </div>
                @endif
            </div>
        </div>
    @endforeach
</section>
