<?php

namespace App\Builders;

use Exception;
use Psr\Container\ContainerInterface;

final class Signature
{
    protected string $privateKey;
    protected string $app;

    public function __construct(
        protected ContainerInterface $container,
    ) {
        $path = $this->container->get('config')->get('private_key');
        $content = file_get_contents($path);
        if ($content === false) {
            throw new Exception('Private key not found');
        }

        $this->privateKey = $content;
        // El nombre con el que esta dada de alta en sharedlinks.
        $this->app = (string) ($this->container->get('config')->get('shared_app') ?: 'dashvpn');
    }

    /**
     * Cabeceras que identifican la petición ante sharedlinks. La firma cubre la
     * fecha y el cuerpo, asi que hay que enviar exactamente ese mismo texto.
     *
     * @return array<string, string>
     */
    public function headers(string $body): array
    {
        $timestamp = (string) time();
        if (!openssl_sign($timestamp . "\n" . $body, $signature, $this->privateKey, OPENSSL_ALGO_SHA256)) {
            throw new Exception('Invalid private key');
        }

        return [
            'X-App' => $this->app,
            'X-Timestamp' => $timestamp,
            'X-Signature' => base64_encode($signature),
        ];
    }
}
