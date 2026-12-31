<?php

namespace App\Web\Controllers;

use App\Models\SharedLink;
use Carbon\Carbon;
use GuzzleHttp\Psr7\Response;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Http\Message\ResponseInterface;
use Touch\Http\Request;
use Touch\Plugin\Twig\EngineTemplate;

final class HomeController
{
    // Con más texto el QR no se lee bien a 300 px.
    private const int MAX_QR_BYTES = 1000;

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
        return $this->findLink($args['slug']) === null
            ? $this->twig->render('expirated')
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
        $sharedLink = $this->findLink($args['slug']);
        if ($sharedLink === null) {
            return $this->twig->render('expirated');
        }

        $body = [];
        parse_str($request->getBody()->getContents(), $body);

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

        // Solo lo que la pagina muestra: el código no llega a la plantilla.
        return $this->twig->render('sharedlink', [
            'name' => $sharedLink->name,
            'contents' => $sharedLink->contents,
            'qr' => $sharedLink->qr && strlen($sharedLink->contents) <= self::MAX_QR_BYTES,
        ]);
    }

    private function findLink(string $slug): ?SharedLink
    {
        SharedLink::deleteExpired();

        /** @var SharedLink|null */
        return SharedLink::query()
            ->where('slug', $slug)
            ->where('exp', '>', Carbon::now()->format('Y-m-d H:i:s'))
            ->first();
    }
}
