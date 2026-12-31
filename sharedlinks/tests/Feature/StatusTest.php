<?php

use Carbon\Carbon;

use function Touch\Testing\Pest\get;
use function Touch\Testing\Pest\post;

it('dice cuándo se abrió por primera vez', function () {
    Carbon::setTestNow('2026-01-01 12:00:00');
    $link = share()->assertCreated()->json('data');
    status($link['slug'])->assertOk()->assertExactJson(['data' => [
        'slug' => $link['slug'],
        'opened_at' => null,
        'exp' => '2026-01-01T12:15:00+00:00',
    ]]);

    // Abrirlo otra vez no cambia la hora.
    foreach (['2026-01-01 12:05:00', '2026-01-01 12:06:00'] as $time) {
        Carbon::setTestNow($time);
        expect(post("/{$link['slug']}", ['otp' => $link['otp']])->assertOk()->body())->toContain('secreto');
        status($link['slug'])->assertOk()->assertJsonPath('data.opened_at', '2026-01-01T12:05:00+00:00');
    }
});

it('no cuenta como abierto ver el formulario ni fallar el código', function () {
    $link = share()->assertCreated()->json('data');

    get("/{$link['slug']}")->assertOk();
    post("/{$link['slug']}", ['otp' => wrongOtp($link['otp'])])->assertUnprocessable();
    post("/{$link['slug']}")->assertUnprocessable();

    status($link['slug'])->assertOk()->assertJsonPath('data.opened_at', null);
});

it('responde también cuando el link ya venció', function () {
    Carbon::setTestNow('2026-01-01 12:00:00');
    $opened = share()->assertCreated()->json('data');
    $ignored = share()->assertCreated()->json('data');
    post("/{$opened['slug']}", ['otp' => $opened['otp']])->assertOk();

    Carbon::setTestNow('2026-01-01 18:00:00');
    status($opened['slug'])->assertOk()->assertJsonPath('data.opened_at', '2026-01-01T12:00:00+00:00');
    status($ignored['slug'])->assertOk()->assertJsonPath('data.opened_at', null);
});

it('solo responde a la aplicación que creó el link', function () {
    $slug = share()->assertCreated()->json('data.slug');

    // Igual que con un link que no existe, para no confirmar que existe.
    $other = status($slug, 'prueba')->assertNotFound()->body();
    expect($other)->toBe(status('no-existe')->assertNotFound()->body());
});

it('pide la firma para preguntar', function () {
    $slug = share()->assertCreated()->json('data.slug');
    $headers = signedHeaders(json_encode(['slug' => 'otro']));

    upload(json_encode(['slug' => $slug]), $headers, '/api/links/status')->assertUnauthorized();
});

it('rechaza un slug que no es un texto', function (mixed $slug) {
    status($slug)->assertUnprocessable();
})->with([[null], [''], [1], [true], [['a']]]);

it('no acepta en una ruta el cuerpo firmado para la otra', function () {
    $slug = share()->assertCreated()->json('data.slug');
    $question = json_encode(['slug' => $slug]);
    $link = json_encode(['name' => 'laptop.conf', 'contents' => 'secreto']);

    upload($question, signedHeaders($question))->assertUnprocessable();
    upload($link, signedHeaders($link), '/api/links/status')->assertUnprocessable();
});

it('no gasta el tope de links al preguntar', function () {
    $slug = share()->assertCreated()->json('data.slug');

    status($slug)->assertOk()->assertHeader('X-RateLimit-Remaining', '299');
    share()->assertCreated()->assertHeader('X-RateLimit-Remaining', '98');
});

it('limita las preguntas de cada aplicación', function () {
    for ($i = 0; $i < 300; $i++) {
        status('no-existe')->assertNotFound();
    }

    status('no-existe')->assertTooManyRequests()->assertHeader('Retry-After');
    status('no-existe', 'prueba')->assertNotFound();
});
