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

final class ServerWGManage implements ServerManageInterface
{
    protected string $prefix;
    protected string $script;

    public function __construct(
        protected ContainerInterface $container,
    ) {
        $this->prefix = $this->getConfigData('data.config_dir');
        $this->script = $this->getConfigData('data.script');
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
        $this->run('generate-keys');

        return $this->getServerKeys();
    }

    #[Override]
    public function getServerKeys(): array
    {
        $keys = [];
        foreach ($this->run('get-keys') as $line) {
            [$key, $value] = explode('=', $line, 2) + [1 => ''];
            $keys[$key] = trim($value);
        }

        $publicKey = $keys['publicKey'] ?? '';
        $privateKey = $keys['privateKey'] ?? '';
        $presharedKey = $keys['presharedKey'] ?? '';
        if ($publicKey === '' || $privateKey === '' || $presharedKey === '') {
            throw new WireguardException('wg-manager get-keys no devolvió las tres llaves');
        }

        return [
            'publicKey' => $publicKey,
            'privateKey' => $privateKey,
            'presharedKey' => $presharedKey,
        ];
    }

    #[Override]
    /**
     * @param \App\Domain\Wireguard\Peer[] $peers
     */
    public function reloadFileConfig(Server $server, array $peers): void
    {
        $builder = new ServerConfig($server, $peers);
        $path = "{$this->prefix}/wg0.conf";

        try {
            Helper::writeFile($path, join('', $builder->generate()));

            $output = [];
            exec("sudo {$this->script} reload '{$this->prefix}' 2>&1", $output, $code);
            /** @var list<string> $output */
            if ($code !== 0) {
                // `wg` repite entre comillas lo que no entiende, que puede ser una llave.
                $cause = preg_replace(
                    ['/`.*\'/', '/[A-Za-z0-9+\/]{43}=/'],
                    ['`…\'', '…'],
                    $output,
                ) ?? [];
                throw new WireguardException(
                    "wg-manager reload terminó con código {$code}: " . join(' | ', $cause),
                );
            }
        } catch (WireguardException $e) {
            // Lleva la llave privada.
            @unlink($path);
            throw $e;
        }
    }

    /**
     * La salida de estos comandos lleva llaves: nunca va al registro.
     *
     * @return list<string>
     */
    private function run(string $command): array
    {
        $output = [];
        exec("sudo {$this->script} {$command} '{$this->prefix}'", $output, $code);
        /** @var list<string> $output */
        if ($code !== 0) {
            throw new WireguardException("wg-manager {$command} terminó con código {$code}");
        }

        return $output;
    }
}
