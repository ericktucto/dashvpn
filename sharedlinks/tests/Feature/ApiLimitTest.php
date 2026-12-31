<?php

// Los contadores usan la hora real y recuperan un link cada 9 segundos: estas pruebas tardan menos.

it('limita los links de cada aplicación', function () {
    for ($i = 0; $i < 100; $i++) {
        share()->assertCreated();
    }

    $response = share()
        ->assertTooManyRequests()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertHeader('Retry-After');

    expect($response->json('status'))->toBe(429)
        ->and(database()->table('sharedlinks')->count())->toBe(100);

    // El tope es de cada una.
    share(app: 'prueba')->assertCreated();
});

it('no gasta el tope con una firma que no vale', function () {
    $body = json_encode(['name' => 'laptop.conf', 'contents' => 'secreto']);
    $headers = ['X-App' => 'dashvpn'] + signedHeaders($body, 'prueba');

    for ($i = 0; $i < 101; $i++) {
        upload($body, $headers)->assertUnauthorized();
    }

    share()->assertCreated()->assertHeader('X-RateLimit-Remaining', '99');
});

it('cuenta las peticiones firmadas que no crean un link', function () {
    share(['name' => ''])->assertUnprocessable();
    upload('{', signedHeaders('{'))->assertBadRequest();

    share()->assertCreated()->assertHeader('X-RateLimit-Remaining', '97');
});
