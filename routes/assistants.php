<?php

use App\Http\Controllers\Assistants\McpController;
use App\Http\Controllers\Assistants\OAuthController;
use Illuminate\Support\Facades\Route;

/*
| « Assistants IA » (docs/assistants-ia.md): the MCP server given to Claude, ChatGPT, Le Chat…
| (https://api.vixeo.app/mcp) and its OAuth sign-in, at the root of the API host (outside /api/v1:
| the addresses the assistants look for).
*/
Route::get('.well-known/oauth-protected-resource', [OAuthController::class, 'protectedResource'])->name('assistants.resource');
Route::get('.well-known/oauth-protected-resource/mcp', [OAuthController::class, 'protectedResource']);
Route::get('.well-known/oauth-authorization-server', [OAuthController::class, 'authorizationServer'])->name('assistants.server');
Route::get('.well-known/oauth-authorization-server/mcp', [OAuthController::class, 'authorizationServer']);

Route::prefix('oauth')->name('oauth.')->middleware('throttle:assistants-oauth')->group(function () {
    Route::post('register', [OAuthController::class, 'register'])->name('register');
    Route::get('authorize', [OAuthController::class, 'authorize'])->name('authorize');
    Route::post('token', [OAuthController::class, 'token'])->name('token');
    Route::post('revoke', [OAuthController::class, 'revoke'])->name('revoke');
});

Route::post('mcp', [McpController::class, 'handle'])->middleware('throttle:mcp')->name('mcp');
Route::match(['get', 'delete'], 'mcp', [McpController::class, 'notAllowed']);
