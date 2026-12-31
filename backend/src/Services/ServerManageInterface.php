<?php

namespace App\Services;

use App\Domain\Wireguard\Server;

interface ServerManageInterface
{
    /**
     * Aplica la configuración. Si falla, lo anterior sigue como estaba.
     *
     * @param \App\Domain\Wireguard\Peer[] $peers
     * @throws \App\Domain\Wireguard\WireguardException
     */
    public function reloadFileConfig(Server $server, array $peers): void;

    /**
     * @return array{
     *  publicKey: string,
     *  privateKey: string,
     *  presharedKey: string
     * }
     * @throws \App\Domain\Wireguard\WireguardException
     */
    public function generateKeys(): array;

    /**
     * @return array{
     *  publicKey: string,
     *  privateKey: string,
     *  presharedKey: string
     * }
     * @throws \App\Domain\Wireguard\WireguardException si falta alguna
     */
    public function getServerKeys(): array;
}
