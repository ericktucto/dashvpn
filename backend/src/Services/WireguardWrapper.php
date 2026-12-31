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

    /**
     * Guardar el servidor conserva las llaves y los peers, con los datos nuevos.
     *
     * @param string|null $previousAddress la IP que tenia, o null si es nuevo
     */
    public function createServer(AppServer $row, ?string $previousAddress): Server
    {
        $server = new Server(
            $row->address,
            $row->ip,
            $row->listenPort,
            $row->dns,
            $row->getPostUpArray(),
            $row->getPostDownArray(),
            $row->interface,
        );

        $peers = $this->getPeers();
        if ($previousAddress !== null) {
            $peers = $this->movePeers($peers, $previousAddress, $server);
        }

        $keys = $this->keysToSave($previousAddress === null, $peers);
        $server->setKeys($keys['publicKey'], $keys['privateKey'], $keys['presharedKey']);

        $this->apply($server, $peers, $peers);

        return $server;
    }

    /**
     * Las llaves solo se generan si no hay ninguna que conservar: con peers, unas
     * nuevas los dejarian sin conexión.
     *
     * @param list<Peer> $peers
     * @return array{
     *  publicKey: string,
     *  privateKey: string,
     *  presharedKey: string
     * }
     */
    protected function keysToSave(bool $isNew, array $peers): array
    {
        if ($isNew && !$peers) {
            return $this->manager->generateKeys();
        }

        try {
            return $this->manager->getServerKeys();
        } catch (WireguardException $e) {
            if ($peers) {
                throw $e;
            }
            // Un primer intento que quedo a medias.
            return $this->manager->generateKeys();
        }
    }

    /**
     * Si cambia la red, cada peer conserva su último número.
     *
     * @param list<Peer> $peers
     * @return list<Peer>
     */
    protected function movePeers(array $peers, string $previousAddress, Server $server): array
    {
        if ($previousAddress === $server->getAddress()) {
            return $peers;
        }
        $previousNet = (new Server($previousAddress, ''))->getNet();
        $sameNetwork = $previousNet === $server->getNet();

        $moved = [];
        $taken = [];
        foreach ($peers as $peer) {
            $address = $peer->getAddress();
            if (!$sameNetwork && filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $address = $server->hostAddress((int) substr((string) strrchr($address, '.'), 1));
            }
            if ($address === $server->getAddress()) {
                throw new DataException(
                    "El peer {$peer->getName()} quedaria con la IP del servidor. Cambia antes la suya.",
                );
            }
            // Solo pasa con IP que ya estaban mal, de otra red.
            if (($taken[$address] ?? $peer->getAddress()) !== $peer->getAddress()) {
                throw new DataException("Dos peers quedarian con la IP {$address}. Cambia antes la de uno.");
            }
            $taken[$address] = $peer->getAddress();
            $moved[] = $peer->withAddress($address)->withNetwork($previousNet, $server->getNet());
        }

        return $moved;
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

            $peer = new Peer(
                $name,
                $address->getValue(),
                $allowedIps,
                $target->getPublicKey(),
                $target->getPrivateKey(),
                $target->getPresharedKey(),
            );

            $peers[$currentKey] = $peer;
            $this->apply($server, array_values($peers), [$peer]);

            if ($target->getSlug() !== $newSlug) {
                $this->removeFileOfPeer($target);
            }

            return $peer;
        });
    }

    public function deletePeer(string $slug): void
    {
        $this->locked(function () use ($slug): void {
            $server = $this->requireServer();

            $target = null;
            $others = [];
            foreach ($this->getPeers() as $peer) {
                if ($peer->getSlug() === $slug) {
                    $target = $peer;
                } else {
                    $others[] = $peer;
                }
            }
            if (!$target) {
                return;
            }

            $this->manager->reloadFileConfig($server, $others);
            $this->removeFileOfPeer($target);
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

            $keys = $this->generateKeysPeers();

            $peer = new Peer(
                $name,
                $address,
                $allowedIps,
                $keys['publicKey'],
                $keys['privateKey'],
                $keys['presharedKey'],
            );

            $this->apply($server, [...$peers, $peer], [$peer]);

            return $peer;
        });
    }

    public function nextAllowAddress(): Ip
    {
        return new Ip($this->freeAddress($this->requireServer(), $this->getPeers()));
    }

    /**
     * Primero WireGuard y despues los archivos: si no acepta el cambio, los de
     * los peers siguen como estaban.
     *
     * @param list<Peer> $peers los que quedan en `wg0.conf`
     * @param list<Peer> $changed los que hay que volver a escribir
     */
    protected function apply(Server $server, array $peers, array $changed): void
    {
        $staged = [];
        try {
            foreach ($changed as $peer) {
                $this->stagePeerFiles($peer, $server, $staged);
            }

            $this->manager->reloadFileConfig($server, $peers);

            foreach ($staged as $temporary => $path) {
                if (!@rename($temporary, $path)) {
                    throw new WireguardException("No se puede escribir {$path}");
                }
            }
        } finally {
            foreach (array_keys($staged) as $temporary) {
                if (file_exists($temporary)) {
                    @unlink($temporary);
                }
            }
        }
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
