<?php

use App\Models\Content;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Title('Contents')] class extends Component
{
    use WithPagination;

    private const SORT_COLUMNS = [
        'name' => 'name',
        'content_id' => 'content_id',
        'base_size' => 'base_width',
        'status' => 'active',
        'created_at' => 'created_at',
        'last_changed_at' => 'last_changed_at',
        'last_editor_name' => 'last_editor_name',
    ];

    #[Url]
    public string $search = '';

    #[Url]
    public bool $showInactive = false;

    #[Locked]
    public string $sortColumn = 'last_changed_at';

    /** @var 'asc'|'desc' */
    #[Locked]
    public string $sortDirection = 'desc';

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

        $direction = $this->sortColumn === 'status' ? ($this->sortDirection === 'asc' ? 'desc' : 'asc') : $this->sortDirection;
        $query->orderBy(self::SORT_COLUMNS[$this->sortColumn], $direction);
        if ($this->sortColumn === 'base_size') {
            $query->orderBy('base_height', $direction);
        }

        return $query->orderBy('content_id')->paginate(20);
    }

    public function sort(string $column): void
    {
        Gate::authorize('viewAny', Content::class);
        abort_unless(array_key_exists($column, self::SORT_COLUMNS), 400);

        if ($column === $this->sortColumn) {
            $this->sortDirection = $this->sortDirection === 'asc' ? 'desc' : 'asc';
        } else {
            $this->sortColumn = $column;
            $this->sortDirection = 'asc';
        }
        $this->resetPage();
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
            <div class="flex min-h-10 items-center rounded-lg border border-zinc-200 px-3 dark:border-zinc-700">
                <flux:checkbox wire:model.live="showInactive" label="{{ __('Show inactive') }}" />
            </div>
            <flux:button variant="ghost" wire:click="clearFilters">{{ __('Clear') }}</flux:button>
        </div>

        <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
            <table class="w-full text-sm">
                <thead class="bg-zinc-50 text-left dark:bg-zinc-900">
                    <tr>
                        <th scope="col" class="px-4 py-3">{{ __('Preview') }}</th>
                        @foreach (['name' => 'Name', 'content_id' => 'Content ID', 'base_size' => 'Base size', 'status' => 'Status', 'created_at' => 'Created', 'last_changed_at' => 'Last changed', 'last_editor_name' => 'Last edited by'] as $column => $label)
                            <th scope="col" class="whitespace-nowrap px-4 py-3"
                                @if ($sortColumn === $column) aria-sort="{{ $sortDirection === 'asc' ? 'ascending' : 'descending' }}" @endif>
                                <button type="button" wire:click="sort('{{ $column }}')"
                                    class="inline-flex items-center gap-1 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2">
                                    {{ __($label) }}
                                    @if ($sortColumn === $column)
                                        @if ($sortDirection === 'asc')
                                            <flux:icon.chevron-up variant="micro" aria-hidden="true" />
                                        @else
                                            <flux:icon.chevron-down variant="micro" aria-hidden="true" />
                                        @endif
                                    @endif
                                </button>
                            </th>
                        @endforeach
                        <th scope="col" class="px-4 py-3"><span class="sr-only">{{ __('Actions') }}</span></th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($this->contents as $content)
                        <tr wire:key="{{ $content->id }}" class="border-t border-zinc-200 dark:border-zinc-700">
                            <td class="px-4 py-3">
                                <div
                                    class="flex size-[100px] items-center justify-center rounded-lg bg-zinc-100 p-2 text-center text-xs text-zinc-500 dark:bg-zinc-800 dark:text-zinc-400">
                                    @if (Storage::disk()->exists($content->overviewPreviewPath()))
                                        <img src="{{ route('contents.preview-image', [$content, 'overview']) }}"
                                            alt="{{ __('Content preview') }}"
                                            class="max-h-full max-w-full object-contain" />
                                    @else
                                        {{ __('No preview available') }}
                                    @endif
                                </div>
                            </td>
                            <td class="px-4 py-3 font-medium">{{ $content->name }}</td>
                            <td class="px-4 py-3">{{ $content->content_id }}</td>
                            <td class="whitespace-nowrap px-4 py-3">
                                {{ $content->base_width }} × {{ $content->base_height }}
                                @if ($content->rotation !== 0)
                                    <span>{{ __('Rotation') }}: {{ $content->rotation }}°</span>
                                @endif
                            </td>
                            <td class="px-4 py-3">
                                <flux:badge :color="$content->active ? 'green' : 'zinc'">
                                    {{ $content->active ? __('Active') : __('Inactive') }}
                                </flux:badge>
                            </td>
                            <td class="px-4 py-3">{{ $content->created_at?->format('Y-m-d H:i') ?? __('Unknown') }}
                            </td>
                            <td class="px-4 py-3">{{ $content->last_changed_at?->format('Y-m-d H:i') ?? __('Never') }}
                            </td>
                            <td class="px-4 py-3">{{ $content->last_editor_name ?? __('Unknown') }}</td>
                            <td class="px-4 py-3">
                                {{-- The query only returns content accessible to the current user. --}}
                                <div class="flex gap-2">
                                    @can('settingsAccessible', App\Models\Content::class)
                                        <flux:button size="sm" href="{{ route('contents.settings', $content) }}"
                                            wire:navigate>
                                            {{ __('Settings') }}
                                        </flux:button>
                                    @endcan
                                    @can('editAccessible', App\Models\Content::class)
                                        <flux:button size="sm" href="{{ route('contents.editor', $content) }}"
                                            wire:navigate>
                                            {{ __('Editor') }}
                                        </flux:button>
                                    @endcan
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="9" class="px-4 py-8 text-center text-zinc-500">
                                {{ __('No contents found.') }}</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>

        {{ $this->contents->links() }}
    </div>
</section>
