<?php

use App\Models\Content;
use App\Models\User;
use App\Support\ContentDimensionValidator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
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

    public int $allowedWidthMin = 800;

    public int $allowedWidthMax = 800;

    public int $allowedHeightMin = 480;

    public int $allowedHeightMax = 480;

    public float $aspectRatioTolerance = 0;

    public int $displayCheckWidth = 800;

    public int $displayCheckHeight = 480;

    public string $renderingMode = 'live';

    /** @var array{compatible: bool, aspectRatio: string, deviation: float, reference: 'configured'|'base'}|null */
    #[Locked]
    public ?array $displayCheckResult = null;

    public int $rotation = 0;

    public string $language = 'en';

    public bool $active = true;

    public function mount(Content $content): void
    {
        Gate::authorize('update', $content);
        $this->contentId = $content->id;
        $this->name = $content->name;
        $this->description = $content->description ?? '';
        $this->baseWidth = $content->base_width;
        $this->baseHeight = $content->base_height;
        $this->allowedWidthMin = $content->allowed_width_min;
        $this->allowedWidthMax = $content->allowed_width_max;
        $this->allowedHeightMin = $content->allowed_height_min;
        $this->allowedHeightMax = $content->allowed_height_max;
        $this->aspectRatioTolerance = (float) $content->aspect_ratio_tolerance;
        [$this->displayCheckWidth, $this->displayCheckHeight] = ContentDimensionValidator::contentOrientedDisplayDimensions($content->base_width, $content->base_height, $content->rotation);
        $this->rotation = $content->rotation;
        $this->renderingMode = $content->rendering_mode;
        $this->language = $content->language;
        $this->active = $content->active;
    }

    public function updatedDisplayCheckWidth(): void
    {
        $this->displayCheckResult = null;
    }

    public function updatedDisplayCheckHeight(): void
    {
        $this->displayCheckResult = null;
    }

    public function updatedBaseWidth(): void
    {
        $this->displayCheckResult = null;
    }

    public function updatedBaseHeight(): void
    {
        $this->displayCheckResult = null;
    }

    public function updatedRotation(): void
    {
        $this->displayCheckResult = null;
    }

    public function orientedDisplayWidth(): int
    {
        return in_array($this->rotation, [90, 270], true) ? $this->displayCheckHeight : $this->displayCheckWidth;
    }

    public function orientedDisplayHeight(): int
    {
        return in_array($this->rotation, [90, 270], true) ? $this->displayCheckWidth : $this->displayCheckHeight;
    }

    public function updatedAspectRatioTolerance(): void
    {
        $this->displayCheckResult = null;
    }

    public function baseAspectRatio(): ?string
    {
        if ($this->baseWidth < 1 || $this->baseHeight < 1) {
            return null;
        }

        return ContentDimensionValidator::normalizeAspectRatio($this->baseWidth.':'.$this->baseHeight);
    }

    public function checkDisplayCompatibility(): void
    {
        $content = Content::query()->findOrFail($this->contentId);
        Gate::authorize('update', $content);
        $this->displayCheckResult = null;

        $this->validate([
            'displayCheckWidth' => ['required', 'integer', 'min:1', 'max:4000'],
            'displayCheckHeight' => ['required', 'integer', 'min:1', 'max:4000'],
            'baseWidth' => ['required', 'integer', 'min:1', 'max:4000'],
            'baseHeight' => ['required', 'integer', 'min:1', 'max:4000'],
            'allowedWidthMin' => ['required', 'integer', 'min:1', 'max:4000'],
            'allowedWidthMax' => ['required', 'integer', 'min:1', 'max:4000'],
            'allowedHeightMin' => ['required', 'integer', 'min:1', 'max:4000'],
            'allowedHeightMax' => ['required', 'integer', 'min:1', 'max:4000'],
            'aspectRatioTolerance' => ['required', 'numeric', 'min:0', 'max:100'],
            'rotation' => ['required', 'integer', 'in:0,90,180,270'],
        ]);

        try {
            ContentDimensionValidator::validateBaseDimensions($this->baseWidth, $this->baseHeight);
        } catch (\InvalidArgumentException $exception) {
            $this->addError('baseWidth', $exception->getMessage());

            return;
        }

        try {
            ContentDimensionValidator::validateRange($this->allowedWidthMin, $this->allowedWidthMax, $this->allowedHeightMin, $this->allowedHeightMax);
        } catch (\InvalidArgumentException $exception) {
            $this->addError('allowedWidthMin', $exception->getMessage());

            return;
        }

        $this->displayCheckResult = ContentDimensionValidator::evaluateDisplayCompatibility($this->baseWidth, $this->baseHeight, $this->allowedWidthMin, $this->allowedWidthMax, $this->allowedHeightMin, $this->allowedHeightMax, null, $this->aspectRatioTolerance, $this->displayCheckWidth, $this->displayCheckHeight, $this->rotation);
    }

    public function save(): mixed
    {
        $content = Content::query()->findOrFail($this->contentId);
        Gate::authorize('update', $content);
        $this->validate([
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:2000'],
            'baseWidth' => ['required', 'integer', 'min:1', 'max:4000'],
            'baseHeight' => ['required', 'integer', 'min:1', 'max:4000'],
            'allowedWidthMin' => ['required', 'integer', 'min:1', 'max:4000'],
            'allowedWidthMax' => ['required', 'integer', 'min:1', 'max:4000'],
            'allowedHeightMin' => ['required', 'integer', 'min:1', 'max:4000'],
            'allowedHeightMax' => ['required', 'integer', 'min:1', 'max:4000'],
            'aspectRatioTolerance' => ['required', 'numeric', 'min:0', 'max:100'],
            'rotation' => ['required', 'integer', 'in:0,90,180,270'],
            'renderingMode' => ['required', 'string', 'in:live,scheduled'],
            'language' => ['required', 'string', 'in:de,en,individual'],
        ]);
        ContentDimensionValidator::validateBaseDimensions($this->baseWidth, $this->baseHeight);
        ContentDimensionValidator::validateRange($this->allowedWidthMin, $this->allowedWidthMax, $this->allowedHeightMin, $this->allowedHeightMax);
        $aspectRatio = ContentDimensionValidator::normalizeAspectRatio($this->baseWidth.':'.$this->baseHeight);

        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $content->update([
            'name' => trim($this->name),
            'description' => trim($this->description) ?: null,
            'active' => $this->active,
            'base_width' => $this->baseWidth,
            'base_height' => $this->baseHeight,
            'allowed_width_min' => $this->allowedWidthMin,
            'allowed_width_max' => $this->allowedWidthMax,
            'allowed_height_min' => $this->allowedHeightMin,
            'allowed_height_max' => $this->allowedHeightMax,
            'aspect_ratio' => $aspectRatio,
            'aspect_ratio_tolerance' => $this->aspectRatioTolerance,
            'rotation' => $this->rotation,
            'rendering_mode' => $this->renderingMode,
            'language' => $this->language,
            'last_editor_id' => $user->id,
            'last_editor_name' => $user->name,
            'last_changed_at' => now(),
        ]);

        return $this->redirect(route('contents.show', $content), navigate: true);
    }
};
?>

