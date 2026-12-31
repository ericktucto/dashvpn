<?php

namespace App\Tests\Support;

use App\Api\WireguardRoutes;
use App\Definitions\ServerDefinition;
use App\Models\Server;
use App\Services\ServerManageInterface;
use App\Services\ServerWGManage;
use DI\ContainerBuilder;
use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Database\Capsule\Manager;
use Illuminate\Database\ConnectionResolverInterface;
use League\Route\Router;
use Psr\Container\ContainerInterface;
use Touch\Http\Request;
use Touch\Http\TouchStrategy;

use function DI\factory;

/** Las rutas de WireGuard sobre una carpeta y una base de datos de pruebas. */
final class TestApp
{
    public readonly ConnectionResolverInterface $database;

    /** La ruta de `wg-manager`, para probar `ServerWGManage`. */
    public string $script = '';

    public function __construct(
        public readonly string $dataDir,
        string $databasePath,
        public ?ServerManageInterface $manager = null,
    ) {
        $capsule = new Manager();
        $capsule->addConnection(['driver' => 'sqlite', 'database' => $databasePath]);
        $this->database = $capsule->getDatabaseManager();
    }

    /** Las definiciones de la aplicación, con esta carpeta y esta base de datos. */
    public function container(): ContainerInterface
    {
        $config = new class (['data.config_dir' => $this->dataDir, 'data.script' => $this->script]) {
            public function __construct(private readonly array $values)
            {
            }

            public function get(string $key): mixed
            {
                return $this->values[$key] ?? null;
            }
        };
        $builder = new ContainerBuilder();
        $builder->addDefinitions([
            'config' => $config,
            ConnectionResolverInterface::class => $this->database,
            ServerManageInterface::class => $this->manager ?? factory(
                fn(ContainerInterface $container) => new ServerWGManage($container),
            ),
            Server::class => factory([ServerDefinition::class, 'create']),
        ]);

        return $builder->build();
    }

    /**
     * Cada petición tiene su contenedor, como en PHP-FPM.
     *
     * @return array{int, array<string, mixed>}
     */
    public function request(string $method, string $path, ?array $body = null): array
    {
        $strategy = new TouchStrategy(new HttpFactory());
        $strategy->setContainer($this->container());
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
