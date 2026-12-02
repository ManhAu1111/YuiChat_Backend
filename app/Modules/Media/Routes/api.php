<?php

use Illuminate\Support\Facades\Route;
use App\Modules\Media\Controllers\UploadController;

Route::middleware(['auth:sanctum', 'throttle:30,1'])->group(function () {
    Route::post('/upload', [UploadController::class, 'store']);
});
