<?php

use App\Http\Controllers\Api\IngestController;
use Illuminate\Support\Facades\Route;

Route::post('/v1/ingest', [IngestController::class, 'ingest'])->name('api.v1.ingest');
