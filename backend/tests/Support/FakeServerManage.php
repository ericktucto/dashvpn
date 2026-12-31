<?php

namespace App\Tests\Support;

use App\Builders\ServerConfig;
use App\Domain\Wireguard\Server;
use App\Domain\Wireguard\WireguardException;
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

    public bool $failReload = false;

    /** No se pueden leer las llaves hasta que se generen otra vez. */
    public bool $failKeys = false;

    /** Las siguientes que se generen son distintas. */
    public bool $newKeys = false;

    public int $generated = 0;

    /** La ultima configuración aplicada. */
    public string $applied = '';

    #[Override]
    public function generateKeys(): array
    {
        $this->generated++;
        $this->failKeys = false;

        return $this->newKeys ? array_map('strrev', self::KEYS) : self::KEYS;
    }

    #[Override]
    public function getServerKeys(): array
    {
        if ($this->failKeys) {
            throw new WireguardException('no se pueden leer las llaves');
        }
        return self::KEYS;
    }

    #[Override]
    public function reloadFileConfig(Server $server, array $peers): void
    {
        if ($this->failReload) {
            throw new WireguardException('reload falla a proposito');
        }
        $this->applied = implode('', (new ServerConfig($server, $peers))->generate());
    }
}
