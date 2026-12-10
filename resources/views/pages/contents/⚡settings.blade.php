<?php

use App\Jobs\GenerateOverviewPreview;
use App\Models\Content;
use App\Models\LogicalColor;
use App\Models\User;
use App\Services\Images\ContentImages;
use App\Support\ContentDimensionValidator;
use App\Support\ContentPalette;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Content settings')] class extends Component
{
    #[Locked]
    public string $contentId = '';

    public string $name = '';

    public string $description = '';

    public int $baseWidth = 800;

    public int $baseHeight = 480;

    public string $renderingMode = 'live';

    public ?int $scheduleInterval = null;

    /** @var list<string> */
    public array $selectedColorIds = [];

    public int $rotation = 0;

    public string $language = 'en';

    public bool $active = true;

    public int $targetWidth = 800;

    public int $targetHeight = 480;

    public string $scaling = 'proportional';

    public function mount(Content $content): void
    {
        Gate::authorize('settings', $content);
        $this->contentId = $content->id;
        $this->targetWidth = $content->base_width;
        $this->targetHeight = $content->base_height;
        $this->name = $content->name;
        $this->description = $content->description ?? '';
        $this->baseWidth = $content->base_width;
        $this->baseHeight = $content->base_height;
        $this->rotation = $content->rotation;
        $this->renderingMode = $content->rendering_mode;
        $this->scheduleInterval = $content->schedule_interval;
        $this->language = $content->language;
        $this->active = $content->active;
        $this->selectedColorIds = $this->assignedColorIds($content);
    }

    public function duplicate(ContentImages $images): mixed
    {
        $content = Content::query()->findOrFail($this->contentId);
        Gate::authorize('update', $content);
        Gate::authorize('create', Content::class);
        $user = Auth::user();
        abort_unless($user instanceof User, 403);
        $this->validate([
            'targetWidth' => ['required', 'integer', 'min:1', 'max:4000'],
            'targetHeight' => ['required', 'integer', 'min:1', 'max:4000'],
            'scaling' => ['required', 'string', 'in:center,proportional,stretch'],
        ]);
        ContentDimensionValidator::validateBaseDimensions($this->targetWidth, $this->targetHeight);

        $copiedContentId = null;
        try {
            $duplicated = DB::transaction(function () use ($user, $images, &$copiedContentId): Content {
                $content = Content::query()->lockForUpdate()->findOrFail($this->contentId);
                Gate::authorize('update', $content);
                $colors = DB::table('content_logical_color')
                    ->where('content_id', $content->id)
                    ->get(['logical_color_id']);
                if ($colors->isEmpty()) {
                    throw ValidationException::withMessages(['scaling' => __('Save at least one content color before duplicating.')]);
                }
                $layout = is_array($content->layout) ? $this->scaleLayout($content->layout, $content->base_width, $content->base_height, $this->targetWidth, $this->targetHeight, $this->scaling) : null;
                $duplicated = new Content([
                    'name' => $content->name,
                    'description' => $content->description,
                    'active' => true,
                    'base_width' => $this->targetWidth,
                    'base_height' => $this->targetHeight,
                    'rotation' => $content->rotation,
                    'rendering_mode' => $content->rendering_mode,
                    'schedule_interval' => $content->schedule_interval,
                    'language' => $content->language,
                    'data_source' => $content->data_source,
                    'layout' => null,
                ]);
                $duplicated->creator_id = $user->id;
                $duplicated->creator_name = $user->name;
                $duplicated->last_editor_id = $user->id;
                $duplicated->last_editor_name = $user->name;
                $duplicated->last_changed_at = now();
                $duplicated->save();
                if ($layout !== null) {
                    $copiedContentId = $duplicated->id;
                    $duplicated->layout = $images->copyLayout($layout, $content->id, $duplicated->id);
                    $duplicated->save();
                }
                $duplicated->users()->attach($user->id);

                foreach ($colors as $color) {
                    DB::table('content_logical_color')->insert([
                        'content_id' => $duplicated->id,
                        'logical_color_id' => $color->logical_color_id,
                    ]);
                }
                if ($layout !== null) {
                    dispatch(new GenerateOverviewPreview($duplicated->id, GenerateOverviewPreview::layoutHash($duplicated)));
                }

                return $duplicated;
            });
        } catch (\Throwable $exception) {
            if ($copiedContentId !== null) {
                report_unless(Storage::disk('local')->deleteDirectory('content-images/'.$copiedContentId), new \RuntimeException('Could not remove images from the failed content duplication.'));
            }

            throw $exception;
        }

        return $this->redirect(route('contents.editor', $duplicated), navigate: true);
    }

    public function save(): mixed
    {
        $content = Content::query()->findOrFail($this->contentId);
        Gate::authorize('update', $content);
        $this->name = trim($this->name);
        $this->description = trim($this->description);
        $this->validate([
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:2000'],
            'baseWidth' => ['required', 'integer', 'min:1', 'max:4000'],
            'baseHeight' => ['required', 'integer', 'min:1', 'max:4000'],
            'rotation' => ['required', 'integer', 'in:0,90,180,270'],
            'renderingMode' => ['required', 'string', 'in:live,scheduled'],
            'scheduleInterval' => ['nullable', 'required_if:renderingMode,scheduled', 'integer', 'min:1', 'max:4294967295'],
            'language' => ['required', 'string', 'in:de,en,individual'],
            'active' => ['required', 'boolean'],
            'selectedColorIds' => ['required', 'array', 'list', 'min:1', 'max:255'],
            'selectedColorIds.*' => ['required', 'string', 'distinct'],
        ]);
        ContentDimensionValidator::validateBaseDimensions($this->baseWidth, $this->baseHeight);

        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        DB::transaction(function () use ($user): void {
            $colors = LogicalColor::query()->whereIn('id', $this->selectedColorIds)->orderBy('id')->lockForUpdate()->get();
            if ($colors->count() !== count($this->selectedColorIds) || $colors->contains(fn (LogicalColor $color): bool => strtolower(trim($color->name)) === 'white')) {
                throw ValidationException::withMessages(['selectedColorIds' => __('Select valid, non-white logical colors.')]);
            }

            $content = Content::query()->lockForUpdate()->findOrFail($this->contentId);
            Gate::authorize('update', $content);
            $existingColors = $this->assignedColorIds($content);
            $selectedColors = $this->selectedColorIds;
            sort($existingColors);
            sort($selectedColors);
            $colorsChanged = $existingColors !== $selectedColors;
            $removedColors = array_diff($existingColors, $selectedColors);
            $elements = $content->layout['elements'] ?? [];
            throw_unless(is_array($elements), RuntimeException::class, 'Invalid content layout.');
            if (array_intersect($removedColors, ContentPalette::usedColorIds($elements)) !== []) {
                throw ValidationException::withMessages([
                    'selectedColorIds' => __('Replace this color in the editor before removing it from the content, including under Other stored colors.'),
                ]);
            }
            $content->fill([
                'name' => $this->name,
                'description' => $this->description === '' ? null : $this->description,
                'active' => $this->active,
                'base_width' => $this->baseWidth,
                'base_height' => $this->baseHeight,
                'rotation' => $this->rotation,
                'rendering_mode' => $this->renderingMode,
                'schedule_interval' => $this->scheduleInterval,
                'language' => $this->language,
            ]);

            if ($content->isDirty() || $colorsChanged) {
                $content->last_editor_id = $user->id;
                $content->last_editor_name = $user->name;
                $content->last_changed_at = now();
                $content->save();
            }

            if ($colorsChanged) {
                DB::table('content_logical_color')->where('content_id', $content->id)->delete();
                foreach ($this->selectedColorIds as $colorId) {
                    DB::table('content_logical_color')->insert([
                        'content_id' => $content->id,
                        'logical_color_id' => $colorId,
                    ]);
                }
            }
        });

        session()->flash('content-settings-status', __('Content settings saved.'));

        return $this->redirect(route('contents.settings', $content), navigate: true);
    }

    /** @return array{content: Content, canEdit: bool, colors: \Illuminate\Database\Eloquent\Collection<string, LogicalColor>} */
    public function with(): array
    {
        $content = Content::query()->findOrFail($this->contentId);
        Gate::authorize('settings', $content);

        return [
            'content' => $content,
            'canEdit' => Gate::allows('update', $content),
            'colors' => LogicalColor::query()->orderBy('name')->get()->reject(fn (LogicalColor $color): bool => strtolower(trim($color->name)) === 'white')->keyBy('id'),
        ];
    }

    /** @return list<string> */
    private function assignedColorIds(Content $content): array
    {
        $ids = [];
        foreach (DB::table('content_logical_color')->where('content_id', $content->id)->pluck('logical_color_id') as $id) {
            throw_unless(is_string($id), RuntimeException::class, 'Invalid assigned logical color.');
            $ids[] = $id;
        }

        return $ids;
    }

    /**
     * @param  array<string, mixed>  $layout
     * @return array<string, mixed>
     */
    private function scaleLayout(array $layout, int $sourceWidth, int $sourceHeight, int $targetWidth, int $targetHeight, string $scaling): array
    {
        if (! array_key_exists('elements', $layout)) {
            return $layout;
        }

        throw_unless(is_array($layout['elements']), ValidationException::withMessages(['scaling' => __('The source layout is invalid.')]));
        $scaleX = $scaling === 'center' ? 1 : $targetWidth / $sourceWidth;
        $scaleY = $scaling === 'center' ? 1 : $targetHeight / $sourceHeight;
        if ($scaling === 'proportional') {
            $scaleX = $scaleY = min($scaleX, $scaleY);
        }
        $offsetX = ($targetWidth - $sourceWidth * $scaleX) / 2;
        $offsetY = ($targetHeight - $sourceHeight * $scaleY) / 2;

        foreach ($layout['elements'] as $index => $element) {
            throw_unless(is_array($element), ValidationException::withMessages(['scaling' => __('The source layout is invalid.')]));
            foreach (['x' => [$scaleX, $offsetX, -4000, 4000], 'y' => [$scaleY, $offsetY, -4000, 4000], 'width' => [$scaleX, 0, 1, 4000], 'height' => [$scaleY, 0, 1, 4000]] as $key => [$scale, $offset, $min, $max]) {
                $element[$key] = $this->scaledValue($element[$key] ?? null, $scale, $offset, $min, $max);
            }
            if (is_array($element['style'] ?? null)) {
                foreach (['font_size' => [$scaleY, 1, 512], 'line_spacing' => [$scaleY, 0, 100], 'character_spacing' => [$scaleX, -20, 100]] as $key => [$scale, $min, $max]) {
                    if (array_key_exists($key, $element['style'])) {
                        $element['style'][$key] = $this->scaledValue($element['style'][$key], $scale, 0, $min, $max, $key !== 'character_spacing');
                    }
                }
            }
            if (is_array($element['settings'] ?? null) && array_key_exists('stroke_width', $element['settings'])) {
                $element['settings']['stroke_width'] = $this->scaledValue($element['settings']['stroke_width'], min($scaleX, $scaleY), 0, 0, 100);
            }
            $layout['elements'][$index] = $element;
        }

        return $layout;
    }

    private function scaledValue(mixed $value, float $scale, float $offset, int $min, int $max, bool $integer = true): int|float
    {
        if (! is_numeric($value)) {
            throw ValidationException::withMessages(['scaling' => __('The source layout contains invalid dimensions.')]);
        }
        $result = round((float) $value * $scale + $offset, $integer ? 0 : 2);
        if (! is_finite($result) || $result < $min || $result > $max) {
            throw ValidationException::withMessages(['scaling' => __('The selected dimensions would put an element outside the editor limits.')]);
        }

        return $integer ? (int) $result : $result;
    }
};
?>

