<?php

use Illuminate\Support\Facades\Route;
use ToolsforFiveM\PeopleController;
use ToolsforFiveM\ResourcesController;
use ToolsforFiveM\RightsController;
use ToolsforFiveM\ServerController;

// /api/client/servers/{server}/extensions/cfxtools. The panel lets every person of a server through: each action checks its own rights.
Route::get('/here', [ServerController::class, 'here']);
Route::get('/overview', [ServerController::class, 'overview']);
Route::get('/versions', [ServerController::class, 'versions']);
Route::post('/versions', [ServerController::class, 'version']);
Route::get('/sets', [ServerController::class, 'sets']);
Route::post('/sets', [ServerController::class, 'set']);
Route::get('/job', [ServerController::class, 'job']);
Route::delete('/job', [ServerController::class, 'dismiss']);

Route::get('/resources', [ResourcesController::class, 'index']);
Route::post('/resources/power', [ResourcesController::class, 'power']);
Route::put('/resources/ensure', [ResourcesController::class, 'ensure']);
Route::put('/resources/order', [ResourcesController::class, 'order']);
Route::put('/resources/manage', [ResourcesController::class, 'manage']);
Route::post('/resources/remove', [ResourcesController::class, 'remove']);
Route::post('/resources/copies/{copy}', [ResourcesController::class, 'restore'])->where('copy', '\d{8}-\d{6}-[a-z0-9]{4}');
Route::post('/resources/room', [ResourcesController::class, 'room']);
Route::post('/resources/look', [ResourcesController::class, 'look']);
Route::post('/resources/place', [ResourcesController::class, 'place']);

Route::get('/people', [PeopleController::class, 'index']);
Route::post('/people', [PeopleController::class, 'act']);
Route::post('/people/names', [PeopleController::class, 'names']);

Route::get('/permissions', [RightsController::class, 'index']);
Route::post('/permissions', [RightsController::class, 'change']);
