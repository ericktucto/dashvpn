<?php

namespace App\Api\Middlewares;

use Carbon\Carbon;
use Override;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;
use Touch\Http\Response;

/**
 * Solo deja pasar las peticiones firmadas por una aplicación de `apps`. El
 * nombre de la aplicación queda en el atributo `app` de la petición.
 */
final class SignatureMiddleware implements MiddlewareInterface
{
    // Segundos que puede diferir la hora de la aplicación, hacia atrás o hacia delante.
    private const int MAX_DRIFT = 300;

    public function __construct(
        protected ContainerInterface $container,
    ) {
    }

    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $app = $request->getHeaderLine('X-App');
        $timestamp = $request->getHeaderLine('X-Timestamp');
        $signature = base64_decode($request->getHeaderLine('X-Signature'), true);

        // Se lee `apps` entero: con get("apps.$app") un punto en la cabecera recorreria la configuración.
        $apps = $this->container->get('config')->get('apps');

        if (
            !is_array($apps)
            || !isset($apps[$app])
            || !ctype_digit($timestamp)
            || abs(Carbon::now()->getTimestamp() - (int) $timestamp) > self::MAX_DRIFT
            || $signature === false
            || $signature === ''
        ) {
            return $this->unauthorized();
        }

        $isValid = openssl_verify(
            $timestamp . "\n" . (string) $request->getBody(),
            $signature,
            $this->publicKey($app, (string) $apps[$app]),
            OPENSSL_ALGO_SHA256
        );

        if ($isValid !== 1) {
            return $this->unauthorized();
        }

        $request->getBody()->rewind();

        return $handler->handle($request->withAttribute('app', $app));
    }

    private function publicKey(string $app, string $path): \OpenSSLAsymmetricKey
    {
        // Las rutas relativas parten de la carpeta de config.yml, no de public/.
        if (!str_starts_with($path, '/')) {
            $path = $this->container->get('path') . '/' . $path;
        }

        $key = is_file($path) && is_readable($path)
            ? openssl_pkey_get_public((string) file_get_contents($path))
            : false;

        if ($key === false) {
            throw new RuntimeException("No se puede leer la llave publica de '{$app}': {$path}");
        }

        return $key;
    }

    private function unauthorized(): ResponseInterface
    {
        return Response::json(['message' => 'Unauthorized'], 401);
    }
}
