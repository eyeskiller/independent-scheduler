<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\HealthController;
use Illuminate\Support\Facades\Route;

Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
Route::get('/dashboard/data', [DashboardController::class, 'data'])->name('dashboard.data');
Route::get('/dashboard/runs/{runId}', [DashboardController::class, 'runDetail'])->name('dashboard.run');
Route::get('/health', HealthController::class)->name('health');
