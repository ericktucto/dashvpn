<?php

use Carbon\Carbon;

use function Touch\Testing\Pest\app;

function body(): string
{
    return json_encode(['name' => 'laptop.conf', 'contents' => 'secreto']);
}

beforeEach(fn() => Carbon::setTestNow('2026-01-01 12:00:00'));

afterEach(function () {
    // Ninguna petición rechazada deja un link.
    if ($this->rejects ?? true) {
        expect(database()->table('sharedlinks')->count())->toBe(0);
    }
});

function assertRejected(string $body, array $headers): void
{
    upload($body, $headers)->assertUnauthorized()->assertExactJson(['message' => 'Unauthorized']);
}

it('rechaza si falta una cabecera', function (string $header) {
    $headers = signedHeaders(body());
    unset($headers[$header]);

    assertRejected(body(), $headers);
})->with(['X-App', 'X-Timestamp', 'X-Signature']);

it('rechaza una aplicación que no esta dada de alta', function (string $app) {
    assertRejected(body(), ['X-App' => $app] + signedHeaders(body()));
})->with(['otra', 'dashvpn.pem', 'dashvpn.x', 'apps.dashvpn', 'DashVPN']);

it('rechaza la llave de otra aplicación', function () {
    assertRejected(body(), ['X-App' => 'dashvpn'] + signedHeaders(body(), 'prueba'));
});

it('rechaza un cuerpo modificado', function () {
    assertRejected(str_replace('secreto', 'Secreto', body()), signedHeaders(body()));
});

it('rechaza una fecha modificada', function () {
    $headers = signedHeaders(body());
    $headers['X-Timestamp'] = (string) ($headers['X-Timestamp'] + 1);

    assertRejected(body(), $headers);
});

it('rechaza una fecha que no son solo dígitos', function (string $prefix) {
    $headers = signedHeaders(body());
    $headers['X-Timestamp'] = $prefix . $headers['X-Timestamp'];

    assertRejected(body(), $headers);
})->with(['-', '+', '0x']);

it('rechaza una firma que no es base64', function () {
    $headers = signedHeaders(body());
    $headers['X-Signature'] = '***' . $headers['X-Signature'];

    assertRejected(body(), $headers);
});

it('rechaza una fecha con más de 5 minutos de diferencia', function (int $drift) {
    assertRejected(body(), signedHeaders(body(), timestamp: Carbon::now()->getTimestamp() + $drift));
})->with([-301, 301]);

it('acepta una fecha con 5 minutos de diferencia', function (int $drift) {
    $this->rejects = false;

    upload(body(), signedHeaders(body(), timestamp: Carbon::now()->getTimestamp() + $drift))->assertCreated();
})->with([-300, 300]);

it('lee una ruta relativa desde la carpeta de la configuración', function () {
    $this->rejects = false;
    // La carpeta de la configuración pasa a ser otra, distinta del directorio de trabajo.
    $file = $this->publicKeys[0];
    app()->getContainer()->set('path', dirname($file));
    app()->getContainer()->get('config')->set('apps.dashvpn', './' . basename($file));

    upload(body(), signedHeaders(body()))->assertCreated();
});

it('responde 500 si no puede leer la llave', function (string $path) {
    // La causa va al log: se desvia para que no ensucie la salida.
    $log = ini_set('error_log', '/dev/null');
    app()->getContainer()->get('config')->set('apps.dashvpn', $path);

    upload(body(), signedHeaders(body()))->assertStatus(500);

    ini_set('error_log', (string) $log);
})->with(['no-existe.pem', 'composer.json']);
