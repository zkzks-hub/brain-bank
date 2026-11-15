<?php

use App\Http\Controllers\Connector\AdvisorController;
use Illuminate\Support\Facades\Route;

/*
| The public advisor (docs/ADVISOR.md), relayed by the client site's connector:
| the visitor's browser talks to the company's own site, and the site calls
| here, signed like every connector request (docs/CONNECTOR.md). Prefix
| /api/connector/advisor. Every parameter is in the signed body.
*/
$handle = '[A-Za-z0-9]{32}';

Route::get('/status', [AdvisorController::class, 'status']);
Route::post('/conversations', [AdvisorController::class, 'start']);
Route::post('/conversations/{handle}/messages', [AdvisorController::class, 'message'])->where('handle', $handle);
Route::post('/conversations/{handle}/feedback', [AdvisorController::class, 'feedback'])->where('handle', $handle);
Route::post('/conversations/{handle}/brief', [AdvisorController::class, 'brief'])->where('handle', $handle);
Route::post('/conversations/{handle}/lead', [AdvisorController::class, 'lead'])->where('handle', $handle);
