<?php

namespace App\Tests\Unit;

use App\Tests\Support\BackendTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

class PeerTest extends BackendTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->saveServer();
    }

    public function test_rename_as_another_peer_keeps_both(): void
    {
        $this->createPeer('uno');
        $this->createPeer('dos');
        $before = $this->files();

        [$status, $response] = $this->updatePeer('dos', 'Uno', '10.20.0.3');

        $this->assertSame(422, $status);
        $this->assertSame('Peer name already exists', $response['message']);
        $this->assertSame($before, $this->files());
    }

    #[TestWith(['???'])]
    #[TestWith([''])]
    #[TestWith(["casa\nPostUp = reboot"])]
    #[TestWith(["casa\rsala"])]
    #[TestWith(["casa\u{2028}sala"])]
    #[TestWith(["casa\0"])]
    public function test_rejects_names_that_cannot_be_used(string $name): void
    {
        $this->createPeer('uno');
        $before = $this->files();

        [$created] = $this->app->request('POST', '/peers', ['name' => $name, 'allowedIps' => []]);
        [$updated] = $this->updatePeer('uno', $name, '10.20.0.2');

        $this->assertSame([422, 422], [$created, $updated]);
        $this->assertSame($before, $this->files());
    }

    public function test_can_change_only_the_case_of_a_name(): void
    {
        $this->createPeer('uno');

        [$status] = $this->updatePeer('uno', 'UNO', '10.20.0.2');

        $this->assertSame(200, $status);
        $this->assertSame(['UNO' => '10.20.0.2'], $this->peers());
    }

    public function test_keeps_the_whole_name_after_the_first_hash(): void
    {
        $this->createPeer('casa # sala');

        $this->assertSame(['casa # sala' => '10.20.0.2'], $this->peers());
        $this->ok('DELETE', '/peers/casa-sala');
        $this->assertSame([], $this->peers());
    }

    public static function invalidAddresses(): array
    {
        return [
            'la del servidor' => ['10.20.0.1'],
            'la de otro peer' => ['10.20.0.3'],
            'la de red' => ['10.20.0.0'],
            'la de difusion' => ['10.20.0.255'],
            'otra red' => ['192.168.5.9'],
            'IPv6' => ['fd00::1'],
            'no es una IP' => ['10.20.0'],
        ];
    }

    #[DataProvider('invalidAddresses')]
    public function test_rejects_addresses_a_peer_cannot_use(string $address): void
    {
        $this->createPeer('uno');
        $this->createPeer('dos');
        $before = $this->files();

        [$status] = $this->updatePeer('uno', 'uno', $address);

        $this->assertSame(422, $status);
        $this->assertSame($before, $this->files());
        $this->assertSame('10.20.0.4', $this->createPeer('tres')['address']);
    }

    public function test_gives_the_first_free_address_of_the_server_network(): void
    {
        $this->legacyPeer('fuera', '192.168.5.9');
        $this->legacyPeer('servidor', '10.20.0.1');
        $this->legacyPeer('lejos', '10.20.0.3');

        $this->assertSame('10.20.0.2', $this->ok('GET', '/peers/next-address')['address']);
        $this->assertSame('10.20.0.2', $this->createPeer('uno')['address']);
        $this->assertSame('10.20.0.4', $this->createPeer('dos')['address']);
    }

    public function test_no_peer_takes_the_server_address_wherever_it_is(): void
    {
        $this->saveServer(['address' => '10.20.0.3']);
        $this->createPeer('uno');

        [$status] = $this->updatePeer('uno', 'uno', '10.20.0.3');

        $this->assertSame(422, $status);
        $this->assertSame('10.20.0.4', $this->createPeer('dos')['address']);
    }

    public function test_says_when_the_network_is_full(): void
    {
        for ($number = 2; $number <= 254; $number++) {
            $this->legacyPeer("peer{$number}", "10.20.0.{$number}");
        }

        [$created, $response] = $this->app->request('POST', '/peers', ['name' => 'uno', 'allowedIps' => []]);
        [$next] = $this->app->request('GET', '/peers/next-address');

        $this->assertSame([422, 422], [$created, $next]);
        $this->assertSame('No quedan IP libres en la red del servidor', $response['message']);
    }

    public function test_existing_wrong_addresses_can_be_listed_fixed_and_deleted(): void
    {
        $this->legacyPeer('uno', '10.20.0.1');
        $this->legacyPeer('dos', '10.20.0.2');
        $this->legacyPeer('tres', '10.20.0.2');
        $this->legacyPeer('cuatro', 'fd00::1');

        $this->assertCount(4, $this->peers());
        $this->saveServer();
        $this->ok('DELETE', '/peers/cuatro');
        [$status] = $this->updatePeer('tres', 'tres', '10.20.0.9');

        $this->assertSame(200, $status);
    }

    public function test_an_unreadable_peers_folder_is_not_an_empty_list(): void
    {
        $this->createPeer('uno');
        $config = $this->wireguard->applied;
        chmod("{$this->data}/peers", 0000);
        if (is_readable("{$this->data}/peers")) {
            $this->markTestSkipped('root lee cualquier carpeta');
        }

        [$list] = $this->app->request('GET', '/peers');
        [$create] = $this->app->request('POST', '/peers', ['name' => 'dos', 'allowedIps' => []]);
        [$delete] = $this->app->request('DELETE', '/peers/uno');

        $this->assertSame([500, 500, 500], [$list, $create, $delete]);
        $this->assertSame($config, $this->wireguard->applied);
    }

    public function test_two_peers_created_at_once_get_different_addresses(): void
    {
        $processes = [];
        $pipes = [];
        putenv('FAKE_WG_DELAY=0.5');
        foreach (['uno', 'dos'] as $key => $name) {
            $processes[$key] = proc_open(
                [PHP_BINARY, dirname(__DIR__) . '/Support/create-peer.php', $this->data, "{$this->root}/app.db", $name],
                [1 => ['pipe', 'w'], 2 => ['file', $this->log, 'a']],
                $pipes[$key],
            );
        }
        putenv('FAKE_WG_DELAY');

        $addresses = [];
        foreach ($processes as $key => $process) {
            $addresses[] = stream_get_contents($pipes[$key][1]);
            proc_close($process);
        }
        sort($addresses);

        $this->assertSame(['10.20.0.2', '10.20.0.3'], $addresses);
    }

    public function test_server_address_must_be_ipv4_and_valid(): void
    {
        [$ipv6] = $this->app->request('POST', '/server', ['address' => 'fd00::1'] + self::SERVER);
        [$invalid, $response] = $this->app->request('POST', '/server', ['dns' => 'nada'] + self::SERVER);

        $this->assertSame([422, 422], [$ipv6, $invalid]);
        $this->assertSame('Invalid IP', $response['message']);
    }
}
