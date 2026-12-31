<?php

namespace App\Tests\Support;

use App\Api\WireguardRoutes;
use App\Definitions\ServerDefinition;
use App\Models\Server;
use App\Services\ServerManageInterface;
use DI\ContainerBuilder;
use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\ConnectionResolverInterface;
use League\Route\Router;
use Touch\Http\Request;
use Touch\Http\TouchStrategy;

use function DI\factory;

/** Las rutas de WireGuard sobre una carpeta y una base de datos de pruebas. */
final class TestApp
{
    public readonly ConnectionResolverInterface $database;

    public function __construct(
        public readonly string $dataDir,
        string $databasePath,
        public ServerManageInterface $manager,
    ) {
        $capsule = new Manager();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => $databasePath]);
        $this->database = $capsule->getDatabaseManager();
    }

    /**
     * Cada petición tiene su contenedor, como en PHP-FPM.
     *
     * @return array{int, array<string, mixed>}
     */
    public function request(string $method, string $path, ?array $body = null): array
    {
        $config = new class ($this->dataDir) {
            public function __construct(private readonly string $dataDir)
            {
            }

            public function get(string $key): mixed
            {
                return match ($key) {
                    'data.config_dir' => $this->dataDir,
                    default => null,
                };
            }
        };
        $builder = new ContainerBuilder();
        $builder->addDefinitions([
            'config' => $config,
            ConnectionResolverInterface::class => $this->database,
            ServerManageInterface::class => $this->manager,
            Server::class => factory([ServerDefinition::class, 'create']),
        ]);

        $strategy = new TouchStrategy(new HttpFactory());
        $strategy->setContainer($builder->build());
        $router = new Router();
        $router->setStrategy($strategy);
        $router->group('/api/wireguard', new WireguardRoutes());

        $response = $router->dispatch(new Request(
            $method,
            "http://localhost/api/wireguard{$path}",
            [],
            $body === null ? null : json_encode($body, JSON_THROW_ON_ERROR),
        ));

        return [$response->getStatusCode(), (array) json_decode((string) $response->getBody(), true)];
    }
}
