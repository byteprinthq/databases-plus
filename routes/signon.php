<?php

use Databases\SignonController;
use Illuminate\Support\Facades\Route;

Route::get('/signon', [SignonController::class, 'redeem'])->middleware('throttle:60,1,dbplus-signon');
