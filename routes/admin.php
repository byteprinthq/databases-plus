<?php

use Databases\HostsController;
use Databases\Language;
use Illuminate\Support\Facades\Route;

// /api/admin/extensions/databases-plus, administrators only.
Route::middleware(Language::class)->group(function (): void {
    Route::get('/hosts', [HostsController::class, 'index']);
    Route::post('/hosts', [HostsController::class, 'store']);
    Route::patch('/hosts/{host}', [HostsController::class, 'store'])->whereNumber('host');
    Route::post('/hosts/{host}/check', [HostsController::class, 'check'])->whereNumber('host');
    Route::delete('/hosts/{host}', [HostsController::class, 'remove'])->whereNumber('host');
    Route::delete('/left/{left}', [HostsController::class, 'clear'])->whereNumber('left');
    Route::get('/hosts/{host}/bases', [HostsController::class, 'bases'])->whereNumber('host');
    Route::delete('/hosts/{host}/bases/{own}', [HostsController::class, 'drop'])->whereNumber('host')->whereUuid('own');
});
