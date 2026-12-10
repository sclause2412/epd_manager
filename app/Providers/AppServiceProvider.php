<?php

declare(strict_types=1);

namespace App\Providers;

use App\Models\Content;
use App\Models\User;
use App\Notifications\BaseRenderingFailed;
use App\Policies\ContentPolicy;
use App\Services\Rendering\BaseRenderProblems;
use App\Services\Rendering\FinishedContentRaster;
use App\Services\Rendering\FinishedRasterizer;
use App\Services\Rendering\Raster\InterventionRasterPainter;
use App\Services\Rendering\Raster\RasterPainter;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Intervention\Image\Interfaces\ImageManagerInterface;

final class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(ImageManagerInterface::class, fn (): ImageManagerInterface => ImageManager::usingDriver(Driver::class));
        $this->app->bind(RasterPainter::class, InterventionRasterPainter::class);
        $this->app->bind(FinishedRasterizer::class, FinishedContentRaster::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        Event::listen(NotificationSent::class, function (NotificationSent $event): void {
            if ($event->channel === 'mail' && $event->notification instanceof BaseRenderingFailed
                && ! $event->notification->recovered && $event->notifiable instanceof User) {
                $this->app->make(BaseRenderProblems::class)->markDelivered($event->notification->problemId, $event->notifiable->id);
            }
        });
        if (config('livewire.temporary_file_upload.rules') === null) {
            config(['livewire.temporary_file_upload.rules' => ['required', 'file', 'max:'.(int) ceil(config()->integer('images.max_bytes') / 1024)]]);
        }
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);
        Gate::policy(Content::class, ContentPolicy::class);
        Gate::define('manage-logical-colors', fn (User $user): bool => $user->is_active && $user->permission_admin);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }
}
