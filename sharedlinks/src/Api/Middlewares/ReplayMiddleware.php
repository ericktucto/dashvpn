<?php

namespace App\Api\Middlewares;

use Carbon\Carbon;
use Illuminate\Database\ConnectionResolverInterface;
use Override;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Touch\Http\Response;

/**
 * Acepta cada firma una sola vez, para que nadie pueda repetir una petición que
 * capturó. Va después de SignatureMiddleware, que deja la firma ya comprobada.
 */
final class ReplayMiddleware implements MiddlewareInterface
{
    public function __construct(
        protected ContainerInterface $container,
    ) {
    }

    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $signatures = $this->container->get(ConnectionResolverInterface::class)->connection()->table('signatures');
        // Pasada esta hora ya la rechaza SignatureMiddleware: no hace falta recordarla.
        $exp = Carbon::createFromTimestamp(
            (int) $request->getHeaderLine('X-Timestamp') + SignatureMiddleware::MAX_DRIFT,
            date_default_timezone_get(),
        );

        $signatures->clone()->where('exp', '<', Carbon::now()->format('Y-m-d H:i:s'))->delete();
        // El hash es la clave de la tabla: de dos peticiones iguales a la vez, solo una lo guarda.
        $isNew = $signatures->insertOrIgnore([
            'hash' => hash('sha256', (string) $request->getAttribute('signature')),
            'exp' => $exp->format('Y-m-d H:i:s'),
        ]) === 1;

        return $isNew ? $handler->handle($request) : Response::json(['message' => 'Signature already used'], 409);
    }
}
