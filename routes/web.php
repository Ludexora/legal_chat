<?php

use App\Http\Controllers\ChatController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\LawController;
use App\Http\Controllers\ProfileController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', 'throttle:60,1'])->group(function (): void {
    Route::get('/', [DashboardController::class, 'index'])->name('home');

    Route::prefix('chat')->name('chat.')->group(function (): void {
        Route::get('/', [ChatController::class, 'index'])->name('index');
        Route::get('/new', [ChatController::class, 'create'])->name('new');
        Route::post('/', [ChatController::class, 'store'])->middleware('throttle:10,1')->name('store');
    });

    Route::prefix('laws')->name('laws.')->group(function (): void {
        Route::get('/', [LawController::class, 'index'])->name('index');
        Route::get('/{act}', [LawController::class, 'show'])->name('show');
    });

    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');
});

require __DIR__.'/auth.php';
