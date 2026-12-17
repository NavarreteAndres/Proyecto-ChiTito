<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\TelemetryController;
Route::middleware('throttle:api')->prefix('api')->group(function () {
    Route::get('/device',[TelemetryController::class,'device']);
    Route::get('/telemetry/latest',[TelemetryController::class,'latest']);
    Route::get('/telemetry/history',[TelemetryController::class,'history']);
    Route::get('/telemetry/chart',[TelemetryController::class,'chart']);
});

Route::prefix('api/operations')->middleware('throttle:30,1')->group(function () {
    Route::get('/', [\App\Http\Controllers\OperationController::class, 'index']);
    Route::post('/', [\App\Http\Controllers\OperationController::class, 'store']);
});

Route::get('/api/calibration', [\App\Http\Controllers\OperationController::class, 'calibration'])->middleware('throttle:30,1,calibration-read:');
Route::post('/api/calibration', [\App\Http\Controllers\OperationController::class, 'calibrate'])->middleware('throttle:10,1,calibration-write:');
