<?php

namespace App\Api\Middlewares;

use App\Domain\Wireguard\DataException;
use App\Domain\Wireguard\WireguardException;
use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Touch\Http\Response;

final class WireguardErrorMiddleware implements MiddlewareInterface
{
    #[Override]
    public function process(
        ServerRequestInterface $request,
        RequestHandlerInterface $handler,
    ): ResponseInterface {
        try {
            return $handler->handle($request);
        } catch (DataException $e) {
            return Response::json(['message' => $e->getMessage()], 422);
        } catch (WireguardException $e) {
            error_log("wireguard: {$e->getMessage()}");

            return Response::json([
                'message' => 'No se pudo aplicar el cambio en WireGuard. Revisa el registro del servidor.',
            ], 500);
        }
    }
}
