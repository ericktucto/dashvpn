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
        // El `.conf` primero: es el que hace que el peer aparezca.
        foreach (['conf', 'pub', 'key'] as $extension) {
            $path = "{$this->prefix}/peers/{$peer->getSlug()}.{$extension}";
            if (!@unlink($path) && file_exists($path)) {
                throw new WireguardException("No se puede borrar {$path}");
            }
        }
    }

    /**
     * @return array{
     *  publicKey: string,
     *  privateKey: string,
     *  presharedKey: string
     * }
     */
    public function generateKeysPeers(): array
    {
        $privateKey = $this->wg('genkey');

        return [
            "publicKey" => $this->wg('pubkey', $privateKey),
            "privateKey" => $privateKey,
            "presharedKey" => $this->readFile("{$this->prefix}/wg0.psk"),
        ];
    }

    /** La entrada va por una tuberia: la llave privada no sale en la lista de procesos. */
    private function wg(string $command, #[\SensitiveParameter] string $input = ''): string
    {
        $process = @proc_open(['wg', $command], [['pipe', 'r'], ['pipe', 'w']], $pipes);
        if ($process === false) {
            throw new WireguardException("No se puede ejecutar wg {$command}");
        }
        fwrite($pipes[0], $input);
        fclose($pipes[0]);
        $output = (string) stream_get_contents($pipes[1]);
        fclose($pipes[1]);

        $code = proc_close($process);
        if ($code !== 0 || trim($output) === '') {
            throw new WireguardException("wg {$command} terminó con código {$code}");
        }

        return $output;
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

    /**
     * Escribe los archivos de un peer con nombres provisionales, que `getPeers` no
     * ve, y los añade a `$staged` para ponerles el definitivo cuando toque.
     *
     * @param array<string, string> $staged provisional => definitivo
     */
    public function stagePeerFiles(Peer $peer, Server $server, array &$staged): void
    {
        $builder = new PeerConfig($server, $peer);
        $files = [
            'pub' => "{$peer->getPublicKey()}\n",
            'key' => "{$peer->getPrivateKey()}\n",
            'conf' => join('', $builder->generate()),
        ];
        foreach ($files as $extension => $content) {
            $temporary = "{$this->prefix}/peers/.tmp-" . bin2hex(random_bytes(8));
            $staged[$temporary] = "{$this->prefix}/peers/{$peer->getSlug()}.{$extension}";
            Helper::writeFile($temporary, $content);
        }
    }

    protected function generatePeersDirectory(): void
    {
        @mkdir("{$this->prefix}/peers");
    }
}