<section>
    <div class="mx-auto w-full max-w-3xl">
        <flux:heading size="xl">{{ __('Content settings') }}</flux:heading>

        <form wire:submit="save" class="mt-6 flex flex-col gap-5">
            <div class="flex flex-wrap justify-end gap-3">
                <flux:button variant="outline" href="{{ route('contents.show', $contentId) }}" wire:navigate>
                    {{ __('Back to content') }}
                </flux:button>
                <flux:button type="submit">{{ __('Save') }}</flux:button>
            </div>
            <flux:input wire:model="name" label="{{ __('Name') }}" required maxlength="150" />
            <flux:textarea wire:model="description" label="{{ __('Description') }}" maxlength="2000" />
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <flux:input wire:model.live="baseWidth" type="number" label="{{ __('Base width') }}" min="1"
                    max="4000" required />
                <flux:input wire:model.live="baseHeight" type="number" label="{{ __('Base height') }}" min="1"
                    max="4000" required />
            </div>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <flux:input wire:model="allowedWidthMin" type="number" label="{{ __('Minimum display width') }}"
                    min="1" max="4000" />
                <flux:input wire:model="allowedWidthMax" type="number" label="{{ __('Maximum display width') }}"
                    min="1" max="4000" />
                <flux:input wire:model="allowedHeightMin" type="number" label="{{ __('Minimum display height') }}"
                    min="1" max="4000" />
                <flux:input wire:model="allowedHeightMax" type="number" label="{{ __('Maximum display height') }}"
                    min="1" max="4000" />
            </div>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <div class="flex flex-col justify-center gap-1">
                    <span class="text-sm font-medium text-zinc-800 dark:text-white">{{ __('Aspect ratio') }}</span>
                    <span class="text-sm text-zinc-500 dark:text-zinc-400">{{ $this->baseAspectRatio() ?? '-' }}</span>
                </div>
                <flux:input wire:model.live="aspectRatioTolerance" type="number" step="0.01"
                    label="{{ __('Aspect tolerance (%)') }}" min="0" max="100" />
            </div>
            <flux:modal.trigger name="display-validation">
                <flux:button type="button" variant="outline">{{ __('Check display compatibility') }}</flux:button>
            </flux:modal.trigger>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <flux:select wire:model="rotation" label="{{ __('Rotation') }}">
                    @foreach ([0, 90, 180, 270] as $rotation)
                        <flux:select.option value="{{ $rotation }}">{{ $rotation }}°</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:select wire:model="language" label="{{ __('Language') }}">
                    <flux:select.option value="en">English</flux:select.option>
                    <flux:select.option value="de">German</flux:select.option>
                    <flux:select.option value="individual">Individual</flux:select.option>
                </flux:select>
            </div>
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <flux:select wire:model="renderingMode" label="{{ __('Rendering mode') }}">
                    <flux:select.option value="live">Live</flux:select.option>
                    <flux:select.option value="scheduled">Scheduled</flux:select.option>
                </flux:select>
            </div>
            <flux:checkbox wire:model="active" label="{{ __('Active') }}" />
        </form>

        <flux:modal name="display-validation" class="md:min-w-md">
            <div class="space-y-6">
                <div>
                    <flux:heading size="lg">{{ __('Display validation') }}</flux:heading>
                    <flux:subheading>
                        {{ __('Check whether a display fits the current content settings. This does not change those settings.') }}
                        {{ __('Dimensions and ratios in the result are shown in content orientation.') }}
                    </flux:subheading>
                </div>

                <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                    <flux:input wire:model.live="displayCheckWidth" type="number" label="{{ __('Display width') }}"
                        min="1" max="4000" required />
                    <flux:input wire:model.live="displayCheckHeight" type="number" label="{{ __('Display height') }}"
                        min="1" max="4000" required />
                </div>

                <flux:button type="button" wire:click="checkDisplayCompatibility">
                    {{ __('Check') }}
                </flux:button>

                @if ($displayCheckResult !== null)
                    <div role="status" aria-live="polite" class="space-y-3 rounded-xl border p-4">
                        <p
                            class="{{ $displayCheckResult['compatible'] ? 'font-semibold text-green-700 dark:text-green-400' : 'font-semibold text-red-700 dark:text-red-400' }}">
                            {{ $displayCheckResult['compatible'] ? __('Display OK') : __('Display not OK') }}
                        </p>
                        <dl class="grid grid-cols-1 gap-2 sm:grid-cols-2">
                            <div>
                                <dt class="text-sm text-zinc-500">{{ __('Allowed display width') }}</dt>
                                <dd class="font-medium">{{ $allowedWidthMin }} - {{ $allowedWidthMax }} px</dd>
                            </div>
                            <div>
                                <dt class="text-sm text-zinc-500">{{ __('Allowed display height') }}</dt>
                                <dd class="font-medium">{{ $allowedHeightMin }} - {{ $allowedHeightMax }} px</dd>
                            </div>
                            <div>
                                <dt class="text-sm text-zinc-500">{{ __('Required aspect ratio') }}</dt>
                                <dd class="font-medium">{{ $this->baseAspectRatio() ?? '-' }}</dd>
                            </div>
                            <div>
                                <dt class="text-sm text-zinc-500">{{ __('Accept tolerance') }}</dt>
                                <dd class="font-medium">
                                    {{ number_format($aspectRatioTolerance, 2, '.', '') }}%
                                </dd>
                            </div>
                            <div>
                                <dt class="text-sm text-zinc-500">{{ __('Actual aspect ratio') }}</dt>
                                <dd class="font-medium">{{ $displayCheckResult['aspectRatio'] }}</dd>
                            </div>
                            <div>
                                <dt class="text-sm text-zinc-500">{{ __('Deviation') }}</dt>
                                <dd class="font-medium">
                                    {{ number_format($displayCheckResult['deviation'], 2, '.', '') }}%
                                    {{ $displayCheckResult['reference'] === 'configured' ? __('from configured aspect ratio') : __('from base content ratio') }}
                                </dd>
                            </div>
                        </dl>
                        @if (!$displayCheckResult['compatible'])
                            <ul class="list-inside list-disc space-y-1 text-sm text-red-700 dark:text-red-400">
                                @if ($this->orientedDisplayWidth() < $allowedWidthMin)
                                    <li>{{ __('Display width too low; min. :min px allowed.', ['min' => $allowedWidthMin]) }}
                                    </li>
                                @endif
                                @if ($this->orientedDisplayWidth() > $allowedWidthMax)
                                    <li>{{ __('Display width too high; max. :max px allowed.', ['max' => $allowedWidthMax]) }}
                                    </li>
                                @endif
                                @if ($this->orientedDisplayHeight() < $allowedHeightMin)
                                    <li>{{ __('Display height too low; min. :min px allowed.', ['min' => $allowedHeightMin]) }}
                                    </li>
                                @endif
                                @if ($this->orientedDisplayHeight() > $allowedHeightMax)
                                    <li>{{ __('Display height too high; max. :max px allowed.', ['max' => $allowedHeightMax]) }}
                                    </li>
                                @endif
                                @if ($displayCheckResult['deviation'] > $aspectRatioTolerance)
                                    <li>{{ __('Aspect ratio deviation exceeds the accepted tolerance.') }}</li>
                                @endif
                            </ul>
                        @endif
                    </div>
                @endif

                <div class="flex justify-end">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Close') }}</flux:button>
                    </flux:modal.close>
                </div>
            </div>
        </flux:modal>
    </div>
</section>
