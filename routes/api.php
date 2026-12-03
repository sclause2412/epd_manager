<?php

declare(strict_types=1);

use App\Http\Controllers\Api\DisplayController;
use Illuminate\Support\Facades\Route;

Route::match(['GET', 'POST'], '/display/current', [DisplayController::class, 'index'])
    ->name('api.display.current');
Route::match(['GET', 'POST'], '/display/image', [DisplayController::class, 'show'])
    ->name('api.display.image');
