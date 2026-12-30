<?php

use Carbon\Carbon;

use function Touch\Testing\Pest\get;
use function Touch\Testing\Pest\post;
use function Touch\Testing\Pest\postJson;

const HTML = ['Accept' => 'text/html'];

it('rechaza una petición sin firma', function () {
    postJson('/api/peer/link', ['slug' => 'laptop', 'contents' => 'secreto'])->assertUnauthorized();
});

it('entrega el contenido con el código correcto', function () {
    $otp = share(['slug' => 'laptop', 'contents' => 'secreto'])->assertOk()->json('data.otp');

    expect(get('/laptop')->assertOk()->body())->toContain('Introduce el código');
    expect(post('/laptop', ['otp' => $otp])->assertOk()->body())->toContain('secreto');
});

it('rechaza un código incorrecto', function () {
    $otp = share(['slug' => 'laptop', 'contents' => 'secreto'])->json('data.otp');
    $wrong = $otp === '000000' ? '111111' : '000000';

    expect(post('/laptop', ['otp' => $wrong])->assertUnprocessable()->body())
        ->toContain('Código inválido')
        ->not->toContain('secreto');
});

it('pide el código si no se envía', function () {
    share(['slug' => 'laptop', 'contents' => 'secreto']);

    expect(post('/laptop')->assertUnprocessable()->body())
        ->toContain('Debes enviar un código')
        ->not->toContain('secreto');
});

it('vence a los 15 minutos', function () {
    Carbon::setTestNow('2026-01-01 12:00:00');
    share(['slug' => 'laptop', 'contents' => 'secreto']);

    Carbon::setTestNow('2026-01-01 12:14:59');
    expect(get('/laptop')->body())->toContain('Introduce el código');

    Carbon::setTestNow('2026-01-01 12:15:01');
    expect(get('/laptop')->body())->toContain('Expirado');
});

it('bloquea el intento 11 desde la misma IP', function () {
    share(['slug' => 'laptop', 'contents' => 'secreto']);

    for ($i = 0; $i < 10; $i++) {
        post('/laptop', ['otp' => 'xxxxxx'])->assertUnprocessable();
    }

    $response = post('/laptop', ['otp' => 'xxxxxx'], HTML)->assertTooManyRequests()->assertHeader('Retry-After');
    expect($response->body())->toContain('Demasiados intentos');
});

// Va despues de la anterior: comprueba que no quedan ni el link ni los intentos gastados.
it('no comparte datos ni contadores entre pruebas', function () {
    expect(get('/laptop')->body())->toContain('Expirado');
    post('/laptop', ['otp' => 'xxxxxx'])->assertUnprocessable();
});

it('muestra la pagina de error en una ruta desconocida', function () {
    expect(get('/a/b', HTML)->assertNotFound()->body())->toContain('Página no encontrada');
});
