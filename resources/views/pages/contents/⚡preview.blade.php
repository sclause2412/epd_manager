<?php

use App\Models\Content;
use App\Services\Epd2\ContentLayoutRenderer;
use App\Services\Epd2\PreviewImageStore;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Final view')] class extends Component
{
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

    public function mount(Content $content, ContentLayoutRenderer $renderer, PreviewImageStore $previewImages): void
    {
        Gate::authorize('view', $content);

        $this->contentId = $content->id;
        $this->contentName = $content->name;
        $this->canEdit = Gate::allows('update', $content);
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
        $this->canvasWidth = in_array($this->contentRotation, [90, 270], true) ? $this->baseHeight : $this->baseWidth;
        $this->canvasHeight = in_array($this->contentRotation, [90, 270], true) ? $this->baseWidth : $this->baseHeight;

        $userId = Auth::id();
        abort_unless(is_string($userId), 403);
        $png = $renderer->render($this->elements, $this->baseWidth, $this->baseHeight, $this->contentRotation, language: $content->language, contentId: $content->id);
        $this->missingImages = $renderer->hasMissingImages();
        $this->imageToken = $previewImages->put($content->id, $userId, $png);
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

    <div class="overflow-auto rounded-xl border border-zinc-200 bg-zinc-100 p-4 dark:border-zinc-700 dark:bg-zinc-900">
        <x-content-layout-canvas :src="$this->imageUrl()" :width="$canvasWidth" :height="$canvasHeight" native-size />
    </div>
</section>
