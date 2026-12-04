<?php

use App\Http\Controllers\ChoiceSuggestionsController;
use App\Http\Controllers\CustomerGeneratorController;
use App\Http\Controllers\DatasetGeneratorController;
use App\Http\Controllers\RelatedDatasetController;
use Illuminate\Support\Facades\Route;

Route::get('/', [DatasetGeneratorController::class, 'index'])->name('generator.index');
Route::post('/datasets/preview', [DatasetGeneratorController::class, 'preview'])->name('datasets.preview');
Route::post('/datasets/download', [DatasetGeneratorController::class, 'download'])->name('datasets.download');
Route::post('/datasets/choices/suggest', ChoiceSuggestionsController::class)
    ->middleware('throttle:60,1')->name('datasets.choices.suggest');

$relatedScenarios = array_keys(config('related_datasets'));
Route::get('/gekoppelde-datasets/{scenario?}', [RelatedDatasetController::class, 'index'])
    ->whereIn('scenario', $relatedScenarios)->name('related.index');
Route::post('/gekoppelde-datasets/{scenario}/preview', [RelatedDatasetController::class, 'preview'])
    ->whereIn('scenario', $relatedScenarios)->name('related.preview');
Route::post('/gekoppelde-datasets/{scenario}/download', [RelatedDatasetController::class, 'download'])
    ->whereIn('scenario', $relatedScenarios)->name('related.download');

// Keep existing customer preview/export requests compatible.
Route::post('/preview', [CustomerGeneratorController::class, 'preview'])->name('generator.preview');
Route::post('/export/csv', [CustomerGeneratorController::class, 'csv'])->name('generator.export.csv');
Route::post('/export/json', [CustomerGeneratorController::class, 'json'])->name('generator.export.json');
