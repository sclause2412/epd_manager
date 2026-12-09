<?php

declare(strict_types=1);

use App\Models\DisplayProfile;
use App\Support\LogicalColors;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Display profiles')] class extends Component
{
    #[Locked]
    public ?string $editingId = null;

    public int $width = 800;

    public int $height = 480;

    /** @var list<string> */
    public array $colors = ['white', 'black', 'red'];

    public function mount(): void
    {
        Gate::authorize('manage-display-profiles');
    }

    public function save(): void
    {
        Gate::authorize('manage-display-profiles');
        $profile = $this->editingId === null ? new DisplayProfile : DisplayProfile::query()->findOrFail($this->editingId);
        $profile->fill(['width' => $this->width, 'height' => $this->height, 'colors' => $this->colors]);

        try {
            $profile->save();
        } catch (UniqueConstraintViolationException) {
            $this->addError('colors', __('A profile with these dimensions and ordered colors already exists.'));

            return;
        }

        $this->cancelEdit();
        session()->flash('profile-status', __('Display profile saved.'));
    }

    public function edit(string $id): void
    {
        Gate::authorize('manage-display-profiles');
        $profile = DisplayProfile::query()->findOrFail($id);
        $this->editingId = $profile->id;
        $this->width = $profile->width;
        $this->height = $profile->height;
        $this->colors = $profile->colors;
        $this->resetErrorBag();
    }

    public function cancelEdit(): void
    {
        Gate::authorize('manage-display-profiles');
        $this->reset('editingId', 'width', 'height', 'colors');
        $this->resetErrorBag();
    }

    public function delete(string $id): void
    {
        Gate::authorize('manage-display-profiles');
        DisplayProfile::query()->findOrFail($id)->delete();
        if ($this->editingId === $id) {
            $this->cancelEdit();
        }
        session()->flash('profile-status', __('Display profile deleted.'));
    }

    public function addColor(): void
    {
        Gate::authorize('manage-display-profiles');
        $this->colors[] = 'black';
    }

    public function removeColor(int $index): void
    {
        Gate::authorize('manage-display-profiles');
        abort_unless(array_key_exists($index, $this->colors) && count($this->colors) > 1, 422);
        array_splice($this->colors, $index, 1);
    }

    public function moveColor(int $index, int $direction): void
    {
        Gate::authorize('manage-display-profiles');
        $target = $index + $direction;
        abort_unless(in_array($direction, [-1, 1], true) && isset($this->colors[$index], $this->colors[$target]), 422);
        $colors = $this->colors;
        [$colors[$index], $colors[$target]] = [$colors[$target], $colors[$index]];
        $this->colors = array_values($colors);
    }

    /** @return array{profiles: \Illuminate\Database\Eloquent\Collection<int, DisplayProfile>, logicalColors: list<string>} */
    public function with(): array
    {
        Gate::authorize('manage-display-profiles');

        return [
            'profiles' => DisplayProfile::query()->orderBy('width')->orderBy('height')->orderBy('id')->get(),
            'logicalColors' => array_keys(LogicalColors::REFERENCE_HEX),
        ];
    }
};
?>

<section class="flex flex-col gap-6">
    <div>
        <flux:heading size="xl">{{ __('Display profiles') }}</flux:heading>
        <flux:subheading>{{ __('Profiles are used to simulate one display at a time in Final preview.') }}
        </flux:subheading>
    </div>

    @if (session('profile-status'))
        <flux:callout variant="success">{{ session('profile-status') }}</flux:callout>
    @endif

    <form wire:submit="save" class="flex flex-col gap-4 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
        <flux:heading>{{ $editingId ? __('Edit display profile') : __('New display profile') }}</flux:heading>
        <div class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-4">
            <flux:input wire:model="width" type="number" min="1" max="4000" label="{{ __('Width (px)') }}"
                required />
            <flux:input wire:model="height" type="number" min="1" max="4000" label="{{ __('Height (px)') }}"
                required />
        </div>
        <flux:text>{{ __('Choose logical colors only. The first color is the background; order is significant.') }}
        </flux:text>
        <flux:error name="colors" />
        @foreach ($colors as $index => $color)
            <div wire:key="profile-color-{{ $index }}" class="flex flex-wrap items-end gap-3">
                <flux:select wire:model="colors.{{ $index }}"
                    label="{{ $index === 0 ? __('Background') : __('Color :number', ['number' => $index]) }}">
                    @foreach ($logicalColors as $logicalColor)
                        <option value="{{ $logicalColor }}"
                            wire:key="color-option-{{ $index }}-{{ $logicalColor }}">
                            {{ ucfirst($logicalColor) }}</option>
                    @endforeach
                </flux:select>
                @if ($index > 0)
                    <flux:button wire:click="moveColor({{ $index }}, -1)"
                        aria-label="{{ __('Move color :number up', ['number' => $index + 1]) }}">{{ __('Up') }}
                    </flux:button>
                @endif
                @if ($index < count($colors) - 1)
                    <flux:button wire:click="moveColor({{ $index }}, 1)"
                        aria-label="{{ __('Move color :number down', ['number' => $index + 1]) }}">{{ __('Down') }}
                    </flux:button>
                @endif
                @if (count($colors) > 1)
                    <flux:button wire:click="removeColor({{ $index }})"
                        aria-label="{{ __('Remove color :number', ['number' => $index + 1]) }}">{{ __('Remove') }}
                    </flux:button>
                @endif
            </div>
        @endforeach
        <flux:button wire:click="addColor">{{ __('Add color') }}</flux:button>
        @if (count($colors) > 8)
            <flux:callout variant="warning">{{ __('This is an unusually large palette. Rendering may take longer.') }}
            </flux:callout>
        @endif
        <div class="flex flex-wrap gap-3">
            <flux:button type="submit" variant="primary" wire:loading.attr="disabled">{{ __('Save profile') }}
            </flux:button>
            @if ($editingId)
                <flux:button wire:click="cancelEdit">{{ __('Cancel') }}</flux:button>
            @endif
        </div>
    </form>

    <div class="flex flex-col gap-4">
        @forelse ($profiles as $profile)
            <div wire:key="profile-{{ $profile->id }}"
                class="flex flex-wrap items-center justify-between gap-4 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                <div class="flex flex-col gap-2">
                    <flux:heading>{{ $profile->width }} × {{ $profile->height }} px</flux:heading>
                    <flux:text>{{ implode(', ', $profile->colors) }}</flux:text>
                </div>
                <div class="flex gap-3">
                    <flux:button wire:click="edit('{{ $profile->id }}')">{{ __('Edit') }}</flux:button>
                    <flux:button variant="danger" wire:click="delete('{{ $profile->id }}')"
                        wire:confirm="{{ __('Delete this display profile? Content and existing display transfers will not be changed.') }}">
                        {{ __('Delete') }}
                    </flux:button>
                </div>
            </div>
        @empty
            <flux:text>{{ __('No display profiles yet. Create a profile to enable display simulation.') }}</flux:text>
        @endforelse
    </div>
</section>
