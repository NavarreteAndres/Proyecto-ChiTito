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

Route::prefix('api/pets')->middleware('throttle:40,1,pets:')->group(function () {
    $controller = \App\Http\Controllers\PetsController::class;
    Route::get('/overview',[$controller,'overview']);
    Route::get('/history',[$controller,'history']);
    Route::put('/portions',[$controller,'portions']);
    Route::get('/',[$controller,'index']);
    Route::post('/',[$controller,'store']);
    Route::patch('/{id}',[$controller,'rename'])->whereNumber('id');
    Route::delete('/{id}/tags/{tag}',[$controller,'unlink'])->whereNumber(['id','tag']);
    Route::delete('/{id}',[$controller,'remove'])->whereNumber('id');
});
Route::post('/api/browser-access', [\App\Services\OperatorAccess::class, 'start'])->middleware('throttle:6,1,browser-access:');
Route::delete('/api/browser-access', [\App\Services\OperatorAccess::class, 'end'])->middleware('throttle:6,1,browser-access:');
