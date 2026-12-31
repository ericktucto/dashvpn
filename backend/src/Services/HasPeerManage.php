<?php

namespace App\Services;

use App\Builders\PeerConfig;
use App\Domain\Wireguard\Peer;
use App\Domain\Wireguard\Server;
use App\Domain\Wireguard\WireguardException;
use App\Helper;
use App\Adapters\Wireguard\FileToPeer;

trait HasPeerManage
{
    protected string $prefix;

    public function removeFileOfPeer(Peer $peer): void
    {
        unlink("{$this->prefix}/peers/{$peer->getSlug()}.conf");
        unlink("{$this->prefix}/peers/{$peer->getSlug()}.pub");
        unlink("{$this->prefix}/peers/{$peer->getSlug()}.key");
    }

    /**
     * @return array{
     *  publicKey: string,
     *  privateKey: string,
     *  presharedKey: string
     * }|false
     */
    public function generateKeysPeers(string $target): array|false
    {
        // public and private keys
        $target = "{$this->prefix}/peers/{$target}";
        Helper::outputFirstLine("wg genkey | tee {$target}.key | wg pubkey > {$target}.pub");

        $pub = file_get_contents("{$target}.pub");
        if ($pub === false) {
            return false;
        }

        $key = file_get_contents("{$target}.key");
        if ($key === false) {
            return false;
        }

        $psk = file_get_contents("{$this->prefix}/wg0.psk");
        if ($psk === false) {
            return false;
        }

        return [
            "publicKey" => $pub,
            "privateKey" => $key,
            "presharedKey" => $psk,
        ];
    }

    /**
     * Una lista vacia es que no hay peers. Si no se pueden leer, hay excepción:
     * con una lista vacia se escribiria un `wg0.conf` sin ellos.
     *
     * @return list<Peer>
     */
    public function getPeers(): array
    {
        $directory = "{$this->prefix}/peers";
        if (!file_exists($directory) && is_readable($this->prefix) && is_executable($this->prefix)) {
            return [];
        }

        $files = is_dir($directory) ? @scandir($directory) : false;
        if ($files === false) {
            throw new WireguardException("No se puede leer la carpeta {$directory}");
        }
        $files = array_filter(
            $files,
            fn(string $file) => !str_starts_with($file, '.') && str_ends_with($file, '.conf'),
        );
        if (!$files) {
            return [];
        }

        $psk = $this->readFile("{$this->prefix}/wg0.psk");

        $peers = [];

        $adapter = new FileToPeer();
        foreach ($files as $file) {
            $path = "{$directory}/" . substr($file, 0, -strlen('.conf'));

            $keys = [
                'publicKey' => $this->readFile("{$path}.pub"),
                'privateKey' => $this->readFile("{$path}.key"),
                'presharedKey' => $psk,
            ];

            $peers[] = $adapter->parse($keys, explode("\n", $this->readFile("{$path}.conf")));
        }

        return $peers;
    }

    protected function readFile(string $path): string
    {
        $content = @file_get_contents($path);
        if ($content === false) {
            throw new WireguardException("No se puede leer {$path}");
        }
        return $content;
    }

    public function setPeerFile(Peer $peer, Server $server): void
    {
        $builder = new PeerConfig($server, $peer);
        $lines = $builder->generate();
        file_put_contents("{$this->prefix}/peers/{$peer->getSlug()}.conf", $lines);
    }

    protected function generatePeersDirectory(): void
    {
        @mkdir("{$this->prefix}/peers");
    }
}
