<?php

namespace App\Tests\Support;

use App\Services\ServerManageInterface;
use PHPUnit\Framework\TestCase;

/**
 * Carpeta temporal, base de datos propia y un `wg` de mentira en el `PATH`: no
 * hace falta tener WireGuard ni `sudo`.
 */
abstract class BackendTestCase extends TestCase
{
    protected const array SERVER = [
        'ip' => '203.0.113.10',
        'listen_port' => 51820,
        'address' => '10.20.0.1',
        'dns' => '1.1.1.1',
        'post_up' => ['true'],
        'post_down' => ['true'],
        'interface' => 'eth0',
    ];

    protected string $root;
    protected string $data;
    protected string $log;
    protected FakeServerManage $wireguard;
    protected TestApp $app;
    private string $path;
    private string $errorLog;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/dashvpn-test-' . bin2hex(random_bytes(6));
        $this->data = "{$this->root}/data";
        $this->log = "{$this->root}/error.log";
        mkdir("{$this->root}/bin", 0700, true);
        mkdir($this->data);
        touch($this->log);
        file_put_contents("{$this->data}/wg0.psk", FakeServerManage::KEYS['presharedKey']);

        // FAKE_WG_DELAY alarga `genkey` para que dos altas a la vez se pisen sin el bloqueo.
        $this->script('wg', <<<'SH'
            case "$1" in
                genkey) sleep "${FAKE_WG_DELAY:-0}"; head -c 32 /dev/urandom | base64 ;;
                pubkey) printf '%s=\n' "$(sha256sum | head -c 43)" ;;
                *) exit 1 ;;
            esac
            SH);
        $this->path = (string) getenv('PATH');
        putenv("PATH={$this->root}/bin:{$this->path}");
        $this->errorLog = (string) ini_set('error_log', $this->log);

        $this->wireguard = new FakeServerManage();
        $this->app = $this->app($this->wireguard);
        $database = $this->app->database->connection();
        foreach (glob(dirname(__DIR__, 2) . '/databases/migrations/*.sql') as $migration) {
            $database->getPdo()->exec((string) file_get_contents($migration));
        }
    }

    protected function tearDown(): void
    {
        putenv("PATH={$this->path}");
        ini_set('error_log', $this->errorLog);
        exec('chmod -R u+rwx ' . escapeshellarg($this->root));
        exec('rm -rf ' . escapeshellarg($this->root));
    }

    protected function app(ServerManageInterface $manager): TestApp
    {
        $database = "{$this->root}/app.db";
        if (!file_exists($database)) {
            touch($database);
        }
        return new TestApp($this->data, $database, $manager);
    }

    protected function script(string $name, string $body): string
    {
        $path = "{$this->root}/bin/{$name}";
        file_put_contents($path, "#!/bin/sh\n{$body}\n");
        chmod($path, 0700);
        return $path;
    }

    /**
     * @return array<string, mixed>
     */
    protected function saveServer(array $changes = []): array
    {
        return $this->ok('POST', '/server', $changes + self::SERVER);
    }

    /**
     * @return array<string, mixed>
     */
    protected function createPeer(string $name): array
    {
        return $this->ok('POST', '/peers', ['name' => $name, 'allowedIps' => ['0.0.0.0/0']]);
    }

    /**
     * @return array{int, array<string, mixed>}
     */
    protected function updatePeer(string $slug, string $name, string $address): array
    {
        return $this->app->request('PUT', "/peers/{$slug}", [
            'name' => $name,
            'address' => $address,
            'allowedIps' => ['0.0.0.0/0'],
        ]);
    }

    /**
     * @return array<string, mixed> la parte `data` de una respuesta correcta
     */
    protected function ok(string $method, string $path, ?array $body = null): array
    {
        [$status, $response] = $this->app->request($method, $path, $body);
        $this->assertSame(200, $status, json_encode($response));
        return $response['data'] ?? $response;
    }

    /**
     * @return array<string, string> nombre => IP de los peers del panel
     */
    protected function peers(): array
    {
        return array_column($this->ok('GET', '/peers'), 'address', 'name');
    }

    /**
     * @return array<string, string> ruta => contenido de la carpeta de datos
     */
    protected function files(): array
    {
        $files = [];
        foreach (['', '/peers'] as $directory) {
            foreach ((array) scandir($this->data . $directory) as $file) {
                $path = "{$this->data}{$directory}/{$file}";
                if (is_file($path) && $file !== '.lock') {
                    $files["{$directory}/{$file}"] = (string) file_get_contents($path);
                }
            }
        }
        return $files;
    }

    /** Un peer como los que pudo dejar la versión anterior. */
    protected function legacyPeer(string $slug, string $address): void
    {
        @mkdir("{$this->data}/peers");
        file_put_contents("{$this->data}/peers/{$slug}.pub", "{$slug}-public=");
        file_put_contents("{$this->data}/peers/{$slug}.key", "{$slug}-private=");
        file_put_contents(
            "{$this->data}/peers/{$slug}.conf",
            "# {$slug}\n[Interface]\nAddress = {$address}/32\n[Peer]\nAllowedIPs = 0.0.0.0/0\n",
        );
    }
}
