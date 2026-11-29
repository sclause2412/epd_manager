<?php

declare(strict_types=1);

use App\Http\Controllers\Api\DisplayController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

Route::match(['GET', 'POST'], '/api/display/current', DisplayController::class)
    ->name('api.display.current');
Route::match(['GET', 'POST'], '/api/display/image', DisplayController::class)
    ->name('api.display.image');

Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::livewire('/contents', 'pages::contents.index')->name('contents.index');
    Route::livewire('/contents/create', 'pages::contents.create')->name('contents.create');
    Route::livewire('/contents/{content}', 'pages::contents.show')->name('contents.show');
    Route::livewire('/contents/{content}/editor', 'pages::contents.editor')->name('contents.editor');
    Route::livewire('/setup', 'pages::contents.setup')->name('setup');
});

Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::view('dashboard', 'dashboard')->name('dashboard');
});

require __DIR__.'/settings.php';
