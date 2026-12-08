<?php

use App\Jobs\RenderBaseContent;
use App\Models\Content;
use App\Models\User;
use App\Services\Images\ContentImages;
use App\Support\ContentDimensionValidator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Content')] class extends Component
{
    #[Locked]
    public string $contentId = '';

    #[Locked]
    public Content $content;

    public int $targetWidth = 800;

    public int $targetHeight = 480;

    public string $scaling = 'proportional';

    public function mount(Content $content): void
    {
        Gate::authorize('view', $content);
        $this->content = $content;
        $this->contentId = $content->id;
        $this->targetWidth = $content->base_width;
        $this->targetHeight = $content->base_height;
    }

    public function duplicate(ContentImages $images): mixed
    {
        $content = Content::query()->findOrFail($this->contentId);
        Gate::authorize('view', $content);
        $user = Auth::user();
        abort_if(! $user instanceof User || (! $user->permission_admin && ! $user->permission_create), 403);
        $this->validate([
            'targetWidth' => ['required', 'integer', 'min:1', 'max:4000'],
            'targetHeight' => ['required', 'integer', 'min:1', 'max:4000'],
            'scaling' => ['required', 'string', 'in:center,proportional,stretch'],
        ]);
        ContentDimensionValidator::validateBaseDimensions($this->targetWidth, $this->targetHeight);

        $layout = is_array($content->layout) ? $this->scaleLayout($content->layout, $content->base_width, $content->base_height, $this->targetWidth, $this->targetHeight, $this->scaling) : null;
        $duplicated = DB::transaction(function () use ($content, $layout, $user, $images): Content {
            $duplicated = Content::create([
                'name' => $content->name,
                'description' => $content->description,
                'active' => true,
                'base_width' => $this->targetWidth,
                'base_height' => $this->targetHeight,
                'aspect_ratio' => ContentDimensionValidator::normalizeAspectRatio($this->targetWidth.':'.$this->targetHeight),
                'allowed_width_min' => $this->targetWidth,
                'allowed_width_max' => $this->targetWidth,
                'allowed_height_min' => $this->targetHeight,
                'allowed_height_max' => $this->targetHeight,
                'aspect_ratio_tolerance' => $content->aspect_ratio_tolerance,
                'rotation' => $content->rotation,
                'rendering_mode' => $content->rendering_mode,
                'schedule_interval' => $content->schedule_interval,
                'language' => $content->language,
                'dithering' => $content->dithering,
                'data_source' => $content->data_source,
                'layout' => null,
                'last_editor_id' => $user->id,
                'last_editor_name' => $user->name,
                'last_changed_at' => now(),
            ]);
            if ($layout !== null) {
                $duplicated->layout = $images->copyLayout($layout, $content->id, $duplicated->id);
                $duplicated->save();
            }
            $duplicated->users()->attach($user->id);

            return $duplicated;
        });

        return $this->redirect(route('contents.editor', $duplicated), navigate: true);
    }

    public function renderBase(): void
    {
        DB::transaction(function (): void {
            $content = Content::query()->lockForUpdate()->findOrFail($this->contentId);
            Gate::authorize('update', $content);
            $requestId = (string) Str::uuid();
            $content->base_render_status = 'queued';
            $content->base_render_request_id = $requestId;
            $content->base_render_warnings = null;
            $content->save();
            dispatch(new RenderBaseContent($content->id, $requestId));
        });
        $this->refreshRenderStatus();
    }

    public function refreshRenderStatus(): void
    {
        $content = Content::query()->findOrFail($this->contentId);
        Gate::authorize('view', $content);
        $this->content = $content;
    }

    public function delete(): mixed
    {
        $content = Content::query()->findOrFail($this->contentId);
        Gate::authorize('delete', $content);
        $content->delete();
        report_unless(Storage::disk('local')->deleteDirectory('content-images/'.$content->id), new \RuntimeException('Could not delete the content images.'));
        report_unless(Storage::disk()->deleteDirectory('base-renders/'.$content->id), new \RuntimeException('Could not delete the base renderings.'));

        return $this->redirect(route('contents.index'), navigate: true);
    }

    /**
     * @param  array<string, mixed>  $layout
     * @return array<string, mixed>
     */
    private function scaleLayout(array $layout, int $sourceWidth, int $sourceHeight, int $targetWidth, int $targetHeight, string $scaling): array
    {
        if ($scaling === 'center') {
            return $layout;
        }

        $scaleX = $targetWidth / $sourceWidth;
        $scaleY = $scaling === 'proportional' ? min($scaleX, $targetHeight / $sourceHeight) : $targetHeight / $sourceHeight;
        if ($scaling === 'proportional') {
            $scaleX = $scaleY;
        }

        return $this->scaleLayoutValues($layout, $scaleX, $scaleY);
    }

    /**
     * @template TKey of array-key
     *
     * @param  array<TKey, mixed>  $value
     * @return array<TKey, mixed>
     */
    private function scaleLayoutValues(array $value, float $scaleX, float $scaleY): array
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = $this->scaleLayoutValues($item, $scaleX, $scaleY);
            } elseif (is_int($item) || is_float($item)) {
                $scaled = in_array($key, ['x', 'left', 'width', 'font_size', 'gap', 'spacing'], true) ? $item * $scaleX : (in_array($key, ['y', 'top', 'height'], true) ? $item * $scaleY : $item);
                $value[$key] = is_int($item) ? (int) round($scaled) : $scaled;
            }
        }

        return $value;
    }
};
?>

