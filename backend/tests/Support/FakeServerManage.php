<?php

namespace App\Tests\Support;

use App\Builders\ServerConfig;
use App\Domain\Wireguard\Ip;
use App\Domain\Wireguard\Server;
use App\Services\ServerManageInterface;
use Override;

/** WireGuard de mentira: guarda en memoria lo que se le manda aplicar. */
final class FakeServerManage implements ServerManageInterface
{
    public const array KEYS = [
        'publicKey' => 'SERVERpublicSERVERpublicSERVERpublicSERVER0=',
        'privateKey' => 'SERVERprivateSERVERprivateSERVERprivateSER0=',
        'presharedKey' => 'SERVERpresharedSERVERpresharedSERVERpresh0=',
    ];

    /** La ultima configuración aplicada. */
    public string $applied = '';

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
        $server->setKeys($keys['publicKey'], $keys['privateKey'], $keys['presharedKey']);
        $this->reloadFileConfig($server, []);

        return $server;
    }

    #[Override]
    public function generateKeys(): array|false
    {
        return self::KEYS;
    }

    #[Override]
    public function getServerKeys(): array|false
    {
        return self::KEYS;
    }

    #[Override]
    public function reloadFileConfig(Server $server, array $peers): void
    {
        $this->applied = implode('', (new ServerConfig($server, $peers))->generate());
    }
}
