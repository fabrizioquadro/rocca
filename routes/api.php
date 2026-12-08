<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\RelatorioApiController;

Route::get('/openapi.json', fn () => response()->file(resource_path('api/openapi.json'), [
    'Content-Type' => 'application/json; charset=UTF-8',
]));

Route::middleware(['auth:sanctum', 'abilities:reports:read', 'throttle:api'])->prefix('v1')->group(function () {
    Route::get('/relatorios', [RelatorioApiController::class, 'index']);
    Route::get('/relatorios/{relatorio}', [RelatorioApiController::class, 'show'])
        ->whereIn('relatorio', array_keys(\App\Http\Controllers\RelatorioController::RELATORIOS));
});

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

Route::middleware('auth:sanctum')->get('/user', function (Request $request) {
    return $request->user();
});
