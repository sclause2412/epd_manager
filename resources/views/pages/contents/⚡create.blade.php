<?php

use App\Models\Content;
use App\Models\User;
use App\Support\ContentDimensionValidator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('New content')] class extends Component
{
    public string $name = '';

    public string $description = '';

    public int $baseWidth = 800;

    public int $baseHeight = 480;

    public function save(): mixed
    {
        Gate::authorize('create', Content::class);
        $this->validate([
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:2000'],
            'baseWidth' => ['required', 'integer', 'min:1', 'max:4000'],
            'baseHeight' => ['required', 'integer', 'min:1', 'max:4000'],
        ]);
        ContentDimensionValidator::validateBaseDimensions($this->baseWidth, $this->baseHeight);

        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $content = DB::transaction(function () use ($user): Content {
            $content = Content::create([
                'name' => trim($this->name),
                'description' => trim($this->description) ?: null,
                'active' => true,
                'base_width' => $this->baseWidth,
                'base_height' => $this->baseHeight,
                'aspect_ratio' => ContentDimensionValidator::normalizeAspectRatio($this->baseWidth.':'.$this->baseHeight),
                'allowed_width_min' => $this->baseWidth,
                'allowed_width_max' => $this->baseWidth,
                'allowed_height_min' => $this->baseHeight,
                'allowed_height_max' => $this->baseHeight,
                'rotation' => 0,
                'rendering_mode' => 'live',
                'language' => 'en',
                'dithering' => 'ordered',
                'last_editor_id' => $user->id,
                'last_editor_name' => $user->name,
                'last_changed_at' => now(),
            ]);
            $content->users()->attach($user->id);

            return $content;
        });

        return $this->redirect(route('contents.editor', $content), navigate: true);
    }
};
?>

<section>
    <div class="mx-auto w-full max-w-xl">
        <flux:heading size="xl">{{ __('New content') }}</flux:heading>

        <form wire:submit="save" class="mt-6 flex flex-col gap-5">
            <flux:input wire:model="name" label="{{ __('Name') }}" required maxlength="150" />
            <flux:textarea wire:model="description" label="{{ __('Description') }}" maxlength="2000" />
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <flux:input wire:model="baseWidth" type="number" label="{{ __('Base width') }}" min="1"
                    max="4000" required />
                <flux:input wire:model="baseHeight" type="number" label="{{ __('Base height') }}" min="1"
                    max="4000" required />
            </div>
            <div class="flex gap-3">
                <flux:button type="submit">{{ __('Create') }}</flux:button>
                <flux:button variant="ghost" href="{{ route('contents.index') }}" wire:navigate>{{ __('Cancel') }}
                </flux:button>
            </div>
        </form>
    </div>
</section>