<section>
    <div class="mx-auto w-full max-w-3xl">
        <flux:heading size="xl">{{ __('Content settings') }}</flux:heading>

        @if (session('content-settings-status'))
            <p role="status" class="mt-4 text-green-700 dark:text-green-400">{{ session('content-settings-status') }}</p>
        @endif
        @unless ($canEdit)
            <p class="mt-4 text-sm text-zinc-500">{{ __('You have read-only access to these settings.') }}</p>
        @endunless

        <form wire:submit="save" class="mt-6 flex flex-col gap-5">
            <div class="flex flex-wrap justify-end gap-3">
                <flux:button variant="outline" href="{{ route('contents.index') }}" wire:navigate>
                    {{ __('Back to contents') }}
                </flux:button>
                @if ($canEdit)
                    <flux:button variant="outline" href="{{ route('contents.editor', $content) }}" wire:navigate>
                        {{ __('Editor') }}
                    </flux:button>
                @endif
                @can('delete', $content)
                    <span
                        class="self-center text-sm text-zinc-500">{{ __('Content deletion is not available yet.') }}</span>
                    <flux:button type="button" variant="danger" disabled>{{ __('Delete') }}</flux:button>
                @endcan
                @if ($canEdit)
                    <flux:button type="submit" wire:loading.attr="disabled" wire:target="save">{{ __('Save') }}
                    </flux:button>
                @endif
            </div>
            <fieldset @disabled(!$canEdit) class="flex flex-col gap-5">
                <flux:input wire:model="name" label="{{ __('Name') }}" required maxlength="150" />
                <flux:textarea wire:model="description" label="{{ __('Description') }}" maxlength="2000" />
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <flux:input wire:model.live="baseWidth" type="number" label="{{ __('Base width') }}"
                        min="1" max="4000" required />
                    <flux:input wire:model.live="baseHeight" type="number" label="{{ __('Base height') }}"
                        min="1" max="4000" required />
                </div>
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <flux:select wire:model.live="rotation" label="{{ __('Rotation') }}">
                        @foreach ([0, 90, 180, 270] as $rotation)
                            <flux:select.option wire:key="rotation-{{ $rotation }}" value="{{ $rotation }}">
                                {{ $rotation }}°</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:select wire:model="language" label="{{ __('Language') }}">
                        <flux:select.option value="en">English</flux:select.option>
                        <flux:select.option value="de">German</flux:select.option>
                        <flux:select.option value="individual">Individual</flux:select.option>
                    </flux:select>
                </div>
                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <flux:select wire:model.live="renderingMode" label="{{ __('Rendering mode') }}">
                        <flux:select.option value="live">Live</flux:select.option>
                        <flux:select.option value="scheduled">Scheduled</flux:select.option>
                    </flux:select>
                    @if ($renderingMode === 'scheduled')
                        <flux:input wire:model="scheduleInterval" type="number" label="{{ __('Interval (minutes)') }}"
                            min="1" max="4294967295" required />
                    @endif
                </div>
                <flux:checkbox wire:model="active" label="{{ __('Active') }}" :disabled="!$canEdit"
                    :aria-disabled="$canEdit ? null : 'true'" />
                <div class="flex flex-col gap-3">
                    <flux:heading size="sm">{{ __('Content colors') }}</flux:heading>
                    <p class="text-sm text-zinc-500">
                        {{ __('Select at least one color. White is always available and is not a color plane.') }}</p>
                    @foreach ($colors as $color)
                        <flux:checkbox wire:key="color-{{ $color->id }}" wire:model.live="selectedColorIds"
                            value="{{ $color->id }}" :label="$color->name . ' (' . $color->reference_hex . ')'"
                            :disabled="!$canEdit" :aria-disabled="$canEdit ? null : 'true'" />
                    @endforeach
                    <flux:error name="selectedColorIds" />
                    <flux:error name="selectedColorIds.*" />
                </div>
            </fieldset>
        </form>

        @if ($canEdit && Gate::allows('create', App\Models\Content::class))
            <details class="mt-6 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                <summary class="cursor-pointer font-medium">{{ __('Duplicate content') }}</summary>
                <p class="mt-4 text-sm text-zinc-500">{{ __('Duplication uses the last saved content settings.') }}</p>
                <p class="mt-2 text-sm text-zinc-500">
                    {{ __('When stretching, font size follows the vertical scale; glyphs are not stretched horizontally.') }}
                </p>
                <form wire:submit="duplicate" class="mt-4 grid gap-4 sm:grid-cols-4">
                    <flux:input wire:model="targetWidth" type="number" label="{{ __('Target width') }}" min="1"
                        max="4000" required />
                    <flux:input wire:model="targetHeight" type="number" label="{{ __('Target height') }}"
                        min="1" max="4000" required />
                    <flux:select wire:model="scaling" label="{{ __('Scaling') }}">
                        <flux:select.option value="center">Center without scaling</flux:select.option>
                        <flux:select.option value="proportional">Proportional</flux:select.option>
                        <flux:select.option value="stretch">Non-proportional</flux:select.option>
                    </flux:select>
                    <flux:button type="submit" class="self-end">{{ __('Duplicate') }}</flux:button>
                </form>
            </details>
        @endif

    </div>
</section>
