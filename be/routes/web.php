<?php

use App\Http\Controllers\ImagesController;
use App\Http\Controllers\Mcp\McpOAuthController;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

// Redirect root to CRM dashboard if authenticated, otherwise to login
Route::get('/', function () {
    if ($user = auth('admin')->user()) {
        if ($user->hasPermission(\App\Constants\Permissions::DASHBOARD_VIEW)) {
            return redirect('/dashboard');
        }
        // Fallback to projects list if dashboard is restricted
        return redirect('/projects');
    }
    return redirect()->route('admin.login');
});

// Redirect /login to admin login
Route::get('/login', function () {
    return redirect()->route('admin.login');
})->name('login');

Route::post('/login', function () {
    return redirect()->route('admin.login');
});

// Images (keep for file serving)
Route::get('/img/{path}', [ImagesController::class, 'show'])
    ->where('path', '.*')
    ->name('image');

// Privacy Policy for App Store Review
Route::get('/privacy-policy', function () {
    return view('privacy');
})->name('privacy-policy');

// Native MCP OAuth 2.1 + PKCE + RFC 7591 / RFC 8414 / RFC 9728 Discovery
Route::get('/.well-known/oauth-protected-resource/{path?}', [McpOAuthController::class, 'protectedResourceMetadata'])
    ->where('path', '.*')
    ->withoutMiddleware([VerifyCsrfToken::class, ValidateCsrfToken::class])
    ->name('mcp.oauth.protected-resource');

Route::get('/.well-known/oauth-authorization-server', [McpOAuthController::class, 'authorizationServerMetadata'])
    ->withoutMiddleware([VerifyCsrfToken::class, ValidateCsrfToken::class])
    ->name('mcp.oauth.authorization-server');

Route::middleware('throttle:mcp-oauth')->group(function () {
    Route::get('/oauth/authorize', [McpOAuthController::class, 'showAuthorize'])
        ->name('mcp.oauth.authorize');
    Route::post('/oauth/authorize', [McpOAuthController::class, 'approveAuthorize'])
        ->name('mcp.oauth.authorize.approve');

    Route::post('/oauth/register', [McpOAuthController::class, 'registerClient'])
        ->withoutMiddleware([VerifyCsrfToken::class, ValidateCsrfToken::class])
        ->name('mcp.oauth.register');
    Route::post('/oauth/token', [McpOAuthController::class, 'issueToken'])
        ->withoutMiddleware([VerifyCsrfToken::class, ValidateCsrfToken::class])
        ->name('mcp.oauth.token');
});

// Admin routes
require __DIR__ . '/admin.php';
