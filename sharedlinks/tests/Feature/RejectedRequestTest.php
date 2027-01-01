<?php

// Peticiones a la API que no deben crear ni mostrar nada, aunque lleven una firma válida.

use Carbon\Carbon;
use Touch\Http\Request;
use Touch\Testing\TestResponse;

use function Touch\Testing\Pest\send;

// Envía un formulario como llega de PHP: los campos ya leídos y, con multipart, el cuerpo vacío.
function uploadForm(string $type, string $body, array $fields, string $path = '/api/links'): TestResponse
{
    return send(
        (new Request('POST', $path, ['Content-Type' => $type] + signedHeaders($body), $body))
            ->withParsedBody($fields),
    );
}

function countLinks(): int
{
    return database()->table('sharedlinks')->count();
}

it('no crea un link con datos que la firma no cubre', function () {
    // La firma es de un cuerpo vacío, no de estos campos.
    uploadForm('multipart/form-data; boundary=x', '', ['name' => 'laptop.conf', 'contents' => 'de otro'])
        ->assertStatus(415);

    expect(countLinks())->toBe(0);
});

it('no consulta ni anula un link con datos que la firma no cubre', function (string $path) {
    $slug = share()->assertCreated()->json('data.slug');

    uploadForm('multipart/form-data; boundary=x', '', ['slug' => $slug, 'revoke' => true], $path)->assertStatus(415);

    status($slug)->assertOk();
    expect(database()->table('sharedlinks')->value('contents'))->toBe('secreto');
})->with(['/api/links/status', '/api/links/revoke']);

it('no crea un link con un contenido que no es UTF-8', function () {
    // La página no puede mostrarlo: quien abre el link no recibe nada.
    uploadForm(
        'application/x-www-form-urlencoded',
        'name=laptop.conf&contents=clave%E9',
        ['name' => 'laptop.conf', 'contents' => "clave\xE9"],
    )->assertStatus(415);

    expect(countLinks())->toBe(0);
});

it('solo acepta JSON', function (string $type, int $status) {
    $body = json_encode(['name' => 'laptop.conf', 'contents' => 'secreto']);

    upload($body, ['Content-Type' => $type] + signedHeaders($body))->assertStatus($status);
})->with([
    ['application/json; charset=utf-8', 201],
    ['Application/JSON', 201],
    ['', 415],
    ['text/plain', 415],
    ['multipart/form-data; x=application/json', 415],
]);

it('no crea otro link si se repite la misma petición', function () {
    $body = json_encode(['name' => 'laptop.conf', 'contents' => 'secreto']);
    $headers = signedHeaders($body);

    upload($body, $headers)->assertCreated();
    for ($i = 0; $i < 101; $i++) {
        upload($body, $headers)->assertStatus(409);
    }

    expect(countLinks())->toBe(1);
    // Repetirla tampoco gasta el tope de la aplicación.
    share()->assertCreated()->assertHeader('X-RateLimit-Remaining', '98');
});

it('recuerda una firma mientras su hora valga', function () {
    Carbon::setTestNow('2026-01-01 12:00:00');
    $body = json_encode(['name' => 'laptop.conf', 'contents' => 'secreto']);
    // La aplicación lleva la hora 5 minutos adelantada: su firma vale 10.
    $headers = signedHeaders($body, timestamp: Carbon::now()->getTimestamp() + 300);
    upload($body, $headers)->assertCreated();

    Carbon::setTestNow('2026-01-01 12:10:00');
    upload($body, $headers)->assertStatus(409);

    Carbon::setTestNow('2026-01-01 12:10:01');
    upload($body, $headers)->assertUnauthorized();

    // La siguiente petición borra las que ya no valen.
    share()->assertCreated();
    expect(database()->table('signatures')->count())->toBe(1);
});

it('rechaza una opción vacía', function (string $option) {
    share([$option => ''])->assertInvalid([$option]);

    expect(countLinks())->toBe(0);
})->with(['qr', 'once']);

it('rechaza un cuerpo de más de 1 MB', function () {
    $body = json_encode(['name' => 'laptop.conf', 'contents' => 'secreto']);
    $largest = str_pad($body, 1024 * 1024);

    upload($largest . ' ', signedHeaders($largest . ' '))->assertStatus(413);
    expect(countLinks())->toBe(0);

    upload($largest, signedHeaders($largest))->assertCreated();
});
