<?php

use Carbon\Carbon;
use Touch\Http\Request;
use Touch\Testing\TestResponse;

use function Touch\Testing\Pest\get;
use function Touch\Testing\Pest\post;
use function Touch\Testing\Pest\send;

const HTML = ['Accept' => 'text/html'];

// Los datos que la pagina del link deja para su script.
function shownData(string $html): array
{
    preg_match('#<script type="application/json" id="sharedlink">(.*)</script>#', $html, $matches);

    return json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
}

// Crea un link, lo abre con su código y devuelve el HTML de la pagina.
function openShared(array $data): string
{
    $link = share($data)->assertCreated()->json('data');

    return post("/{$link['slug']}", ['otp' => $link['otp']])->assertOk()->body();
}

function wrongOtp(string $otp): string
{
    return $otp === '000000' ? '111111' : '000000';
}

// Envía un código desde la IP indicada: con post() todas las peticiones salen de 127.0.0.1.
function tryOtp(string $slug, string $otp, string $ip): TestResponse
{
    return send(new Request('POST', "/{$slug}", HTML, "otp={$otp}", serverParams: ['REMOTE_ADDR' => $ip]));
}

it('responde con el slug, el código y el vencimiento', function () {
    Carbon::setTestNow('2026-01-01 12:00:00');
    $link = share()->assertCreated()->json('data');

    expect($link['slug'])->toMatch('/^[0-9a-f]{32}$/')
        ->and($link['otp'])->toMatch('/^[0-9]{6}$/')
        ->and($link['exp'])->toBe('2026-01-01T12:15:00+00:00');
});

it('entrega el contenido con el código correcto', function () {
    $link = share()->assertCreated()->json('data');

    expect(get("/{$link['slug']}")->assertOk()->body())->toContain('Introduce el código');

    $html = post("/{$link['slug']}", ['otp' => $link['otp']])->assertOk()->body();
    expect(shownData($html))->toBe(['name' => 'laptop.conf', 'contents' => 'secreto', 'qr' => false]);
});

it('no escribe el código en la pagina', function () {
    $link = share()->json('data');

    expect(post("/{$link['slug']}", ['otp' => $link['otp']])->body())->not->toContain($link['otp']);
});

it('rechaza un código incorrecto', function () {
    $link = share()->json('data');

    expect(post("/{$link['slug']}", ['otp' => wrongOtp($link['otp'])])->assertUnprocessable()->body())
        ->toContain('Código inválido')
        ->not->toContain('secreto');
});

it('rechaza un código que no es un texto', function () {
    $link = share()->json('data');

    expect(post("/{$link['slug']}", ['otp' => [$link['otp']]])->assertUnprocessable()->body())
        ->toContain('Código inválido')
        ->not->toContain('secreto');
});

it('pide el código si no se envía', function () {
    $link = share()->json('data');

    expect(post("/{$link['slug']}")->assertUnprocessable()->body())
        ->toContain('Debes enviar un código')
        ->not->toContain('secreto');
});

it('vence a los 15 minutos', function () {
    Carbon::setTestNow('2026-01-01 12:00:00');
    $link = share()->json('data');

    Carbon::setTestNow('2026-01-01 12:14:59');
    expect(get("/{$link['slug']}")->body())->toContain('Introduce el código');

    Carbon::setTestNow('2026-01-01 12:15:01');
    expect(get("/{$link['slug']}")->body())->toContain('Expirado');
});

it('dice que expiro si vence con el formulario abierto', function () {
    Carbon::setTestNow('2026-01-01 12:00:00');
    $link = share()->json('data');

    Carbon::setTestNow('2026-01-01 12:15:01');
    expect(post("/{$link['slug']}", ['otp' => $link['otp']])->assertOk()->body())
        ->toContain('Expirado')
        ->not->toContain('secreto');
});

it('bloquea el intento 11 desde la misma IP', function () {
    $link = share()->json('data');

    for ($i = 0; $i < 10; $i++) {
        post("/{$link['slug']}", ['otp' => 'xxxxxx'])->assertUnprocessable();
    }

    $response = post("/{$link['slug']}", ['otp' => $link['otp']], HTML)
        ->assertTooManyRequests()
        ->assertHeader('Retry-After');
    expect($response->body())->toContain('Demasiados intentos')->not->toContain('secreto');
});

// Va despues de la anterior: comprueba que no quedan ni el link ni los intentos gastados.
it('no comparte datos ni contadores entre pruebas', function () {
    expect(database()->table('sharedlinks')->count())->toBe(0);
    post('/laptop', ['otp' => 'xxxxxx'])->assertOk();
});

