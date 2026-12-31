<?php

namespace App\Tests\Unit;

use App\Tests\Support\BackendTestCase;
use App\Tests\Support\FakeServerManage;
use PHPUnit\Framework\Attributes\TestWith;

class ServerTest extends BackendTestCase
{
    public function test_saving_again_keeps_peers_and_keys(): void
    {
        $key = $this->saveServer()['public_key'];
        $this->createPeer('uno');
        $this->createPeer('dos');
        $keys = $this->keyFiles();
        $this->wireguard->newKeys = true;

        $server = $this->saveServer(['dns' => '9.9.9.9', 'ip' => '203.0.113.20', 'listen_port' => 4000]);

        $this->assertSame($key, $server['public_key']);
        $this->assertSame(['dos' => '10.20.0.3', 'uno' => '10.20.0.2'], $this->peers());
        $this->assertSame($keys, $this->keyFiles());
        foreach (['uno', 'dos'] as $peer) {
            $config = $this->files()["/peers/{$peer}.conf"];
            $this->assertStringContainsString("DNS = 9.9.9.9\n", $config);
            $this->assertStringContainsString("Endpoint = 203.0.113.20:4000\n", $config);
            $this->assertStringContainsString("AllowedIPs = 0.0.0.0/0\n", $config);
        }
        $this->assertSame(2, substr_count($this->wireguard->applied, '[Peer]'));
    }

    public function test_a_new_network_keeps_the_last_number(): void
    {
        $this->saveServer();
        $this->createPeer('uno');
        $this->createPeer('dos');
        $this->updatePeer('dos', 'dos', '10.20.0.40');

        $this->saveServer(['address' => '10.30.0.1']);

        $this->assertSame(['dos' => '10.30.0.40', 'uno' => '10.30.0.2'], $this->peers());
        $this->assertStringContainsString('Address = 10.30.0.40/32', $this->files()['/peers/dos.conf']);
        $this->assertStringContainsString('AllowedIPs = 10.30.0.40/32', $this->wireguard->applied);
        $this->assertStringNotContainsString('10.20.0.', $this->wireguard->applied);
    }

    public function test_a_new_network_changes_the_routes_to_the_vpn(): void
    {
        $this->saveServer();
        $this->createPeer('uno');
        $this->ok('PUT', '/peers/uno', [
            'name' => 'uno',
            'address' => '10.20.0.2',
            'allowedIps' => ['10.20.0.0/24', '10.20.0.1/32', '10.20.0.1', '10.20.0.0/16', '110.20.0.0/24', '::/0'],
        ]);

        $this->saveServer(['address' => '10.30.0.1']);

        $this->assertSame(
            ['10.30.0.0/24', '10.30.0.1/32', '10.30.0.1', '10.20.0.0/16', '110.20.0.0/24', '::/0'],
            $this->ok('GET', '/peers')[0]['allowed_ips'],
        );
    }

    #[TestWith(['10.30.0.2'])]
    #[TestWith(['10.20.0.2'])]
    public function test_a_server_address_used_by_a_peer_changes_nothing(string $address): void
    {
        $this->saveServer();
        $this->createPeer('uno');
        $files = $this->files();
        $row = $this->row();

        [$status] = $this->app->request('POST', '/server', ['address' => $address] + self::SERVER);

        $this->assertSame(422, $status);
        $this->assertSame($files, $this->files());
        $this->assertEquals($row, $this->row());
    }

    public function test_old_duplicates_do_not_block_saving_the_same_network(): void
    {
        $this->saveServer();
        $this->legacyPeer('uno', '10.20.0.1');
        $this->legacyPeer('dos', '10.20.0.2');
        $this->legacyPeer('tres', '10.20.0.2');
        $this->legacyPeer('cuatro', 'fd00::1');

        $this->saveServer(['dns' => '9.9.9.9']);

        $this->assertCount(4, $this->peers());
    }

    public function test_a_new_network_does_not_repeat_addresses(): void
    {
        $this->saveServer();
        $this->legacyPeer('uno', '10.20.0.5');
        $this->legacyPeer('dos', '192.168.5.5');
        $files = $this->files();

        [$status] = $this->app->request('POST', '/server', ['address' => '10.30.0.1'] + self::SERVER);

        $this->assertSame(422, $status);
        $this->assertSame($files, $this->files());
    }

    public function test_a_failed_reload_keeps_the_row_and_the_peers(): void
    {
        $this->saveServer();
        $this->createPeer('uno');
        $files = $this->files();
        $row = $this->row();
        $this->wireguard->failReload = true;

        [$status] = $this->app->request(
            'POST',
            '/server',
            ['address' => '10.30.0.1', 'dns' => '9.9.9.9'] + self::SERVER,
        );

        $this->assertSame(500, $status);
        $this->assertSame($files, $this->files());
        $this->assertEquals($row, $this->row());
    }

    public function test_a_failed_first_save_leaves_no_server(): void
    {
        $this->wireguard->failReload = true;

        [$status] = $this->app->request('POST', '/server', self::SERVER);

        $this->assertSame(500, $status);
        $this->assertNull($this->row());
    }

    public function test_never_creates_new_keys_when_there_are_peers(): void
    {
        $this->saveServer();
        $this->createPeer('uno');
        $files = $this->files();
        $this->wireguard->failKeys = true;
        $this->wireguard->newKeys = true;

        [$status] = $this->app->request('POST', '/server', self::SERVER);

        $this->assertSame(500, $status);
        $this->assertSame(1, $this->wireguard->generated);
        $this->assertSame($files, $this->files());
    }

    public function test_creates_keys_again_after_a_half_done_first_save(): void
    {
        $this->saveServer();
        $this->wireguard->failKeys = true;

        $this->saveServer();

        $this->assertSame(2, $this->wireguard->generated);
    }

    private function row(): ?object
    {
        return $this->app->database->connection()->table('server')->first();
    }

    /**
     * @return array<string, string>
     */
    private function keyFiles(): array
    {
        return array_filter(
            $this->files(),
            fn(string $path) => str_ends_with($path, '.key') || str_ends_with($path, '.pub'),
            ARRAY_FILTER_USE_KEY,
        );
    }
}
