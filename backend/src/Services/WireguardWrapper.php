<?php

namespace App\Services;

use App\Adapters\Wireguard\FileToPeer;
use App\Builders\PeerConfig;
use App\Builders\ServerConfig;
use App\Domain\Wireguard\DataException;
use App\Domain\Wireguard\Ip;
use App\Domain\Wireguard\Peer;
use App\Domain\Wireguard\Server;
use App\Domain\Wireguard\WireguardException;
use App\Helper;
use App\Models\Server as AppServer;
use Closure;
use DI\Attribute\Inject;
use Exception;
use Illuminate\Support\Str;
use Noodlehaus\Config;
use Psr\Container\ContainerInterface;

/**
 * @todo No es final por que se esta usando en los tests
 */
class WireguardWrapper implements PeerManageInterface
{
    use HasPeerManage;

    protected string $prefix;

    /**
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function __construct(
        protected ContainerInterface $container,
        protected ServerManageInterface $manager,
    ) {
        $prefix = $container->get('config')->get('data.config_dir');
        if (!is_string($prefix)) {
            throw new Exception('Cant get config dir');
        }
        $this->prefix = $prefix;
    }

    public function getServer(): ?Server
    {
        /** @var ?AppServer $server */
        $server = $this->container->get(AppServer::class);
        if ($server === null) {
            return null;
        }
        $keys = $this->manager->getServerKeys();
        if ($keys === false) {
            throw new Exception('No keys');
        }
        $server = new Server(
            $server->address,
            $server->ip,
            $server->listenPort,
            $server->dns,
            $server->getPostUpArray(),
            $server->getPostDownArray(),
            $server->interface,
        );
        $server->setKeys(
            $keys['publicKey'],
            $keys['privateKey'],
            $keys['presharedKey'],
        );
        return $server;
    }

    public function createServer(AppServer $server): Server
    {
        array_map(fn(Peer $peer) => $this->removeFileOfPeer($peer), $this->getPeers());
        return $this->manager->createServer(
            new Ip($server->ip),
            $server->listenPort,
            new Ip($server->address),
            new Ip($server->dns),
            $server->getPostUpArray(),
            $server->getPostDownArray(),
            $server->interface,
        );
    }

    public function getConfigPeer(string $slug): string|false
    {
        return file_get_contents("{$this->prefix}/peers/{$slug}.conf");
    }

    /**
     * Hace los cambios de uno en uno: dos a la vez podrian dar la misma IP.
     *
     * @template T
     * @param Closure(): T $change
     * @return T
     */
    public function locked(Closure $change): mixed
    {
        $lock = @fopen("{$this->prefix}/.lock", 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new WireguardException("No se puede bloquear {$this->prefix}/.lock");
        }

        try {
            return $change();
        } finally {
            fclose($lock);
        }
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
        return $this->locked(function () use ($searchBySlug, $name, $address, $allowedIps): Peer {
            $newSlug = Str::slug($name);
            $server = $this->requireServer();

            $peers = $this->getPeers();
            $target = null;
            $currentKey = 0;
            foreach ($peers as $key => $peer) {
                if ($peer->getSlug() === $searchBySlug) {
                    $target = $peer;
                    $currentKey = $key;
                } elseif ($peer->getAddress() === $address->getValue()) {
                    throw new DataException('Ip already used');
                }
            }
            if (!$target) {
                throw new DataException('Peer not found');
            }
            $this->checkName($name, $peers, $searchBySlug);
            if (!$server->acceptsPeerAddress($address->getValue())) {
                throw new DataException(
                    'La IP tiene que ser de la red del servidor, de .2 a .254 y distinta de la suya',
                );
            }

            if ($target->getSlug() !== $newSlug) {
                file_put_contents("{$this->prefix}/peers/{$newSlug}.pub", $target->getPublicKey());
                file_put_contents("{$this->prefix}/peers/{$newSlug}.key", $target->getPrivateKey());
                $this->removeFileOfPeer($target);
            }

            $peer = new Peer(
                $name,
                $address->getValue(),
                $allowedIps,
                $target->getPublicKey(),
                $target->getPrivateKey(),
                $target->getPresharedKey(),
            );

            $this->setPeerFile($peer, $server);

            $peers[$currentKey] = $peer;
            $this->manager->reloadFileConfig($server, $peers);

            return $peer;
        });
    }

    public function deletePeer(string $slug): void
    {
        $this->locked(function () use ($slug): void {
            $server = $this->requireServer();

            $target = null;
            foreach ($this->getPeers() as $peer) {
                if ($peer->getSlug() === $slug) {
                    $target = $peer;
                    break;
                }
            }
            if (!$target) {
                return;
            }
            $this->removeFileOfPeer($target);

            $this->manager->reloadFileConfig($server, $this->getPeers());
        });
    }

    /**
     * @param list<string> $allowedIps
     */
    public function createPeer(
        string $name,
        array $allowedIps = [],
    ): Peer {
        return $this->locked(function () use ($name, $allowedIps): Peer {
            $server = $this->requireServer();
            $this->generatePeersDirectory();

            $peers = $this->getPeers();
            $this->checkName($name, $peers);
            $address = $this->freeAddress($server, $peers);

            $keys = $this->generateKeysPeers(Str::slug($name));
            if ($keys === false) {
                throw new WireguardException('No se pudieron generar las llaves del peer');
            }

            $peer = new Peer(
                $name,
                $address,
                $allowedIps,
                $keys['publicKey'],
                $keys['privateKey'],
                $keys['presharedKey'],
            );

            $this->setPeerFile($peer, $server);
            $this->manager->reloadFileConfig($server, $this->getPeers());

            return $peer;
        });
    }

    public function nextAllowAddress(): Ip
    {
        return new Ip($this->freeAddress($this->requireServer(), $this->getPeers()));
    }

    protected function requireServer(): Server
    {
        return $this->getServer() ?? throw new DataException('Server not found');
    }

    /**
     * @param list<Peer> $peers
     */
    protected function freeAddress(Server $server, array $peers): string
    {
        $used = array_map(fn(Peer $peer) => $peer->getAddress(), $peers);
        for ($number = 2; $number <= 254; $number++) {
            $address = $server->hostAddress($number);
            if ($server->acceptsPeerAddress($address) && !in_array($address, $used, true)) {
                return $address;
            }
        }
        throw new DataException('No quedan IP libres en la red del servidor');
    }

    /**
     * @param list<Peer> $peers
     * @param string|null $ownSlug el del peer que se edita
     */
    protected function checkName(string $name, array $peers, ?string $ownSlug = null): void
    {
        // Acaban en `wg0.conf`, donde un salto de linea abre otra linea de configuración.
        if (preg_match('/[\p{Cc}\x{2028}\x{2029}]/u', $name) !== 0) {
            throw new DataException('El nombre no puede tener saltos de linea ni caracteres de control');
        }
        $slug = Str::slug($name);
        if ($slug === '') {
            throw new DataException('El nombre necesita al menos una letra o un número');
        }
        foreach ($peers as $peer) {
            if ($peer->getSlug() === $slug && $slug !== $ownSlug) {
                throw new DataException('Peer name already exists');
            }
        }
    }
}
