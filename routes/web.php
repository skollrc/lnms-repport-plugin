<?php

use Illuminate\Support\Facades\Route;
use NetOps\TrafficReporter\Http\Controllers\TrafficReporterController;

Route::middleware(['web', 'auth', 'can:admin'])
    ->prefix('plugins/traffic-reporter')
    ->name('traffic-reporter.')
    ->group(function (): void {
        Route::get('/', [TrafficReporterController::class, 'index'])->name('index');
        Route::get('/ports/search', [TrafficReporterController::class, 'searchPorts'])->name('ports.search');
        Route::get('/tasks/{taskId}/preview', [TrafficReporterController::class, 'preview'])->name('tasks.preview');

        Route::post('/settings', [TrafficReporterController::class, 'saveGlobalSettings'])->name('settings.save');
        Route::post('/tasks', [TrafficReporterController::class, 'createTask'])->name('tasks.create');
        Route::post('/tasks/clone', [TrafficReporterController::class, 'cloneTask'])->name('tasks.clone');
        Route::post('/tasks/{taskId}', [TrafficReporterController::class, 'saveTaskSettings'])->name('tasks.save');
        Route::post('/tasks/{taskId}/delete', [TrafficReporterController::class, 'deleteTask'])->name('tasks.delete');
        Route::post('/tasks/{taskId}/test-send', [TrafficReporterController::class, 'testSend'])->name('tasks.test');

        Route::post('/tasks/{taskId}/ports', [TrafficReporterController::class, 'addPort'])->name('ports.add');
        Route::post('/tasks/{taskId}/ports/update', [TrafficReporterController::class, 'updatePort'])->name('ports.update');
        Route::post('/tasks/{taskId}/ports/move', [TrafficReporterController::class, 'movePort'])->name('ports.move');
        Route::post('/tasks/{taskId}/ports/delete', [TrafficReporterController::class, 'deletePort'])->name('ports.delete');
    });
