<?php

use App\Models\Content;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Title('Setup')] class extends Component
{
    /** @return Collection<int, Content> */
    #[Computed]
    public function contents(): Collection
    {
        Gate::authorize('viewAny', Content::class);
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        $query = $user->permission_admin ? Content::query() : Content::query()->whereHas('users', fn (\Illuminate\Contracts\Database\Query\Builder $query) => $query->whereKey($user->id));

        return $query->latest('last_changed_at')->get();
    }
};
?>

<section>
    <div class="flex flex-col gap-6">
        <flux:heading size="xl">{{ __('Setup') }}</flux:heading>
        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
            @forelse ($this->contents as $content)
                <article wire:key="{{ $content->id }}"
                    class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-700">
                    <div class="flex items-start justify-between gap-3">
                        <flux:heading>{{ $content->name }}</flux:heading>
                        <flux:badge :color="$content->active ? 'green' : 'zinc'">
                            {{ $content->active ? __('Active') : __('Inactive') }}
                        </flux:badge>
                    </div>
                    <dl class="mt-4 grid grid-cols-2 gap-3 text-sm">
                        <div>
                            <dt class="text-zinc-500">{{ __('Content ID') }}</dt>
                            <dd>{{ $content->content_id }}</dd>
                        </div>
                        <div>
                            <dt class="text-zinc-500">{{ __('Base') }}</dt>
                            <dd>{{ $content->base_width }} × {{ $content->base_height }}</dd>
                        </div>
                        <div>
                            <dt class="text-zinc-500">{{ __('Rotation') }}</dt>
                            <dd>{{ $content->rotation }}°</dd>
                        </div>
                    </dl>
                </article>
            @empty
                <p class="text-zinc-500">{{ __('No assigned contents.') }}</p>
            @endforelse
        </div>
    </div>
</section>
