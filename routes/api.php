<?php

use App\Http\Controllers\SaeImportController;
use App\Http\Middleware\AuthenticateSaeConnector;
use Illuminate\Support\Facades\Route;

Route::post('/integracion/sae', [SaeImportController::class, 'sync'])
    ->middleware(['throttle:20,1', AuthenticateSaeConnector::class])
    ->name('services.api.sync');
