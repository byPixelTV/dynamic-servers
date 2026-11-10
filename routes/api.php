<?php

use ByPixelTV\Dynamicservers\Http\Controllers\DynamicServerController;
use Illuminate\Support\Facades\Route;

Route::get('/templates', [DynamicServerController::class, 'index'])->name('templates.index');
Route::get('/status', [DynamicServerController::class, 'status'])->name('status');
Route::post('/stop', [DynamicServerController::class, 'stopAll'])->name('stop');
Route::get('/templates/{template}', [DynamicServerController::class, 'show'])->whereNumber('template')->name('templates.show');
Route::patch('/templates/{template}', [DynamicServerController::class, 'update'])->whereNumber('template')->name('templates.update');
Route::post('/templates/{template}/servers', [DynamicServerController::class, 'create'])->whereNumber('template')->name('templates.servers.create');
Route::post('/templates/{template}/stop', [DynamicServerController::class, 'stop'])->whereNumber('template')->name('templates.stop');
Route::post('/templates/{template}/rebuild', [DynamicServerController::class, 'rebuild'])->whereNumber('template')->name('templates.rebuild');
