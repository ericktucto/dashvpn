<?php

namespace App\Api\Controllers;

use App\Builders\PeerConfig;
use App\Builders\Signature;
use App\Services\WireguardWrapper;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Touch\Http\Request;
use Touch\Http\Response;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\GuzzleException;


final class SharedLinkController
{
    protected string $shared_api = '';
    /**
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function __construct(
        protected ContainerInterface $container,
        protected WireguardWrapper $wrapper,
        protected Signature $signature
    ) {
        $this->shared_api = $this->container->get('config')->get('shared_api');
    }

    /*
     * @param array{slug: string} $args
     */
    public function index(
        Request $_request,
        array $args,
    ): ResponseInterface {
        $slug = $args['slug'];

        $server = $this->wrapper->getServer();
        if ($server === null) {
            return Response::json([
                'message' => 'Server not found',
            ], 500);
        }

        $peers = $this->wrapper->getPeers();
        if ($peers === false) {
            return Response::json([
                'message' => 'Error getting peers',
            ], 500);
        }

        $target = null;
        foreach ($peers as $peer) {
            if ($peer->getSlug() === $slug) {
                $target = $peer;
                break;
            }
        }

        if ($target === null) {
            return Response::json([
                'message' => 'Peer not found',
            ], 422);
        }

        $builder = new PeerConfig($server, $target);

        // sharedlinks acepta hasta 100 letras en el nombre del archivo.
        $body = json_encode([
            'name' => substr($slug, 0, 95) . '.conf',
            'contents' => join("", $builder->generate()),
            'qr' => true,
        ], JSON_THROW_ON_ERROR);

        $client = new Client();

        try {
            $response = $client->request('POST', "{$this->shared_api}/api/links", [
                'headers' => ['Content-Type' => 'application/json'] + $this->signature->headers($body),
                // El texto firmado tal cual: con `json` se volveria a generar.
                'body' => $body,
                'timeout' => 10,
                'allow_redirects' => false,
            ]);
        } catch (GuzzleException $e) {
            // Se llego al tope de links de esta aplicación: no es un fallo de sharedlinks.
            if ($e instanceof ClientException && $e->getResponse()->getStatusCode() === 429) {
                return $this->sharedError(
                    $e->getMessage(),
                    'Se crearon demasiados links. Espera un minuto y vuelve a intentarlo.',
                    429,
                );
            }

            return $this->sharedError($e->getMessage());
        }

        $data = json_decode($response->getBody()->getContents(), true);
        $link = is_array($data) ? ($data['data'] ?? null) : null;

        if (
            $response->getStatusCode() !== 201
            || !is_array($link)
            || !is_string($link['slug'] ?? null)
            || preg_match('/^[0-9a-f]{32}\z/', $link['slug']) !== 1
            || !is_string($link['otp'] ?? null)
        ) {
            return $this->sharedError("unexpected response with status {$response->getStatusCode()}");
        }

        return Response::json([
            "data" => [
                "url" => "{$this->shared_api}/{$link['slug']}",
                "otp" => $link['otp'],
            ],
        ]);
    }

    private function sharedError(
        string $cause,
        string $message = 'No se pudo crear el link. Revisa que sharedlinks este funcionando.',
        int $status = 502,
    ): ResponseInterface {
        error_log("sharedlinks: {$cause}");

        return Response::json(['message' => $message], $status);
    }
}
