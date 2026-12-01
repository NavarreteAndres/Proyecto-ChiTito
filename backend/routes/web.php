<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\TelemetryController;
Route::middleware('throttle:api')->prefix('api')->group(function () {
    Route::get('/device',[TelemetryController::class,'device']);
    Route::get('/telemetry/latest',[TelemetryController::class,'latest']);
    Route::get('/telemetry/history',[TelemetryController::class,'history']);
    Route::get('/telemetry/chart',[TelemetryController::class,'chart']);
});
