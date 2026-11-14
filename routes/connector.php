<?php

use App\Http\Controllers\Connector\ExportController;
use Illuminate\Support\Facades\Route;

/*
| Called by the client site's connector, never by a browser (docs/CONNECTOR.md).
| Prefix /api/connector. No session, no cookies, no CSRF: every request is signed
| (VerifyConnectorSignature) and rate limited per address.
*/
$key = '[A-Za-z0-9-]{8,36}';

Route::post('/ping', [ExportController::class, 'ping']);
Route::post('/exports', [ExportController::class, 'start']);
Route::get('/exports/{key}', [ExportController::class, 'show'])->where('key', $key);
Route::put('/exports/{key}/chunks/{number}', [ExportController::class, 'chunk'])->where('key', $key)->whereNumber('number');
Route::post('/exports/{key}/finish', [ExportController::class, 'finish'])->where('key', $key);
