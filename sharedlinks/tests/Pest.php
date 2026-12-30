<?php

use Illuminate\Database\ConnectionResolverInterface;
use Touch\Testing\TestCase;
use Touch\Testing\TestResponse;

use function Touch\Testing\Pest\app;
use function Touch\Testing\Pest\postJson;

pest()->extend(TestCase::class)
    ->beforeEach(function () {
        // La llave publica tiene que estar antes de crear la aplicación, que lee la configuración.
        $this->publicKey = tempnam(sys_get_temp_dir(), 'sharedlinks');
        file_put_contents($this->publicKey, openssl_pkey_get_details(privateKey())['key']);
        putenv("TEST_KEY_PUBLIC={$this->publicKey}");

        // La base de datos esta en memoria: cada prueba empieza con las tablas vacías.
        $db = app()->getContainer()->get(ConnectionResolverInterface::class)->connection();
        foreach (glob(__DIR__ . '/../databases/migrations/*.sql') as $sql) {
            $db->unprepared(file_get_contents($sql));
        }
    })
    ->afterEach(function () {
        unlink($this->publicKey);
        putenv('TEST_KEY_PUBLIC');
        Carbon\Carbon::setTestNow();
    })
    ->in('Feature');

// Se genera una sola vez para todas las pruebas y nunca se guarda en un archivo.
function privateKey(): OpenSSLAsymmetricKey
{
    static $key = null;

    return $key ??= openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
}

// Firma los datos como lo hace el backend y los envía a la API.
function share(array $data): TestResponse
{
    openssl_sign(json_encode($data), $signature, privateKey(), OPENSSL_ALGO_SHA256);

    return postJson('/api/peer/link', $data, ['X-Signature' => base64_encode($signature)]);
}