it('bloquea el intento 31 contra un link aunque cambie la IP', function () {
    $link = share()->json('data');
    $other = share()->json('data');

    // Una IP distinta en cada intento, para no llegar al límite por IP.
    for ($i = 1; $i <= 30; $i++) {
        tryOtp($link['slug'], wrongOtp($link['otp']), "192.0.2.{$i}")->assertUnprocessable();
    }

    $response = tryOtp($link['slug'], $link['otp'], '192.0.2.31')
        ->assertTooManyRequests()
        ->assertHeader('Retry-After');
    expect($response->body())->toContain('Demasiados intentos')->not->toContain('secreto');

    // Solo se bloquea ese link.
    expect(tryOtp($other['slug'], $other['otp'], '192.0.2.31')->assertOk()->body())->toContain('secreto');
});

it('muestra la pagina de error en una ruta desconocida', function () {
    expect(get('/a/b', HTML)->assertNotFound()->body())->toContain('Página no encontrada');
});

it('separa los links de dos aplicaciones con el mismo nombre', function () {
    $first = share(['contents' => 'de dashvpn'])->assertCreated()->json('data');
    $second = share(['contents' => 'de prueba'], 'prueba')->assertCreated()->json('data');

    expect($second['slug'])->not->toBe($first['slug'])
        ->and(database()->table('sharedlinks')->orderBy('app')->pluck('app')->all())->toBe(['dashvpn', 'prueba']);

    // Los dos códigos son al azar y podrían coincidir: se fija uno distinto.
    database()->table('sharedlinks')->where('slug', $first['slug'])->update(['otp' => '111111']);
    database()->table('sharedlinks')->where('slug', $second['slug'])->update(['otp' => '222222']);

    expect(post("/{$second['slug']}", ['otp' => '111111'])->assertUnprocessable()->body())->not->toContain('de prueba');
    expect(shownData(post("/{$first['slug']}", ['otp' => '111111'])->body())['contents'])->toBe('de dashvpn');
});

it('ignora el slug que envía la aplicación', function () {
    $slug = share(['slug' => 'laptop'])->assertCreated()->json('data.slug');

    expect($slug)->not->toBe('laptop')
        ->and(database()->table('sharedlinks')->pluck('slug')->all())->toBe([$slug]);
});

// Los slugs que todavía guardan algo que no debe quedarse: el nombre, el contenido o el código.
function slugsWithData(): array
{
    return database()->table('sharedlinks')
        ->where('name', '<>', '')->orWhere('contents', '<>', '')->orWhere('otp', '<>', '')
        ->pluck('slug')->all();
}

it('borra los datos de los links vencidos al usar otro', function (Closure $use) {
    Carbon::setTestNow('2026-01-01 12:00:00');
    $expired = share()->assertCreated()->json('data.slug');
    Carbon::setTestNow('2026-01-01 12:10:00');
    $valid = share()->assertCreated()->json('data');

    Carbon::setTestNow('2026-01-01 12:14:59');
    $use($valid);
    expect(slugsWithData())->toContain($expired);

    Carbon::setTestNow('2026-01-01 12:15:00');
    $use($valid);
    expect(slugsWithData())->toContain($valid['slug'])->not->toContain($expired);
})->with([
    'al crear otro' => [fn() => share()->assertCreated()],
    'al ver el formulario' => [fn(array $link) => get("/{$link['slug']}")->assertOk()],
    'al enviar el código' => [fn(array $link) => post("/{$link['slug']}", ['otp' => $link['otp']])->assertOk()],
    'al preguntar si se abrió' => [fn(array $link) => status($link['slug'])->assertOk()],
]);

it('borra los datos de un link vencido cuando alguien lo abre', function () {
    Carbon::setTestNow('2026-01-01 12:00:00');
    $link = share()->assertCreated()->json('data');

    Carbon::setTestNow('2026-01-01 12:15:00');
    expect(get("/{$link['slug']}")->assertOk()->body())->toContain('Expirado')
        ->and(slugsWithData())->toBe([]);

    // Con el código ya borrado, uno vacío no lo abre.
    expect(post("/{$link['slug']}", ['otp' => ''])->assertOk()->body())->toContain('Expirado');
});

it('olvida un link un día después de vencer', function () {
    Carbon::setTestNow('2026-01-01 12:00:00');
    $slug = share()->assertCreated()->json('data.slug');

    Carbon::setTestNow('2026-01-02 12:14:59');
    status($slug)->assertOk();

    Carbon::setTestNow('2026-01-02 12:15:00');
    status($slug)->assertNotFound();
    expect(database()->table('sharedlinks')->count())->toBe(0);
});
