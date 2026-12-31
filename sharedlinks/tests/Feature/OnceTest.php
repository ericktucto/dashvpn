<?php

use App\Models\SharedLink;
use Carbon\Carbon;

use function Touch\Testing\Pest\get;
use function Touch\Testing\Pest\post;

const ONCE_NOTICE = 'Este link solo se abre una vez.';

it('abre una sola vez un link de un solo uso', function () {
    $link = share(['once' => true])->assertCreated()->json('data');

    $html = post("/{$link['slug']}", ['otp' => $link['otp']])->assertOk()->body();
    expect(shownData($html)['contents'])->toBe('secreto')
        ->and($html)->toContain(ONCE_NOTICE);

    $responses = [
        get("/{$link['slug']}"),
        post("/{$link['slug']}", ['otp' => $link['otp']]),
        // El código se borra: uno vacío no puede coincidir con él.
        post("/{$link['slug']}", ['otp' => '']),
        post("/{$link['slug']}"),
    ];
    foreach ($responses as $response) {
        expect($response->assertOk()->body())
            ->toContain('Ya se usó')
            ->not->toContain('Expirado')
            ->not->toContain('Introduce el código')
            ->not->toContain('secreto');
    }
});

it('borra los datos del link al usarlo y recuerda que se abrió', function () {
    Carbon::setTestNow('2026-01-01 12:00:00');
    $link = share(['once' => true])->assertCreated()->json('data');
    post("/{$link['slug']}", ['otp' => $link['otp']])->assertOk();

    expect(slugsWithData())->toBe([]);
    status($link['slug'])->assertOk()->assertJsonPath('data.opened_at', '2026-01-01T12:00:00+00:00');
});

it('no gasta el uso al ver el formulario ni al fallar el código', function () {
    $link = share(['once' => true])->assertCreated()->json('data');

    get("/{$link['slug']}")->assertOk();
    post("/{$link['slug']}", ['otp' => wrongOtp($link['otp'])])->assertUnprocessable();

    expect(post("/{$link['slug']}", ['otp' => $link['otp']])->assertOk()->body())->toContain('secreto');
});

it('solo deja abrirlo a una de dos peticiones a la vez', function () {
    $link = share(['once' => true])->assertCreated()->json('data');

    // Otra petición lo abre después de que esta lo lea y justo antes de que lo marque.
    $isOpened = false;
    database()->beforeExecuting(function (string $query) use ($link, &$isOpened): void {
        if (!$isOpened && str_contains($query, 'set "opened_at"')) {
            $isOpened = true;
            SharedLink::query()->where('slug', $link['slug'])->firstOrFail()->markOpened();
        }
    });

    expect(post("/{$link['slug']}", ['otp' => $link['otp']])->assertOk()->body())
        ->toContain('Ya se usó')
        ->not->toContain('secreto')
        ->and($isOpened)->toBeTrue();
});

it('dice que expiró cuando vence un link ya usado', function () {
    Carbon::setTestNow('2026-01-01 12:00:00');
    $link = share(['once' => true])->assertCreated()->json('data');
    post("/{$link['slug']}", ['otp' => $link['otp']])->assertOk();

    Carbon::setTestNow('2026-01-01 12:15:00');
    expect(get("/{$link['slug']}")->assertOk()->body())->toContain('Expirado')->not->toContain('Ya se usó');
});

it('deja abrir varias veces los demás links', function (array $data) {
    $link = share($data)->assertCreated()->json('data');

    for ($i = 0; $i < 3; $i++) {
        expect(post("/{$link['slug']}", ['otp' => $link['otp']])->assertOk()->body())
            ->toContain('secreto')
            ->not->toContain(ONCE_NOTICE);
    }
})->with(['sin indicarlo' => [[]], 'con once en false' => [['once' => false]]]);

it('rechaza un once que no es booleano', function (mixed $once) {
    share(['once' => $once])->assertUnprocessable();
})->with(['si', 1, 'true']);
