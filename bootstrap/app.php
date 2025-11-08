<?php

require_once __DIR__.'/../vendor/autoload.php';

(new Laravel\Lumen\Bootstrap\LoadEnvironmentVariables(
    dirname(__DIR__)
))->bootstrap();

date_default_timezone_set(env('APP_TIMEZONE', 'UTC'));

$app = new Laravel\Lumen\Application(
    dirname(__DIR__)
);

$app->withFacades();

// Registrar bindings
$app->singleton(
    Illuminate\Contracts\Debug\ExceptionHandler::class,
    App\Exceptions\Handler::class
);

$app->singleton(
    Illuminate\Contracts\Console\Kernel::class,
    App\Console\Kernel::class
);

// Registrar servicio OdooClient
$app->singleton(App\Services\OdooClient::class, function ($app) {
    return new App\Services\OdooClient();
});

// ✅ AGREGAR CORS MIDDLEWARE
$app->middleware([
    \App\Http\Middleware\CorsMiddleware::class,
]);

// Configuraciones
$app->configure('app');
$app->configure('database');

// Cargar rutas
$app->router->group([
    'namespace' => 'App\Http\Controllers',
], function ($router) {
    require __DIR__.'/../routes/web.php';
});

return $app;