<section @if (in_array($this->content->base_render_status, ['queued', 'running'], true)) wire:poll.60s="refreshRenderStatus" @endif>
    <div class="flex flex-col gap-6">
        <div class="flex items-center justify-between gap-4">
            <div>
                <flux:heading size="xl">{{ $this->content->name }}</flux:heading>
                <p class="text-sm text-zinc-500">{{ __('Content ID') }}: {{ $this->content->content_id }}</p>
                @if (!$this->content->active)
                    <flux:badge color="zinc">{{ __('Inactive') }}</flux:badge>
                @endif
            </div>
            @can('update', $this->content)
                <div class="flex flex-wrap gap-2">
                    <flux:button href="{{ route('contents.editor', $this->content) }}" wire:navigate icon="pencil-square">
                        {{ __('Editor') }}
                    </flux:button>
                    <flux:button variant="outline" href="{{ route('contents.settings', $this->content) }}" wire:navigate
                        icon="cog-6-tooth">
                        {{ __('Settings') }}
                    </flux:button>
                    <flux:button variant="outline" wire:click="renderBase" wire:loading.attr="disabled"
                        wire:target="renderBase">
                        {{ __('Render base') }}
                    </flux:button>
                </div>
            @endcan
        </div>

        @if ($this->content->description)
            <p class="text-zinc-600 dark:text-zinc-300">{{ $this->content->description }}</p>
        @endif
        @if ($this->content->base_render_status === 'failed')
            <p role="alert" class="text-sm text-red-600 dark:text-red-400">
                {{ __('The base rendering failed. Any previous successful rendering was retained.') }}</p>
        @elseif (in_array($this->content->base_render_status, ['queued', 'running'], true))
            <p role="status" class="text-sm text-zinc-600 dark:text-zinc-300">
                {{ __('Base rendering is queued or running.') }}</p>
        @elseif ($this->content->base_render_status === 'completed')
            <p role="status" class="text-sm text-zinc-600 dark:text-zinc-300">{{ __('Base rendering completed.') }}
            </p>
        @endif
        @foreach ($this->content->base_render_warnings ?? [] as $warning)
            <p wire:key="base-render-warning-{{ $loop->index }}" role="status"
                class="text-sm text-amber-700 dark:text-amber-300">{{ $warning }}</p>
        @endforeach

        <dl class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                <dt class="text-sm text-zinc-500">{{ __('Base size') }}</dt>
                <dd class="mt-1 font-medium">{{ $this->content->base_width }} × {{ $this->content->base_height }}</dd>
            </div>
            <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                <dt class="text-sm text-zinc-500">{{ __('Rotation') }}</dt>
                <dd class="mt-1 font-medium">{{ $this->content->rotation }}°</dd>
            </div>
            <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                <dt class="text-sm text-zinc-500">{{ __('Rendering') }}</dt>
                <dd class="mt-1 font-medium">{{ ucfirst($this->content->rendering_mode) }}</dd>
            </div>
            <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                <dt class="text-sm text-zinc-500">{{ __('Language') }}</dt>
                <dd class="mt-1 font-medium">{{ ucfirst($this->content->language) }}</dd>
            </div>
        </dl>

        @can('create', App\Models\Content::class)
            <details class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                <summary class="cursor-pointer font-medium">{{ __('Duplicate content') }}</summary>
                <form wire:submit="duplicate" class="mt-4 grid gap-4 sm:grid-cols-4">
                    <flux:input wire:model="targetWidth" type="number" label="{{ __('Target width') }}" min="1"
                        max="4000" required />
                    <flux:input wire:model="targetHeight" type="number" label="{{ __('Target height') }}" min="1"
                        max="4000" required />
                    <flux:select wire:model="scaling" label="{{ __('Scaling') }}">
                        <flux:select.option value="center">Center without scaling</flux:select.option>
                        <flux:select.option value="proportional">Proportional</flux:select.option>
                        <flux:select.option value="stretch">Non-proportional</flux:select.option>
                    </flux:select>
                    <flux:button type="submit" class="self-end">{{ __('Duplicate') }}</flux:button>
                </form>
            </details>
        @endcan
    </div>
</section>
