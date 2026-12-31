<?php

namespace App\Tests\Unit;

use App\Services\ServerLocalManage;
use App\Tests\Support\BackendTestCase;
use App\Tests\Support\FakeServerManage;
use PHPUnit\Framework\Attributes\TestWith;

class FailureTest extends BackendTestCase
{
    private const string MESSAGE = 'No se pudo aplicar el cambio en WireGuard. Revisa el registro del servidor.';

    protected function setUp(): void
    {
        parent::setUp();
        $this->saveServer();
        $this->createPeer('uno');
    }

    #[TestWith(['POST', '/peers', ['name' => 'dos', 'allowedIps' => []]])]
    #[TestWith(['PUT', '/peers/uno', ['name' => 'uno', 'address' => '10.20.0.9', 'allowedIps' => []]])]
    #[TestWith(['PUT', '/peers/uno', ['name' => 'dos', 'address' => '10.20.0.2', 'allowedIps' => []]])]
    #[TestWith(['DELETE', '/peers/uno'])]
    public function test_a_failed_reload_changes_nothing(string $method, string $path, ?array $body = null): void
    {
        $before = $this->files();
        $this->wireguard->failReload = true;

        [$status, $response] = $this->app->request($method, $path, $body);

        $this->assertSame(500, $status);
        $this->assertSame(self::MESSAGE, $response['message']);
        $this->assertSame($before, $this->files());
        $this->assertStringContainsString('reload falla a proposito', (string) file_get_contents($this->log));
    }

    #[TestWith(['fail-get-keys'])]
    #[TestWith(['fail-reload'])]
    #[TestWith(['empty-key'])]
    #[TestWith(['missing-key'])]
    #[TestWith(['fail-genkey'])]
    #[TestWith(['fail-pubkey'])]
    #[TestWith(['read-only'])]
    public function test_wg_manager_failures_reach_the_panel_without_keys(string $failure): void
    {
        $this->useWgManager();
        $before = $this->files();
        $secrets = [...array_values(FakeServerManage::KEYS), trim($before['/peers/uno.key'])];
        match ($failure) {
            'empty-key' => $this->writeKeys(['privateKey' => ''] + FakeServerManage::KEYS),
            'missing-key' => $this->writeKeys(['publicKey' => FakeServerManage::KEYS['publicKey']]),
            'fail-genkey' => $this->script('wg', 'exit 1'),
            'fail-pubkey' => $this->script('wg', '[ "$1" = genkey ] && { echo clave=; exit 0; }; exit 1'),
            'read-only' => chmod("{$this->data}/peers", 0500),
            default => touch("{$this->root}/{$failure}"),
        };
        if ($failure === 'read-only' && is_writable("{$this->data}/peers")) {
            $this->markTestSkipped('root escribe en cualquier carpeta');
        }

        [$status, $response] = $this->app->request('POST', '/peers', ['name' => 'dos', 'allowedIps' => []]);

        $this->assertSame(500, $status);
        $this->assertSame(self::MESSAGE, $response['message']);
        $this->assertSame($before, $this->files());
        $log = (string) file_get_contents($this->log);
        $this->assertStringContainsString('wireguard: ', $log);
        foreach ($secrets as $secret) {
            $this->assertStringNotContainsString($secret, $log . json_encode($response));
        }
    }

    #[TestWith(['fail-generate-keys'])]
    #[TestWith(['fail-get-keys'])]
    public function test_a_failed_command_counts_even_if_the_keys_can_be_read(string $failure): void
    {
        $this->useWgManager();
        $this->ok('DELETE', '/peers/uno');
        $this->app->database->connection()->table('server')->delete();
        touch("{$this->root}/{$failure}");
        // `get-keys` falla despues de imprimirlas.
        $this->script('wg-manager', "[ \"\$1\" != get-keys ] || cat '{$this->root}/keys'\n"
            . "[ ! -e '{$this->root}/fail-'\"\$1\" ] || exit 1\n"
            . "[ \"\$1\" != get-keys ] || exit 0\n"
            . "[ \"\$1\" != reload ] || rm \"\$2/wg0.conf\"");

        [$status] = $this->app->request('POST', '/server', self::SERVER);

        $this->assertSame(500, $status);
        $this->assertSame(0, $this->app->database->connection()->table('server')->count());
    }

    public function test_a_config_that_cannot_be_written_is_a_failure(): void
    {
        foreach (['pub' => 'publicKey', 'key' => 'privateKey'] as $extension => $name) {
            file_put_contents("{$this->data}/wg0.{$extension}", FakeServerManage::KEYS[$name]);
        }
        $this->app->manager = new ServerLocalManage($this->app->container());
        mkdir("{$this->data}/wg0.conf");

        [$status] = $this->app->request('POST', '/peers', ['name' => 'dos', 'allowedIps' => []]);

        $this->assertSame(500, $status);
        $this->assertSame(['uno' => '10.20.0.2'], $this->peers());
    }

    public function test_wg_manager_applies_changes(): void
    {
        $this->useWgManager();

        $this->assertSame('10.20.0.3', $this->createPeer('dos')['address']);
        $this->assertArrayNotHasKey('/wg0.conf', $this->files());
    }

    /** `ServerWGManage` de verdad, con un `sudo` y un `wg-manager` de mentira. */
    private function useWgManager(): void
    {
        $this->script('sudo', 'exec "$@"');
        $this->app->script = $this->script('wg-manager', str_replace(
            ['@ROOT@', '@KEY@'],
            [$this->root, FakeServerManage::KEYS['privateKey']],
            <<<'SH'
                [ ! -e "@ROOT@/fail-$1" ] || {
                    # Solo `reload` devuelve su salida al backend: ahi van las llaves.
                    [ "$1" = reload ] || exit 1
                    echo "Key is not the correct length or format: \`@KEY@'" >&2
                    echo "PrivateKey = @KEY@" >&2
                    exit 1
                }
                case "$1" in
                    get-keys) cat "@ROOT@/keys" ;;
                    reload) rm "$2/wg0.conf"; echo reloaded=true ;;
                esac
                SH,
        ));
        $this->app->manager = null;
        $this->writeKeys(FakeServerManage::KEYS);
    }

    private function writeKeys(array $keys): void
    {
        $lines = '';
        foreach ($keys as $name => $value) {
            $lines .= "{$name}={$value}\n";
        }
        file_put_contents("{$this->root}/keys", $lines);
    }
}
