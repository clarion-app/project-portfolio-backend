<?php

use ClarionApp\ProjectPortfolio\Http\Controllers\AnalysisSettingsController;
use ClarionApp\ProjectPortfolio\Http\Controllers\NodeSettingsController;
use ClarionApp\ProjectPortfolio\Http\Controllers\ProjectController;
use ClarionApp\ProjectPortfolio\Http\Middleware\AnswersJson;
use ClarionApp\ProjectPortfolio\Http\Middleware\RefusesUnofferedAssistantCalls;
use Illuminate\Support\Facades\Route;

Route::group(['middleware' => [AnswersJson::class, 'auth:api', RefusesUnofferedAssistantCalls::class], 'prefix' => $this->routePrefix], function () {
    Route::get('projects', [ProjectController::class, 'index'])->name('projectPortfolio.projects.index');
    Route::post('projects', [ProjectController::class, 'store'])->name('projectPortfolio.projects.store');
    Route::get('projects/{id}', [ProjectController::class, 'show'])->name('projectPortfolio.projects.show');
    Route::patch('projects/{id}', [ProjectController::class, 'update'])->name('projectPortfolio.projects.update');
    Route::post('projects/{id}/check', [ProjectController::class, 'check'])->name('projectPortfolio.projects.check');
    Route::post('projects/{id}/pause', [ProjectController::class, 'pause'])->name('projectPortfolio.projects.pause');
    Route::post('projects/{id}/resume', [ProjectController::class, 'resume'])->name('projectPortfolio.projects.resume');
    Route::put('projects/{id}/pulling', [ProjectController::class, 'pulling'])->name('projectPortfolio.projects.pulling');
    Route::post('projects/{id}/pull', [ProjectController::class, 'pull'])->name('projectPortfolio.projects.pull');
    Route::delete('projects/{id}', [ProjectController::class, 'destroy'])->name('projectPortfolio.projects.remove');
    Route::post('projects/{id}/move', [ProjectController::class, 'move'])->name('projectPortfolio.projects.move');
    Route::get('projects/{id}/change-notes', [ProjectController::class, 'changeNotes'])->name('projectPortfolio.projects.changeNotes');

    Route::get('settings/analysis-model', [AnalysisSettingsController::class, 'show'])->name('projectPortfolio.settings.show');
    Route::put('settings/analysis-model', [AnalysisSettingsController::class, 'update'])->name('projectPortfolio.settings.update');
    Route::delete('settings/analysis-model', [AnalysisSettingsController::class, 'clear'])->name('projectPortfolio.settings.clear');
    Route::post('settings/analysis-model/test', [AnalysisSettingsController::class, 'test'])->name('projectPortfolio.settings.test');
    Route::get('settings/analysis-model/test', [AnalysisSettingsController::class, 'testResult'])->name('projectPortfolio.settings.testResult');

    Route::get('settings/node', [NodeSettingsController::class, 'show'])->name('projectPortfolio.nodeSettings.show');
    Route::put('settings/node/{setting}', [NodeSettingsController::class, 'update'])
        ->whereIn('setting', ['pull_enabled', 'pull_interval_minutes', 'scan_interval_minutes', 'requests_per_run', 'requests_per_day'])
        ->name('projectPortfolio.nodeSettings.update');
    Route::delete('settings/node/{setting}', [NodeSettingsController::class, 'reset'])
        ->whereIn('setting', ['pull_enabled', 'pull_interval_minutes', 'scan_interval_minutes', 'requests_per_run', 'requests_per_day', 'allowed_locations'])
        ->name('projectPortfolio.nodeSettings.reset');
    Route::post('settings/node/allowed-locations', [NodeSettingsController::class, 'addLocation'])->name('projectPortfolio.nodeSettings.addLocation');
    Route::get('settings/node/allowed-locations/{key}/removal', [NodeSettingsController::class, 'removal'])
        ->where('key', '[0-9a-f]{64}')
        ->name('projectPortfolio.nodeSettings.removal');
    Route::delete('settings/node/allowed-locations/{key}', [NodeSettingsController::class, 'removeLocation'])
        ->where('key', '[0-9a-f]{64}')
        ->name('projectPortfolio.nodeSettings.removeLocation');
});
