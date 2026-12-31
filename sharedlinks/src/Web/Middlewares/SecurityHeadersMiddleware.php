<?php

namespace App\Web\Middlewares;

use Override;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Añade las cabeceras de seguridad a todas las respuestas. Se ponen aquí y no en
 * el servidor web para que no dependan de cómo se instale.
 */
final class SecurityHeadersMiddleware implements MiddlewareInterface
{
    // La pagina muestra una clave privada: solo se cargan scripts, estilos y fuentes
    // de este mismo sitio, sin código en línea ni eval.
    private const array HEADERS = [
        'Content-Security-Policy' => "default-src 'none'; script-src 'self'; style-src 'self'; font-src 'self'; "
            . "form-action 'self'; base-uri 'none'; frame-ancestors 'none'",
        'Referrer-Policy' => 'no-referrer',
        'X-Content-Type-Options' => 'nosniff',
        'Cache-Control' => 'no-store',
    ];

    #[Override]
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);
        foreach (self::HEADERS as $name => $value) {
            $response = $response->withHeader($name, $value);
        }

        return $response;
    }
}
