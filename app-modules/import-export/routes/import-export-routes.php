<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;
use Lahatre\ImportExport\Http\Controllers\DatasetController;
use Lahatre\ImportExport\Http\Controllers\ExportController;
use Lahatre\ImportExport\Http\Controllers\ImportController;

Route::group([
    'as'         => 'lahatre.import-export.',
    'prefix'     => 'v1/import-export',
    'middleware' => 'api',
], function (): void {
    Route::group(['middleware' => 'auth.api'], function (): void {
        Route::get('datasets', [DatasetController::class, 'index'])->name('datasets.index');

        Route::apiResource('imports', ImportController::class)->only(['index', 'store', 'show']);
        Route::put('imports/{import}/layout', [ImportController::class, 'updateLayout'])->name('imports.layout.update');
        Route::get('imports/{import}/suggestion', [ImportController::class, 'suggestion'])->name('imports.suggestion.show');
        Route::get('imports/{import}/words', [ImportController::class, 'words'])->name('imports.words.index');
        Route::post('imports/{import}/check', [ImportController::class, 'check'])->name('imports.check');
        Route::post('imports/{import}/confirm', [ImportController::class, 'confirm'])->name('imports.confirm');
        Route::post('imports/{import}/resume', [ImportController::class, 'resume'])->name('imports.resume');
        Route::post('imports/{import}/cancel', [ImportController::class, 'cancel'])->name('imports.cancel');
        Route::get('imports/{import}/rejections', [ImportController::class, 'rejections'])->name('imports.rejections.index');
        Route::get('imports/{import}/rejections/file', [ImportController::class, 'rejectionFile'])->name('imports.rejections.file');

        Route::apiResource('exports', ExportController::class)->only(['index', 'store', 'show']);
        Route::get('exports/{export}/file', [ExportController::class, 'file'])->name('exports.file');
    });
});
