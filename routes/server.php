<?php

use Databases\BrowseController;
use Databases\Language;
use Databases\RowsController;
use Databases\SignonController;
use Databases\SqlController;
use Databases\TasksController;
use Illuminate\Support\Facades\Route;

// /api/client/servers/{server}/extensions/databases-plus. The panel lets every person of a server through: each action checks its
// own rights, and that the database belongs to this server. Names of tables come in the query, because they may hold any character.
Route::middleware(Language::class)->group(function (): void {
    Route::get('/', [BrowseController::class, 'about']);
    Route::prefix('/{base}')->group(function (): void {
        Route::get('/tables', [BrowseController::class, 'tables']);
        Route::get('/structure', [BrowseController::class, 'structure']);
        Route::get('/rows', [RowsController::class, 'index']);
        Route::get('/row', [RowsController::class, 'show']);
        Route::post('/row', [RowsController::class, 'store']);
        Route::patch('/row', [RowsController::class, 'update']);
        Route::delete('/row', [RowsController::class, 'destroy']);
        Route::post('/sql', [SqlController::class, 'run'])->middleware('throttle:60,1,dbplus-sql');
        Route::get('/history', [SqlController::class, 'history']);
        Route::delete('/history', [SqlController::class, 'forget']);
        Route::get('/tasks', [TasksController::class, 'index']);
        Route::post('/import', [TasksController::class, 'import'])->middleware('throttle:20,1,dbplus-import');
        Route::post('/export', [TasksController::class, 'export'])->middleware('throttle:20,1,dbplus-export');
        Route::post('/copy', [TasksController::class, 'copy'])->middleware('throttle:20,1,dbplus-copy');
        Route::post('/empty', [TasksController::class, 'emptied'])->middleware('throttle:20,1,dbplus-empty');
        Route::put('/tasks/{task}/part', [TasksController::class, 'part'])->whereUuid('task');
        Route::post('/tasks/{task}/start', [TasksController::class, 'start'])->whereUuid('task');
        Route::delete('/tasks/{task}', [TasksController::class, 'stop'])->whereUuid('task');
        Route::get('/tasks/{task}/file', [TasksController::class, 'file'])->whereUuid('task');
        Route::post('/open', [SignonController::class, 'open'])->middleware('throttle:20,1,dbplus-open');
    })->where(['base' => '[A-Za-z0-9]+']);
});
