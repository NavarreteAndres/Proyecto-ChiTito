<?php
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\TelemetryController;
use App\Http\Middleware\VerifyControlOrigin;
Route::middleware('throttle:api')->prefix('api')->group(function () {
    Route::get('/device',[TelemetryController::class,'device']);
    Route::get('/telemetry/latest',[TelemetryController::class,'latest']);
    Route::get('/telemetry/history',[TelemetryController::class,'history']);
    Route::get('/telemetry/chart',[TelemetryController::class,'chart']);
});
Route::post('/api/telemetry/weight-zero',[TelemetryController::class,'zeroEstimatedWeight'])
    ->middleware([VerifyControlOrigin::class,'throttle:10,1,weight-zero:']);

Route::prefix('api/operations')->group(function () {
    Route::get('/', [\App\Http\Controllers\OperationController::class, 'index'])->middleware('throttle:120,1,operations-read:');
    Route::post('/', [\App\Http\Controllers\OperationController::class, 'store'])->middleware([VerifyControlOrigin::class,'throttle:30,1,operations-write:']);
});

Route::prefix('api/pets')->group(function () {
    $controller = \App\Http\Controllers\PetsController::class;
    Route::middleware('throttle:120,1,pets-read:')->group(function () use ($controller) {
        Route::get('/overview',[$controller,'overview']);
        Route::get('/history',[$controller,'history']);
        Route::get('/',[$controller,'index']);
    });
    Route::middleware([VerifyControlOrigin::class,'throttle:40,1,pets-write:'])->group(function () use ($controller) {
        Route::put('/portions',[$controller,'portions']);
        Route::post('/',[$controller,'store']);
        Route::patch('/{id}',[$controller,'rename'])->whereNumber('id');
        Route::delete('/{id}/tags/{tag}',[$controller,'unlink'])->whereNumber(['id','tag']);
        Route::delete('/{id}',[$controller,'remove'])->whereNumber('id');
    });
});
