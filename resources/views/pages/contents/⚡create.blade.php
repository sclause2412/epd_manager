<?php

use App\Models\Content;
use App\Models\LogicalColor;
use App\Models\User;
use App\Support\ContentDimensionValidator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('New content')] class extends Component
{
    public string $name = '';

    public string $description = '';

    public int $baseWidth = 800;

    public int $baseHeight = 480;

    /** @var list<string> */
    public array $selectedColorIds = [];

    public function save(): mixed
    {
        Gate::authorize('create', Content::class);
        $this->validate([
            'name' => ['required', 'string', 'max:150'],
            'description' => ['nullable', 'string', 'max:2000'],
            'baseWidth' => ['required', 'integer', 'min:1', 'max:4000'],
            'baseHeight' => ['required', 'integer', 'min:1', 'max:4000'],
            'selectedColorIds' => ['required', 'array', 'list', 'min:1', 'max:255'],
            'selectedColorIds.*' => ['required', 'string', 'distinct'],
        ]);
        ContentDimensionValidator::validateBaseDimensions($this->baseWidth, $this->baseHeight);

        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $content = DB::transaction(function () use ($user): Content {
            $colors = LogicalColor::query()->whereIn('id', $this->selectedColorIds)->orderBy('id')->lockForUpdate()->get();
            if ($colors->count() !== count($this->selectedColorIds) || $colors->contains(fn (LogicalColor $color): bool => strtolower(trim($color->name)) === 'white')) {
                throw ValidationException::withMessages(['selectedColorIds' => __('Select valid, non-white logical colors.')]);
            }

            $content = new Content([
                'name' => trim($this->name),
                'description' => trim($this->description) ?: null,
                'active' => true,
                'base_width' => $this->baseWidth,
                'base_height' => $this->baseHeight,
                'rotation' => 0,
                'rendering_mode' => 'live',
                'language' => 'en',
            ]);
            $content->creator_id = $user->id;
            $content->creator_name = $user->name;
            $content->last_editor_id = $user->id;
            $content->last_editor_name = $user->name;
            $content->last_changed_at = now();
            $content->save();
            $content->users()->attach($user->id);
            foreach ($this->selectedColorIds as $colorId) {
                DB::table('content_logical_color')->insert([
                    'content_id' => $content->id,
                    'logical_color_id' => $colorId,
                ]);
            }

            return $content;
        });

        $destination = Gate::allows('update', $content) ? route('contents.editor', $content) : route('dashboard');

        return $this->redirect($destination, navigate: true);
    }

    /** @return array{colors: \Illuminate\Database\Eloquent\Collection<int, LogicalColor>, canEdit: bool, canViewContents: bool} */
    public function with(): array
    {
        Gate::authorize('create', Content::class);

        return [
            'colors' => LogicalColor::query()->orderBy('name')->get()->reject(fn (LogicalColor $color): bool => strtolower(trim($color->name)) === 'white'),
            'canEdit' => Gate::allows('editAccessible', Content::class),
            'canViewContents' => Gate::allows('viewAny', Content::class),
        ];
    }
};
?>

<section>
    <div class="mx-auto w-full max-w-xl">
        <flux:heading size="xl">{{ __('New content') }}</flux:heading>

        @unless ($canEdit)
            <flux:callout class="mt-4">
                {{ __('Without Edit permission, you cannot edit this content after creation. Ask an administrator to grant Edit permission if needed.') }}
            </flux:callout>
        @endunless

        <form wire:submit="save" class="mt-6 flex flex-col gap-5">
            <flux:input wire:model="name" label="{{ __('Name') }}" required maxlength="150" />
            <flux:textarea wire:model="description" label="{{ __('Description') }}" maxlength="2000" />
            <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                <flux:input wire:model="baseWidth" type="number" label="{{ __('Base width') }}" min="1"
                    max="4000" required />
                <flux:input wire:model="baseHeight" type="number" label="{{ __('Base height') }}" min="1"
                    max="4000" required />
            </div>
            <div class="flex flex-col gap-3">
                <flux:heading size="sm">{{ __('Content colors') }}</flux:heading>
                <p class="text-sm text-zinc-500">
                    {{ __('Select at least one color. White is always available and is not a color plane.') }}</p>
                @foreach ($colors as $color)
                    <flux:checkbox wire:key="color-{{ $color->id }}" wire:model="selectedColorIds"
                        value="{{ $color->id }}" :label="$color->name . ' (' . $color->reference_hex . ')'" />
                @endforeach
                <flux:error name="selectedColorIds" />
                <flux:error name="selectedColorIds.*" />
            </div>
            <div class="flex gap-3">
                <flux:button type="submit">{{ __('Create') }}</flux:button>
                <flux:button variant="ghost"
                    href="{{ $canViewContents ? route('contents.index') : route('dashboard') }}" wire:navigate>
                    {{ __('Cancel') }}
                </flux:button>
            </div>
        </form>
    </div>
</section>
