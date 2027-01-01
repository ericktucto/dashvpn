<?php

// El formulario donde el visitante pone el código.

use Touch\Http\Request;

use function Touch\Testing\Pest\get;
use function Touch\Testing\Pest\send;

it('rechaza un formulario de más de 1 MB', function () {
    // Esta ruta no pide firma: sin un tope, cualquiera puede agotar la memoria con un cuerpo enorme.
    $link = share()->assertCreated()->json('data');
    $body = str_pad("otp={$link['otp']}&relleno=", 1024 * 1024 + 1, 'a');
    $headers = ['Content-Type' => 'application/x-www-form-urlencoded'];

    expect(send(new Request('POST', "/{$link['slug']}", $headers, $body))->assertStatus(413)->body())
        ->not->toContain('secreto');
    send(new Request('POST', "/{$link['slug']}", $headers, substr($body, 0, -1)))->assertOk();
});

it('no recorta el código al pegarlo con espacios', function () {
    // Con maxlength="6" el navegador corta « 123456» en « 12345» antes de que app.js quite el espacio.
    $slug = share()->assertCreated()->json('data.slug');

    expect(get("/{$slug}")->assertOk()->body())->toContain('id="inputcode"')->not->toContain('maxlength="6"');
});
