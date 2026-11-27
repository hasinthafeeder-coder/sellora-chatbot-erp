<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Sellora REST JSON API
|--------------------------------------------------------------------------
|
| Stateless API surface. Browser-session chat lives on the web middleware
| stack (see routes/web.php) so cookie auth and CSRF apply without Sanctum.
|
*/

Route::get('/health', function () {
    return response()->json([
        'status' => 'ok',
        'app' => config('app.name'),
        'phase' => 'ai-sales-proof-v0.1',
    ]);
});
