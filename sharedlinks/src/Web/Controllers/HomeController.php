<?php

namespace App\Web\Controllers;

use App\Models\SharedLink;
use Carbon\Carbon;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Database\ConnectionResolverInterface;
use League\Route\Http\Exception as HttpException;
use Psr\Http\Message\ResponseInterface;
use Touch\Http\Request;
use Touch\Plugin\Twig\EngineTemplate;

final class HomeController
{
    // Con más texto el QR no se lee bien a 300 px.
    private const int MAX_QR_BYTES = 1000;

    // El mismo tope que pone nginx: esta ruta no pide firma, y leer un cuerpo mucho mayor agota la memoria.
    private const int MAX_BODY_BYTES = 1024 * 1024;

    /**
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function __construct(
        protected EngineTemplate $twig,
        ConnectionResolverInterface $resolver,
    ) {
        SharedLink::setConnectionResolver($resolver);
    }

    /**
     * @psalm-suppress PossiblyUnusedMethod
     * @param array{slug: string} $args
     */
    public function index(
        Request $_request,
        array $args
    ): ResponseInterface {
        $sharedLink = $this->findLink($args['slug']);

        return $sharedLink === null || $sharedLink->isUsed()
            ? $this->closed($sharedLink)
            : $this->twig->render('index');
    }

    /**
     * @psalm-suppress PossiblyUnusedMethod
     * @param array{slug: string} $args
     */
    public function peer(
        Request $request,
        array $args,
    ): ResponseInterface {
        // Se lee como mucho un byte de más, para no cargar entero un cuerpo enorme.
        $form = Utils::copyToString($request->getBody(), self::MAX_BODY_BYTES + 1);
        if (strlen($form) > self::MAX_BODY_BYTES) {
            throw new HttpException(413);
        }

        $sharedLink = $this->findLink($args['slug']);
        // Antes de mirar el código: el de un link usado esta borrado.
        if ($sharedLink === null || $sharedLink->isUsed()) {
            return $this->closed($sharedLink);
        }

        $body = [];
        parse_str($form, $body);

        if (array_key_exists('otp', $body) === false) {
            return $this->twig->render('index', [
                'error' => 'Debes enviar un código',
            ])->withStatus(422);
        }
        if (!is_string($body['otp']) || !hash_equals($sharedLink->otp, $body['otp'])) {
            return $this->twig->render('index', [
                'error' => 'Código inválido',
            ])->withStatus(422);
        }

        if (!$sharedLink->markOpened()) {
            // Cambió despues de leerlo: se lee otra vez para saber si se usó o se anuló.
            return $this->closed($this->findLink($args['slug']));
        }

        // Solo lo que la pagina muestra: el código no llega a la plantilla.
        return $this->twig->render('sharedlink', [
            'name' => $sharedLink->name,
            'contents' => $sharedLink->contents,
            'qr' => $sharedLink->qr && strlen($sharedLink->contents) <= self::MAX_QR_BYTES,
            'once' => $sharedLink->once,
        ]);
    }

    // La pagina de un link que ya no se puede abrir: vencido (null) o usado.
    private function closed(?SharedLink $sharedLink): ResponseInterface
    {
        return $this->twig->render('expirated', ['used' => $sharedLink !== null]);
    }

    private function findLink(string $slug): ?SharedLink
    {
        SharedLink::cleanExpired();

        /** @var SharedLink|null */
        return SharedLink::query()
            ->where('slug', $slug)
            ->where('exp', '>', Carbon::now()->format('Y-m-d H:i:s'))
            ->first();
    }
}
