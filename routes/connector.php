<?php

use App\Http\Controllers\Connector\ExportController;
use App\Http\Controllers\Connector\SiteBatchController;
use App\Http\Controllers\Connector\SourceFileController;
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

// The site's own source files for a complete export (docs/CONNECTOR.md "Source files").
Route::post('/exports/{key}/files/check', [SourceFileController::class, 'check'])->where('key', $key);
Route::post('/exports/{key}/files', [SourceFileController::class, 'store'])->where('key', $key);

// Change batches the site pulls, applies and undoes (docs/CONNECTOR.md "Change batches", docs/SITE-SYNC.md).
// Every parameter is in the signed body: the query string is not signed.
Route::get('/site-batches', [SiteBatchController::class, 'index']);
Route::get('/site-batches/{number}', [SiteBatchController::class, 'show'])->whereNumber('number');
Route::post('/site-batches/{number}/start', [SiteBatchController::class, 'start'])->whereNumber('number');
Route::post('/site-batches/{number}/items', [SiteBatchController::class, 'items'])->whereNumber('number');
Route::post('/site-batches/{number}/finish', [SiteBatchController::class, 'finish'])->whereNumber('number');
