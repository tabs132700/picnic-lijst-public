<?php

use App\Http\Controllers\AssistantController;
use App\Http\Middleware\RequireApiKey;
use Illuminate\Support\Facades\Route;

// For other apps and AI assistants: an API key instead of a PIN, no session.
Route::middleware(RequireApiKey::class)->controller(AssistantController::class)->group(function () {
    Route::get('/api/v1/tools', 'index');
    Route::post('/api/v1/tools/{tool}', 'call')->where('tool', '[a-z_]{1,40}');
    Route::post('/mcp', 'mcp');
});
