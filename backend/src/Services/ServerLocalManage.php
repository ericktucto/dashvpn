<?php

namespace App\Services;

use App\Builders\ServerConfig;
use App\Domain\Wireguard\Ip;
use App\Domain\Wireguard\Server;
use App\Domain\Wireguard\WireguardException;
use App\Helper;
use DI\Attribute\Inject;
use Exception;
use Noodlehaus\Config;
use Override;
use Psr\Container\ContainerInterface;

final class ServerLocalManage implements ServerManageInterface
{
    protected string $prefix;

    public function __construct(
        protected ContainerInterface $container,
    ) {
        $this->prefix = $this->getConfigData('data.config_dir');
    }

    protected function getConfigData(string $key): string
    {
        $value = $this->container->get('config')->get($key);

        if (!is_string($value)) {
            throw new Exception("Config key '{$key}' must be a string");
        }

        return $value;
    }

    #[Override]
    public function createServer(
        Ip $ip,
        int $listenPort,
        Ip $address,
        Ip $dns,
        array $postUp,
        array $postDown,
        string $interface,
    ): Server {
        $server = new Server(
            $address->getValue(),
            $ip->getValue(),
            $listenPort,
            $dns->getValue(),
            $postUp,
            $postDown,
            $interface,
        );

        $keys = $this->generateKeys();

        $server->setKeys(
            $keys['publicKey'],
            $keys['privateKey'],
            $keys['presharedKey'],
        );

        $this->reloadFileConfig($server, []);

        return $server;
    }

    #[Override]
    public function generateKeys(): array
    {
        foreach (['pub', 'key', 'psk'] as $extension) {
            $output = [];
            exec("openssl rand -base64 32 > {$this->prefix}/wg0.{$extension}", $output, $code);
            if ($code !== 0) {
                throw new WireguardException("No se pudo generar {$this->prefix}/wg0.{$extension}");
            }
        }

        return $this->getServerKeys();
    }

    #[Override]
    public function getServerKeys(): array
    {
        return [
            'publicKey' => $this->readKey('pub'),
            'privateKey' => $this->readKey('key'),
            'presharedKey' => $this->readKey('psk'),
        ];
    }

    #[Override]
    /**
     * @param \App\Domain\Wireguard\Peer[] $peers
     */
    public function reloadFileConfig(Server $server, array $peers): void
    {
        $builder = new ServerConfig($server, $peers);

        Helper::writeFile("{$this->prefix}/wg0.conf", join('', $builder->generate()));
    }

    private function readKey(string $extension): string
    {
        $key = trim((string) @file_get_contents("{$this->prefix}/wg0.{$extension}"));
        if ($key === '') {
            throw new WireguardException("No se puede leer {$this->prefix}/wg0.{$extension}");
        }

        return $key;
    }
}
