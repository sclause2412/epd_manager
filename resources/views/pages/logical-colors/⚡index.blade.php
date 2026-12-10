<?php

use App\Models\Content;
use App\Models\LogicalColor;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Logical colors')] class extends Component
{
    #[Locked]
    public ?string $editingId = null;

    #[Locked]
    public bool $isCreating = false;

    #[Locked]
    public ?string $deletingId = null;

    #[Locked]
    public string $deletingName = '';

    public string $name = '';

    public string $referenceHex = '';

    public bool $confirmRename = false;

    public bool $confirmSave = false;

    public bool $confirmDelete = false;

    public function mount(): void
    {
        Gate::authorize('manage-logical-colors');
    }

    public function create(): void
    {
        Gate::authorize('manage-logical-colors');
        $this->cancel();
        $this->isCreating = true;
    }

    public function edit(string $id): void
    {
        Gate::authorize('manage-logical-colors');
        $color = LogicalColor::query()->findOrFail($id);
        $this->cancel();
        $this->editingId = $color->id;
        $this->name = $color->name;
        $this->referenceHex = $color->reference_hex;
    }

    public function confirmDeletion(string $id): void
    {
        Gate::authorize('manage-logical-colors');
        $color = LogicalColor::query()->findOrFail($id);
        $this->cancel();
        $this->deletingId = $color->id;
        $this->deletingName = $color->name;
    }

    public function cancel(): void
    {
        Gate::authorize('manage-logical-colors');
        $this->reset(['editingId', 'isCreating', 'deletingId', 'deletingName', 'name', 'referenceHex', 'confirmRename', 'confirmSave', 'confirmDelete']);
        $this->resetErrorBag();
    }

    public function save(): void
    {
        Gate::authorize('manage-logical-colors');
        abort_unless($this->isCreating || is_string($this->editingId), 404);
        $this->validate([
            'name' => ['required', 'string', 'max:255', 'regex:/^[^|\p{C}]+$/u'],
            'referenceHex' => ['required', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'confirmSave' => ['accepted'],
        ]);

        DB::transaction(function (): void {
            /** @var Collection<int, LogicalColor> $colors */
            $colors = LogicalColor::query()->orderBy('id')->lockForUpdate()->get();
            $color = $this->isCreating ? null : $colors->firstWhere('id', $this->editingId);
            abort_unless($this->isCreating || $color instanceof LogicalColor, 404);

            if ($color instanceof LogicalColor && $color->name !== $this->name && ! $this->confirmRename) {
                throw ValidationException::withMessages([
                    'confirmRename' => __('Confirm the protocol name change before saving.'),
                ]);
            }

            $normalizedName = strtolower(trim($this->name));
            if ($colors->contains(fn (LogicalColor $other): bool => $other->id !== $color?->id && strtolower(trim($other->name)) === $normalizedName)) {
                throw ValidationException::withMessages(['name' => __('A logical color with this protocol name already exists.')]);
            }

            $wasWhite = $color instanceof LogicalColor && strtolower(trim($color->name)) === 'white';
            if ($wasWhite && $normalizedName !== 'white') {
                throw ValidationException::withMessages(['name' => __('White cannot be renamed to another logical color.')]);
            }

            if (($normalizedName === 'white' || $wasWhite) && strtoupper($this->referenceHex) !== '#FFFFFF') {
                throw ValidationException::withMessages(['referenceHex' => __('White must remain #FFFFFF.')]);
            }

            $attributes = ['name' => $this->name, 'reference_hex' => strtoupper($this->referenceHex)];

            if ($color instanceof LogicalColor) {
                $color->update($attributes);
            } else {
                LogicalColor::query()->create($attributes);
            }
        });

        $this->cancel();
        session()->flash('logical-color-status', __('Logical color saved.'));
    }

    public function delete(): void
    {
        Gate::authorize('manage-logical-colors');
        abort_unless(is_string($this->deletingId), 404);
        $this->validate(['confirmDelete' => ['accepted']]);

        DB::transaction(function (): void {
            $color = LogicalColor::query()->lockForUpdate()->findOrFail($this->deletingId);

            if ($color->name !== $this->deletingName) {
                throw ValidationException::withMessages(['delete' => __('The logical color changed. Cancel and review it before deleting.')]);
            }

            if (strtolower(trim($color->name)) === 'white') {
                throw ValidationException::withMessages(['delete' => __('White cannot be deleted.')]);
            }

            if (DB::table('content_logical_color')->where('logical_color_id', $color->id)->exists()) {
                throw ValidationException::withMessages(['delete' => __('This logical color cannot be deleted while it is assigned to content.')]);
            }

            $color->delete();
        });

        $this->cancel();
        session()->flash('logical-color-status', __('Logical color deleted.'));
    }

    /** @return array{colors: \Illuminate\Database\Eloquent\Collection<int, LogicalColor>, assignedContents: \Illuminate\Support\Collection<int, Content>} */
    public function with(): array
    {
        Gate::authorize('manage-logical-colors');

        return [
            'colors' => LogicalColor::query()->orderBy('name')->orderBy('id')->get(),
            'assignedContents' => $this->deletingId === null
                    ? new Collection([])
                    : Content::query()
                        ->whereIn('id', DB::table('content_logical_color')->where('logical_color_id', $this->deletingId)->select('content_id'))
                        ->orderBy('name')
                        ->orderBy('id')
                        ->get(),
        ];
    }
};
?>

<section class="flex flex-col gap-6">
    <div>
        <flux:heading size="xl">{{ __('Logical colors') }}</flux:heading>
        <flux:subheading>{{ __('Manage protocol names and reference colors.') }}</flux:subheading>
    </div>

    <div>
        <flux:button wire:click="create">{{ __('Add logical color') }}</flux:button>
    </div>

    <flux:callout>
        {{ __('Display rendering does not yet fully use the content palette.') }}
    </flux:callout>

    @if (session('logical-color-status'))
        <flux:callout variant="success">{{ session('logical-color-status') }}</flux:callout>
    @endif

    @if ($isCreating || $editingId !== null)
        <form wire:submit="save" class="flex flex-col gap-4 rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
            <flux:heading>{{ $isCreating ? __('Add logical color') : __('Edit logical color') }}</flux:heading>
            <flux:input wire:model="name" label="{{ __('Protocol name') }}" maxlength="255" required />
            <flux:input wire:model="referenceHex" label="{{ __('Reference color (HEX)') }}" placeholder="#000000"
                maxlength="7" required />
            @if (!$isCreating)
                <flux:text>{{ __('Changing a protocol name can affect display color matching. No alias is kept.') }}
                </flux:text>
                <flux:checkbox wire:model="confirmRename"
                    label="{{ __('I understand the effect of changing the protocol name') }}" />
            @endif
            <flux:checkbox wire:model="confirmSave" label="{{ __('I confirm this change to the logical color') }}" />
            <div class="flex flex-wrap gap-3">
                <flux:button type="submit" variant="primary">{{ __('Save') }}</flux:button>
                <flux:button type="button" wire:click="cancel">{{ __('Cancel') }}</flux:button>
            </div>
        </form>
    @endif

    @if ($deletingId !== null)
        <form wire:submit="delete" class="flex flex-col gap-4 rounded-xl border border-red-300 p-4 dark:border-red-700">
            <flux:heading>{{ __('Delete logical color') }}</flux:heading>
            <flux:text>{{ __('Delete logical color :name?', ['name' => $deletingName]) }}</flux:text>
            @if ($assignedContents->isNotEmpty())
                <flux:text>
                    {{ __('This color is assigned to these contents and cannot be deleted until it is removed from them:') }}
                </flux:text>
                <ul class="flex flex-col gap-2">
                    @foreach ($assignedContents as $assignedContent)
                        <li wire:key="assigned-content-{{ $assignedContent->id }}"
                            class="flex flex-wrap items-center gap-2">
                            <span>{{ $assignedContent->name }} ({{ $assignedContent->content_id }})</span>
                            <flux:button size="sm" href="{{ route('contents.settings', $assignedContent) }}"
                                wire:navigate>{{ __('Settings') }}</flux:button>
                        </li>
                    @endforeach
                </ul>
            @endif
            <flux:checkbox wire:model="confirmDelete"
                label="{{ __('I confirm the deletion of this logical color') }}" />
            <flux:error name="delete" />
            <div class="flex flex-wrap gap-3">
                <flux:button type="submit" variant="danger" :disabled="$assignedContents->isNotEmpty()">
                    {{ __('Delete') }}</flux:button>
                <flux:button type="button" wire:click="cancel">{{ __('Cancel') }}</flux:button>
            </div>
        </form>
    @endif

    <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
        <table class="w-full text-sm">
            <thead class="bg-zinc-50 text-left dark:bg-zinc-900">
                <tr>
                    <th class="px-4 py-3">{{ __('Protocol name') }}</th>
                    <th class="px-4 py-3">{{ __('Reference color (HEX)') }}</th>
                    <th class="px-4 py-3"><span class="sr-only">{{ __('Actions') }}</span></th>
                </tr>
            </thead>
            <tbody>
                @forelse ($colors as $color)
                    <tr wire:key="logical-color-{{ $color->id }}"
                        class="border-t border-zinc-200 dark:border-zinc-700">
                        <td class="px-4 py-3">{{ $color->name }}</td>
                        <td class="px-4 py-3">{{ $color->reference_hex }}</td>
                        <td class="px-4 py-3 text-right">
                            <flux:button size="sm" wire:click="edit('{{ $color->id }}')">{{ __('Edit') }}
                            </flux:button>
                            @if (strtolower(trim($color->name)) !== 'white')
                                <flux:button size="sm" variant="danger"
                                    wire:click="confirmDeletion('{{ $color->id }}')">{{ __('Delete') }}
                                </flux:button>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="3" class="px-4 py-8 text-center text-zinc-500">
                            {{ __('No logical colors found.') }}</td>
                    </tr>
                @endforelse
            </tbody>
        </table>
    </div>
</section>
