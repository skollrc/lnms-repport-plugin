<?php

use Illuminate\Support\Facades\Route;
use Skollrc\LnmsRepportPlugin\Http\Controllers\ReportController;

Route::middleware(['web', 'auth'])
    ->prefix('plugin/lnms-repport-plugin')
    ->name('lnms-repport-plugin.')
    ->group(function (): void {
        Route::get('/ui', [ReportController::class, 'index'])->name('index');
        Route::post('/action', [ReportController::class, 'handleAction'])->name('action');
    });
