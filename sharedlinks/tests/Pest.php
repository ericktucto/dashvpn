<?php

use Illuminate\Database\ConnectionResolverInterface;
use Touch\Http\Request;
use Touch\Testing\TestCase;
use Touch\Testing\TestResponse;

use function Touch\Testing\Pest\app;
use function Touch\Testing\Pest\send;

// Las aplicaciones de config.testing.yml y la variable con la ruta de cada llave.
const APPS = ['dashvpn' => 'TEST_KEY_DASHVPN', 'prueba' => 'TEST_KEY_PRUEBA'];

pest()->extend(TestCase::class)
    ->beforeEach(function () {
        // Las llaves publicas tienen que estar antes de crear la aplicación, que lee la configuración.
        $this->publicKeys = [];
        foreach (APPS as $name => $variable) {
            $file = tempnam(sys_get_temp_dir(), 'sharedlinks');
            file_put_contents($file, openssl_pkey_get_details(privateKey($name))['key']);
            putenv("{$variable}={$file}");
            $this->publicKeys[] = $file;
        }

        // La base de datos esta en memoria: cada prueba empieza con las tablas vacías.
        $db = database();
        foreach (glob(__DIR__ . '/../databases/migrations/*.sql') as $sql) {
            $db->unprepared(file_get_contents($sql));
        }
    })
    ->afterEach(function () {
        array_map(unlink(...), $this->publicKeys);
        array_map(putenv(...), array_values(APPS));
        Carbon\Carbon::setTestNow();
    })
    ->in('Feature');

function database()
{
    return app()->getContainer()->get(ConnectionResolverInterface::class)->connection();
}

// Se generan una sola vez para todas las pruebas y las privadas nunca se guardan en un archivo.
function privateKey(string $app): OpenSSLAsymmetricKey
{
    static $keys = [];

    return $keys[$app] ??= openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
}

// Las cabeceras con las que una aplicación firma un cuerpo.
function signedHeaders(string $body, string $app = 'dashvpn', ?int $timestamp = null): array
{
    $timestamp ??= Carbon\Carbon::now()->getTimestamp();
    openssl_sign($timestamp . "\n" . $body, $signature, privateKey($app), OPENSSL_ALGO_SHA256);

    return [
        'Content-Type' => 'application/json',
        'X-App' => $app,
        'X-Timestamp' => (string) $timestamp,
        'X-Signature' => base64_encode($signature),
    ];
}

// Envía el cuerpo tal cual a la API.
function upload(string $body, array $headers, string $path = '/api/links'): TestResponse
{
    return send(new Request('POST', $path, $headers, $body));
}

// Pregunta si un link se abrió, como lo hace una aplicación.
function status(mixed $slug, string $app = 'dashvpn'): TestResponse
{
    $body = json_encode(['slug' => $slug]);

    return upload($body, signedHeaders($body, $app), '/api/links/status');
}

// Anula un link, como lo hace una aplicación.
function revoke(mixed $slug, string $app = 'dashvpn', array $data = ['revoke' => true]): TestResponse
{
    $body = json_encode(['slug' => $slug] + $data);

    return upload($body, signedHeaders($body, $app), '/api/links/revoke');
}

// Crea un link como lo hace una aplicación: firma los datos y los envía. Con `id` no hay
// dos cuerpos iguales, que en el mismo segundo tendrían la misma firma.
function share(array $data = [], string $app = 'dashvpn'): TestResponse
{
    $body = json_encode($data + ['name' => 'laptop.conf', 'contents' => 'secreto', 'id' => bin2hex(random_bytes(8))]);

    return upload($body, signedHeaders($body, $app));
}
