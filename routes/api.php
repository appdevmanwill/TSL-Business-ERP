<?php

use App\Http\Controllers\IntegrationReadController;
use Illuminate\Support\Facades\Route;

Route::get('/v1/status', fn () => ['product' => 'TSL Business', 'api' => 'v1', 'status' => 'ok']);

Route::prefix('v1')->middleware('throttle:60,1')->group(function () {
    Route::get('catalog', [IntegrationReadController::class, 'catalog'])->middleware('api.key:catalog.read');
    Route::get('invoices', [IntegrationReadController::class, 'invoices'])->middleware('api.key:invoices.read');
});
