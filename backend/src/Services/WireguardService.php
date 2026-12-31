<?php

namespace App\Services;

use App\Domain\Wireguard\DataException;
use App\Domain\Wireguard\Ip;
use App\Domain\Wireguard\Peer;
use App\Domain\Wireguard\Server;
use App\Models\Server as AppServer;
use Illuminate\Database\ConnectionResolverInterface;

final class WireguardService
{
    /**
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function __construct(
        protected WireguardWrapper $wrapper,
        ConnectionResolverInterface $resolver,
    ) {
        AppServer::setConnectionResolver($resolver);
    }

    public function server(): ?Server
    {
        return $this->wrapper->getServer();
    }

    /**
     * @return Peer[]
     */
    public function peers(): array
    {
        return $this->wrapper->getPeers();
    }

    /**
     * @param list<string> $postUp
     * @param list<string> $postDown
     */
    public function createServer(
        Ip $ip,
        int $listenPort,
        Ip $address,
        Ip $dns,
        array $postUp,
        array $postDown,
        string $interface,
    ): Server {
        if (filter_var($address->getValue(), FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new DataException('La IP de la interfaz tiene que ser IPv4');
        }

        return $this->wrapper->locked(function () use (
            $ip,
            $listenPort,
            $address,
            $dns,
            $postUp,
            $postDown,
            $interface,
        ): Server {
            /** @var AppServer */
            $server = AppServer::query()->firstOrNew();
            $previousAddress = $server->exists ? $server->address : null;
            $server->ip = $ip->getValue();
            $server->listenPort = $listenPort;
            $server->address = $address->getValue();
            $server->dns = $dns->getValue();
            $server->interface = $interface;
            $server->postUp = join('; ', $postUp);
            $server->postDown = join('; ', $postDown);

            // Si WireGuard falla, la fila vuelve a como estaba.
            return $server->getConnection()->transaction(function () use ($server, $previousAddress): Server {
                $server->save();

                return $this->wrapper->createServer($server, $previousAddress);
            });
        });
    }

    /**
     * @param list<string> $allowedIps
     */
    public function createPeer(
        string $name,
        array $allowedIps = [],
    ): Peer {
        return $this->wrapper->createPeer(
            $name,
            $allowedIps,
        );
    }

    /**
     * @param list<string> $allowedIps
     */
    public function updatePeer(
        string $searchBySlug,
        string $name,
        Ip $address,
        array $allowedIps = [],
    ): Peer {
        return $this->wrapper->updatePeer($searchBySlug, $name, $address, $allowedIps);
    }
}
