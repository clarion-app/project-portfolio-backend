<?php

use ClarionApp\ProjectPortfolio\Http\Controllers\ProjectController;
use ClarionApp\ProjectPortfolio\Http\Middleware\AnswersJson;
use Illuminate\Support\Facades\Route;

Route::group(['middleware' => [AnswersJson::class, 'auth:api'], 'prefix' => $this->routePrefix], function () {
    Route::get('projects', [ProjectController::class, 'index'])->name('projectPortfolio.projects.index');
    Route::post('projects', [ProjectController::class, 'store'])->name('projectPortfolio.projects.store');
    Route::get('projects/{id}', [ProjectController::class, 'show'])->name('projectPortfolio.projects.show');
    Route::patch('projects/{id}', [ProjectController::class, 'update'])->name('projectPortfolio.projects.update');
});
