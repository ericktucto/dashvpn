<?php

namespace App\Services;

use App\Domain\Wireguard\Peer;
use App\Domain\Wireguard\Server;

interface PeerManageInterface
{
    public function removeFileOfPeer(Peer $peer): void;

    /**
     * @return array{
     *  publicKey: string,
     *  privateKey: string,
     *  presharedKey: string
     * }
     */
    public function generateKeysPeers(): array;

    /**
     * @return list<Peer>
     */
    public function getPeers(): array;

    /**
     * @param array<string, string> $staged provisional => definitivo
     */
    public function stagePeerFiles(Peer $peer, Server $server, array &$staged): void;
}
