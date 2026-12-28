<?php

use Illuminate\Support\Facades\Route;

Route::livewire('/', 'screener.dashboard')->name('screener');
Route::livewire('/momentum', 'screener.momentum-desk')->name('momentum');
Route::livewire('/preset', 'screener.preset-editor')->name('preset');
Route::livewire('/company/{company}', 'company.detail')->name('company');

Route::middleware('family.access')->prefix('family')->name('family.')->group(function () {
    Route::livewire('/', 'family.command-center')->name('dashboard');
    Route::livewire('/tax-planner', 'family.tax-planner')->name('tax-planner');
    Route::livewire('/alpha-lab', 'family.alpha-lab')->name('alpha-lab');
});
