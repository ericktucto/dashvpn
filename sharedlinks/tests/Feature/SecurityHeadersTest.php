<?php

use Touch\Testing\TestResponse;

use function Touch\Testing\Pest\get;
use function Touch\Testing\Pest\post;

// La pagina tiene las cuatro cabeceras y todo lo que carga es de este sitio.
function assertSafePage(TestResponse $response): void
{
    $response
        ->assertHeader('Content-Security-Policy', "default-src 'none'; script-src 'self'; style-src 'self'; "
            . "font-src 'self'; form-action 'self'; base-uri 'none'; frame-ancestors 'none'")
        ->assertHeader('Referrer-Policy', 'no-referrer')
        ->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('Cache-Control', 'no-store');

    // Los comentarios (la licencia de los iconos) y los espacios de nombres de SVG no cargan nada.
    $html = preg_replace(['/<!--.*?-->/s', '#xmlns="http://www\.w3\.org/2000/svg"#'], '', $response->body());

    expect($html)->toContain('<!DOCTYPE html>')
        ->not->toContain('http://')
        ->not->toContain('https://')
        // La CSP no deja ejecutar nada en linea: el unico script sin src es el de los datos.
        ->not->toMatch('/<script(?![^>]*(\ssrc=|type="application\/json"))/i')
        ->not->toMatch('/<style|\sstyle=|\son[a-z]+=/i');
}

it('protege la pagina del formulario y la del link', function () {
    $link = share(['qr' => true])->json('data');

    assertSafePage(get("/{$link['slug']}", HTML)->assertOk());
    assertSafePage(post("/{$link['slug']}", ['otp' => $link['otp']], HTML)->assertOk());
});

it('protege la pagina de un link vencido', function () {
    assertSafePage(get('/no-existe', HTML)->assertOk());
});

it('protege las respuestas de error', function () {
    $link = share()->json('data');

    assertSafePage(get('/a/b', HTML)->assertNotFound());

    for ($i = 0; $i < 10; $i++) {
        assertSafePage(post("/{$link['slug']}", ['otp' => 'xxxxxx'], HTML)->assertUnprocessable());
    }
    assertSafePage(post("/{$link['slug']}", ['otp' => 'xxxxxx'], HTML)->assertTooManyRequests());

    // La causa del 500 va al log: se desvia para que no ensucie la salida.
    $log = ini_set('error_log', '/dev/null');
    database()->unprepared('DROP TABLE sharedlinks');
    assertSafePage(get("/{$link['slug']}", HTML)->assertStatus(500));
    ini_set('error_log', (string) $log);
});
