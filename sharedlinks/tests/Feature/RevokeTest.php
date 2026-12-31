<?php

use App\Models\SharedLink;
use Carbon\Carbon;

use function Touch\Testing\Pest\get;
use function Touch\Testing\Pest\post;

it('anula un link y borra sus datos', function (array $data) {
    Carbon::setTestNow('2026-01-01 12:00:00');
    $link = share($data)->assertCreated()->json('data');
    $other = share($data)->assertCreated()->json('data');

    Carbon::setTestNow('2026-01-01 12:05:00');
    revoke($link['slug'])->assertOk()->assertExactJson(['data' => [
        'slug' => $link['slug'],
        'opened_at' => null,
        'exp' => '2026-01-01T12:05:00+00:00',
    ]]);

    // Solo se anula ese, y en el mismo segundo ya no se abre.
    expect(slugsWithData())->toBe([$other['slug']]);
    $responses = [
        get("/{$link['slug']}"),
        post("/{$link['slug']}", ['otp' => $link['otp']]),
        post("/{$link['slug']}", ['otp' => '']),
    ];
    foreach ($responses as $response) {
        expect($response->assertOk()->body())->toContain('Expirado')->not->toContain('secreto');
    }
    expect(post("/{$other['slug']}", ['otp' => $other['otp']])->assertOk()->body())->toContain('secreto');
})->with(['normal' => [[]], 'de un solo uso' => [['once' => true]]]);

it('dice si se abrió antes de anularlo', function (array $data) {
    Carbon::setTestNow('2026-01-01 12:00:00');
    $link = share($data)->assertCreated()->json('data');
    Carbon::setTestNow('2026-01-01 12:03:00');
    post("/{$link['slug']}", ['otp' => $link['otp']])->assertOk();

    Carbon::setTestNow('2026-01-01 12:05:00');
    foreach ([revoke($link['slug']), status($link['slug'])] as $response) {
        $response->assertOk()
            ->assertJsonPath('data.opened_at', '2026-01-01T12:03:00+00:00')
            ->assertJsonPath('data.exp', '2026-01-01T12:05:00+00:00');
    }
})->with(['normal' => [[]], 'de un solo uso' => [['once' => true]]]);

it('no cambia nada al anular otra vez o después de vencer', function () {
    Carbon::setTestNow('2026-01-01 12:00:00');
    $revoked = share()->assertCreated()->json('data.slug');
    $expired = share()->assertCreated()->json('data.slug');
    revoke($revoked)->assertOk();

    Carbon::setTestNow('2026-01-01 12:20:00');
    revoke($revoked)->assertOk()->assertJsonPath('data.exp', '2026-01-01T12:00:00+00:00');
    revoke($expired)->assertOk()->assertJsonPath('data.exp', '2026-01-01T12:15:00+00:00');
});

it('no entrega el contenido si se anula mientras se abre', function (array $data) {
    $link = share($data)->assertCreated()->json('data');

    // La aplicación lo anula después de que el visitante lo lea y justo antes de marcarlo.
    $isRevoked = false;
    database()->beforeExecuting(function (string $query) use ($link, &$isRevoked): void {
        if (!$isRevoked && str_contains($query, 'set "opened_at"')) {
            $isRevoked = true;
            SharedLink::query()->where('slug', $link['slug'])->firstOrFail()->revoke();
        }
    });

    expect(post("/{$link['slug']}", ['otp' => $link['otp']])->assertOk()->body())
        ->toContain('Expirado')
        ->not->toContain('secreto')
        ->and($isRevoked)->toBeTrue();
    status($link['slug'])->assertOk()->assertJsonPath('data.opened_at', null);
})->with(['normal' => [[]], 'de un solo uso' => [['once' => true]]]);

it('solo deja anular a la aplicación que creó el link', function () {
    $link = share()->assertCreated()->json('data');

    $other = revoke($link['slug'], 'prueba')->assertNotFound()->body();
    expect($other)->toBe(revoke('no-existe')->assertNotFound()->body())
        ->and(post("/{$link['slug']}", ['otp' => $link['otp']])->assertOk()->body())->toContain('secreto');
});

it('no anula sin una firma para anular', function (array $data) {
    $link = share()->assertCreated()->json('data');

    // Sin `revoke` es el cuerpo que se firma para preguntar si se abrió.
    revoke($link['slug'], data: $data)->assertInvalid(['revoke']);
    $body = json_encode(['slug' => $link['slug'], 'revoke' => true]);
    upload($body, signedHeaders('{}'), '/api/links/revoke')->assertUnauthorized();

    expect(post("/{$link['slug']}", ['otp' => $link['otp']])->assertOk()->body())->toContain('secreto');
})->with([[[]], [['revoke' => false]], [['revoke' => 1]], [['revoke' => 'true']]]);

it('rechaza anular un slug que no es un texto', function (mixed $slug) {
    revoke($slug)->assertInvalid(['slug']);
})->with([[null], [''], [1], [['a']]]);

it('limita las anulaciones de cada aplicación con un tope aparte', function () {
    $slug = share()->assertCreated()->json('data.slug');
    status($slug)->assertOk();
    revoke($slug)->assertOk()->assertHeader('X-RateLimit-Remaining', '99');

    for ($i = 0; $i < 99; $i++) {
        revoke('no-existe')->assertNotFound();
    }

    revoke('no-existe')->assertTooManyRequests()->assertHeader('Retry-After');
    revoke('no-existe', 'prueba')->assertNotFound();
    status($slug)->assertOk();
});
