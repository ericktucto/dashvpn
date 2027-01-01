<?php

require_once dirname(__DIR__) . '/vendor/autoload.php';

use App\Api\Controllers\LinkController;
use App\Api\Middlewares\ReplayMiddleware;
use App\Api\Middlewares\SignatureMiddleware;
use App\Services\PrunedRateLimitStorage;
use App\Web\Controllers\HomeController;
use App\Web\Middlewares\SecurityHeadersMiddleware;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Touch\Application;
use Touch\Core\Kernel;
use Touch\Http\CacheRateLimitStorage;
use Touch\Http\RateLimit;
use Touch\Plugin\Eloquent\EloquentProvider;
use Touch\Plugin\Twig\TwigProvider;

// APP_CONFIG solo se usa en las pruebas; en el servidor se lee config.yml.
$config = getenv('APP_CONFIG') ?: 'config.yml';
$kernel = new Kernel(dirname(__DIR__) . '/' . $config);
$kernel->addProvider(new EloquentProvider());
$kernel->addProvider(new TwigProvider(errorPages: true));
$app = Application::create($kernel);

// Con wrap() las cabeceras salen tambien en las respuestas de error.
$app->route()->wrap(new SecurityHeadersMiddleware());

$app->route()->get("/{slug}", [HomeController::class, 'index']);

// Limita los intentos del codigo de 6 digitos durante los 15 minutos que dura un link.
// El limite por IP va primero, para que una sola IP no agote el limite del link.
// En las pruebas los contadores quedan en memoria, para que no pasen de una prueba a otra.
// En disco, los caducados se borran cada 15 minutos.
if ($config === 'config.testing.yml') {
    $storage = new CacheRateLimitStorage(new ArrayAdapter());
} else {
    $pool = new FilesystemAdapter('rate', directory: dirname(__DIR__) . '/var/rate-limit');
    $storage = new PrunedRateLimitStorage(new CacheRateLimitStorage($pool), $pool);
}
$app->route()
    ->post("/{slug}", [HomeController::class, 'peer'])
    ->middleware(new RateLimit($storage, 'otp-ip', max: 10, perSeconds: 900))
    ->middleware(new RateLimit(
        $storage,
        'otp-link',
        max: 30,
        perSeconds: 900,
        by: fn(ServerRequestInterface $request): string => $request->getUri()->getPath(),
    ));

// El limite va despues de la firma: sin una firma valida no se gasta el tope de
// ninguna aplicación ni se crean contadores, y tampoco repitiendo una ya usada. Como
// un link dura 15 minutos, cada aplicación tiene como mucho unos 200 vivos.
$app->route()
    ->post("/api/links", [LinkController::class, 'store'])
    ->middleware(new SignatureMiddleware($app->getContainer()))
    ->middleware(new ReplayMiddleware($app->getContainer()))
    ->middleware(new RateLimit(
        $storage,
        'api-app',
        max: 100,
        perSeconds: 900,
        by: fn(ServerRequestInterface $request): string => (string) $request->getAttribute('app'),
    ));

// Tiene su propio limite, para que preguntar no gaste el tope de links.
$app->route()
    ->post("/api/links/status", [LinkController::class, 'status'])
    ->middleware(new SignatureMiddleware($app->getContainer()))
    ->middleware(new RateLimit(
        $storage,
        'api-status',
        max: 300,
        perSeconds: 900,
        by: fn(ServerRequestInterface $request): string => (string) $request->getAttribute('app'),
    ));

// Tambien aparte: preguntar mucho no debe impedir anular un link.
$app->route()
    ->post("/api/links/revoke", [LinkController::class, 'revoke'])
    ->middleware(new SignatureMiddleware($app->getContainer()))
    ->middleware(new RateLimit(
        $storage,
        'api-revoke',
        max: 100,
        perSeconds: 900,
        by: fn(ServerRequestInterface $request): string => (string) $request->getAttribute('app'),
    ));

return $app;
