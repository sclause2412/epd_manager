<?php

use App\Models\Content;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Contents')] class extends Component
{
    use WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public bool $showInactive = false;

    /** @return LengthAwarePaginator<int, Content> */
    #[Computed]
    public function contents(): LengthAwarePaginator
    {
        Gate::authorize('viewAny', Content::class);
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $query = $user->permission_admin ? Content::query() : Content::query()->whereHas('users', fn (\Illuminate\Contracts\Database\Query\Builder $query) => $query->whereKey($user->id));

        if (trim($this->search) !== '') {
            $query->where('name', 'like', '%'.$this->search.'%');
        }
        if (! $this->showInactive) {
            $query->where('active', true);
        }

        return $query->latest('last_changed_at')->paginate(20);
    }

    public function clearFilters(): void
    {
        $this->reset(['search', 'showInactive']);
        $this->resetPage();
    }
};
?>

<section>
    <div class="flex flex-col gap-6">
        <div class="flex items-center justify-between gap-4">
            <flux:heading size="xl">{{ __('Contents') }}</flux:heading>
            @can('create', App\Models\Content::class)
                <flux:button href="{{ route('contents.create') }}" wire:navigate icon="plus">
                    {{ __('New content') }}
                </flux:button>
            @endcan
        </div>

        <div class="flex flex-wrap items-end gap-3">
            <flux:input wire:model.live.debounce.300ms="search" label="{{ __('Search') }}" />
            <flux:checkbox wire:model.live="showInactive" label="{{ __('Show inactive') }}" />
            <flux:button variant="ghost" wire:click="clearFilters">{{ __('Clear') }}</flux:button>
        </div>

        <div class="overflow-hidden rounded-xl border border-zinc-200 dark:border-zinc-700">
            <table class="w-full text-sm">
                <thead class="bg-zinc-50 text-left dark:bg-zinc-900">
                    <tr>
                        <th class="px-4 py-3">{{ __('Name') }}</th>
                        <th class="px-4 py-3">{{ __('Status') }}</th>
                        <th class="px-4 py-3">{{ __('Last changed') }}</th>
                        <th class="px-4 py-3">{{ __('Last edited by') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($this->contents as $content)
                        <tr wire:key="{{ $content->id }}" class="border-t border-zinc-200 dark:border-zinc-700">
                            <td class="px-4 py-3">
                                <a class="font-medium" href="{{ route('contents.show', $content) }}" wire:navigate>
                                    {{ $content->name }}
                                </a>
                            </td>
                            <td class="px-4 py-3">
                                <flux:badge :color="$content->active ? 'green' : 'zinc'">
                                    {{ $content->active ? __('Active') : __('Inactive') }}
                                </flux:badge>
                            </td>
                            <td class="px-4 py-3">{{ $content->last_changed_at?->format('Y-m-d H:i') ?? __('Never') }}
                            </td>
                            <td class="px-4 py-3">{{ $content->last_editor_name ?? __('Unknown') }}</td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="px-4 py-8 text-center text-zinc-500">
                                {{ __('No contents found.') }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $this->contents->links() }}
    </div>
</section>
