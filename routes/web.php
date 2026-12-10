<?php

declare(strict_types=1);

use App\Http\Controllers\ContentPreviewImageController;
use App\Http\Controllers\ContentUploadedImageController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::view('/elevation/confirm', 'elevation-confirm')->name('elevation.confirm');
    Route::livewire('/logical-colors', 'pages::logical-colors.index')
        ->middleware(['can:manage-logical-colors', 'elevated'])->name('logical-colors.index');
    Route::livewire('/contents', 'pages::contents.index')->name('contents.index');
    Route::livewire('/contents/create', 'pages::contents.create')->name('contents.create');
    Route::livewire('/contents/{content}/editor', 'pages::contents.editor')->name('contents.editor');
    Route::get('/contents/{content}/preview-image/{token}', ContentPreviewImageController::class)
        ->name('contents.preview-image');
    Route::get('/contents/{content}/uploaded-image/{asset}', ContentUploadedImageController::class)
        ->whereUuid('asset')->name('contents.uploaded-image');
    Route::livewire('/contents/{content}/settings', 'pages::contents.settings')->name('contents.settings');
    Route::livewire('/setup', 'pages::contents.setup')->name('setup');
});

Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::view('dashboard', 'dashboard')->name('dashboard');
});

require __DIR__.'/settings.php';
