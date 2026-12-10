<?php

use App\Models\User;
use App\Services\ElevationService;
use Flux\Flux;
use Illuminate\Session\SessionManager;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Attributes\Validate;
use Livewire\Component;

new class extends Component
{
    #[Locked]
    public bool $isElevated = false;

    #[Locked]
    public bool $canElevate = false;

    #[Locked]
    public bool $hasElevationPermission = false;

    #[Locked]
    public ?int $expiresAt = null;

    #[Locked]
    public bool $isElevationChallenge = false;

    public bool $showElevationModal = false;

    #[Validate('required|digits:6', onUpdate: false)]
    public string $code = '';

    public function mount(ElevationService $elevationService): void
    {
        $this->refreshElevationStatus($elevationService);
        $this->isElevationChallenge = request()->routeIs('elevation.confirm');

        if ($this->isElevationChallenge) {
            if ($this->isElevated) {
                $this->redirect(redirect()->intended(route('dashboard'))->getTargetUrl(), navigate: true);

                return;
            }

            $this->openElevationModal($elevationService);
        }
    }

    #[On('two-factor-enabled')]
    #[On('two-factor-disabled')]
    public function refreshElevationStatus(ElevationService $elevationService): void
    {
        $user = Auth::user()?->fresh();

        if (! $user instanceof User) {
            $this->canElevate = false;
            $this->hasElevationPermission = false;
            $this->isElevated = false;
            $this->expiresAt = null;

            return;
        }

        $this->hasElevationPermission = $elevationService->hasElevationPermission($user);
        $this->canElevate = $elevationService->canElevate($user);
        $this->expiresAt = $elevationService->activeUntil($user, $this->currentSession());
        $this->isElevated = $this->expiresAt !== null;

        if (! $this->hasElevationPermission) {
            $this->closeElevationModal();
        }
    }

    #[On('request-elevation')]
    public function openElevationModal(ElevationService $elevationService): void
    {
        $user = Auth::user()?->fresh();

        abort_unless($user instanceof User && $elevationService->hasElevationPermission($user), 403);

        if (! $elevationService->canElevate($user)) {
            session()->put('elevation.two_factor_setup_notice', true);
            $this->redirectRoute('security.edit', navigate: true);

            return;
        }

        $this->reset('code');
        $this->resetErrorBag();
        $this->showElevationModal = true;
    }

    public function activateElevation(ElevationService $elevationService): void
    {
        $user = Auth::user()?->fresh();

        abort_unless($user instanceof User && $elevationService->hasElevationPermission($user), 403);

        $this->validate();

        $rateLimitKey = 'elevation:'.$user->id.':'.$this->currentSession()->getId();

        if (RateLimiter::tooManyAttempts($rateLimitKey, 5)) {
            throw ValidationException::withMessages([
                'code' => __('Too many attempts. Try again in :seconds seconds.', [
                    'seconds' => RateLimiter::availableIn($rateLimitKey),
                ]),
            ]);
        }

        RateLimiter::hit($rateLimitKey, 60);

        if (! $elevationService->activate($user, $this->code, $this->currentSession())) {
            $message = $elevationService->isValidCodeIgnoringReuse($user, $this->code) ? __('This authenticator code has already been used. Please wait for a new code and try again.') : __('The authenticator code is invalid.');
            $this->addError('code', $message);
            $this->reset('code');

            return;
        }

        RateLimiter::clear($rateLimitKey);
        $this->showElevationModal = false;
        $this->reset('code');
        $this->refreshElevationStatus($elevationService);

        Flux::toast(variant: 'success', text: __('Elevation enabled for 30 minutes.'));

        if ($this->isElevationChallenge) {
            $this->redirect(redirect()->intended(route('dashboard'))->getTargetUrl(), navigate: true);
        }
    }

    public function deactivate(ElevationService $elevationService): void
    {
        abort_unless(Auth::user() instanceof User, 403);

        $elevationService->deactivate($this->currentSession());
        $this->refreshElevationStatus($elevationService);

        Flux::toast(variant: 'success', text: __('Elevation disabled.'));
    }

    public function closeElevationModal(): void
    {
        $this->showElevationModal = false;
        $this->reset('code');
        $this->resetErrorBag();
    }

    private function currentSession(): Store
    {
        $session = resolve(SessionManager::class)->driver();

        throw_unless($session instanceof Store, \LogicException::class, 'The configured session driver does not use the Laravel session store.');

        if (! $session->isStarted()) {
            $session->start();
        }

        return $session;
    }
};
?>

<div wire:poll.15s="refreshElevationStatus" class="contents" x-data x-init="const updateNavigation = () => window.dispatchEvent(new CustomEvent('elevation-status', {
    detail: { active: $wire.isElevated }
}));
updateNavigation();
$wire.$watch('isElevated', updateNavigation);">
    @if ($hasElevationPermission && $isElevated)
        <flux:sidebar.item icon="key" wire:click="deactivate"
            class="h-auto! py-1! text-red-600! dark:text-red-400! min-h-12">
            <div class="flex items-center gap-2">
                <div class="flex flex-col">
                    <span class="text-red-600 dark:text-red-400">{{ __('Elevation active') }}</span>
                    <span
                        class="text-xs font-normal text-zinc-500 dark:text-zinc-400">{{ __('Click to deactivate') }}</span>
                </div>
                <span x-data="{ now: Math.floor(Date.now() / 1000), expiresAt: $wire.expiresAt }" x-init="setInterval(() => now = Math.floor(Date.now() / 1000), 1000);
                $wire.$watch('expiresAt', value => expiresAt = value)"
                    class="ms-auto shrink-0 text-xs text-zinc-500 dark:text-zinc-400"
                    x-text="(() => {
                        const remaining = Math.max(0, expiresAt - now);
                        return `${Math.floor(remaining / 60)}:${String(remaining % 60).padStart(2, '0')}`;
                    })()">30:00</span>
            </div>
        </flux:sidebar.item>
    @elseif ($hasElevationPermission)
        <flux:sidebar.item icon="key" wire:click="openElevationModal">
            {{ __('Elevate session') }}
        </flux:sidebar.item>
    @endif

    @if ($hasElevationPermission)
        @teleport('body')
            <flux:modal wire:model.self="showElevationModal" @close="closeElevationModal" class="md:w-96">
                <div class="space-y-6">
                    <div class="space-y-2">
                        <flux:heading size="lg">{{ __('Elevate session') }}</flux:heading>
                        <flux:text>
                            {{ __('Enter the current 6-digit code from your authenticator app. Elevation lasts 30 minutes.') }}
                        </flux:text>
                    </div>

                    <form wire:submit="activateElevation" class="space-y-6">
                        <flux:otp wire:model="code" length="6" label="{{ __('Authenticator code') }}" class="mx-auto" />

                        <div class="flex justify-end gap-3">
                            <flux:button variant="outline" type="button" wire:click="closeElevationModal">
                                {{ __('Cancel') }}
                            </flux:button>
                            <flux:button variant="primary" type="submit">
                                {{ __('Elevate for 30 minutes') }}
                            </flux:button>
                        </div>
                    </form>
                </div>
            </flux:modal>
        @endteleport
    @endif
</div>
