<?php

use function Touch\Testing\Pest\get;
use function Touch\Testing\Pest\post;

it('muestra el QR solo si la aplicación lo pide y cabe', function (array $data, bool $qr) {
    $html = openShared($data);

    expect(shownData($html)['qr'])->toBe($qr)
        ->and(str_contains($html, '<canvas id="qrcode">'))->toBe($qr)
        ->and(str_contains($html, '<script src="/js/vendor/qrcode.js">'))->toBe($qr)
        ->and(str_contains($html, 'Escanea el QR con la aplicación donde vas a usarlo, o descarga el archivo.'))->toBe($qr)
        ->and($html)->toContain('Descargar archivo')->toContain('>laptop.conf</h3>');
})->with([
    'pedido' => [['qr' => true], true],
    'pedido con 1000 bytes' => [['qr' => true, 'contents' => str_repeat('a', 1000)], true],
    'pedido con más de 1000 bytes' => [['qr' => true, 'contents' => str_repeat('a', 1001)], false],
    'no pedido' => [['qr' => false], false],
    'sin indicarlo' => [[], false],
]);

it('no deja que el contenido cierre el script', function () {
    $contents = "</script><script>alert(1)</script> <!--<script> \"'&";
    $html = openShared(['contents' => $contents]);

    // En la línea del JSON no queda ningún < ni >, ni comillas simples o & sin escapar.
    preg_match('#<script type="application/json" id="sharedlink">(.*)</script>#', $html, $matches);
    expect($html)->not->toContain('</script><script>alert')->not->toContain('<!--<script>')
        ->and($matches[1])->not->toContain('<')->not->toContain('>')->not->toContain("'")->not->toContain('&')
        ->and(shownData($html)['contents'])->toBe($contents);
});

// Las páginas que ve el visitante de un link: el formulario, el archivo con QR y sin él y la de vencido.
function visitorPages(): array
{
    $slug = share()->assertCreated()->json('data.slug');

    return [
        'formulario' => get("/{$slug}")->assertOk()->body(),
        'archivo con QR' => openShared(['qr' => true]),
        'archivo sin QR' => openShared([]),
        'vencido' => get('/no-existe')->assertOk()->body(),
    ];
}

it('pone título e idioma en las páginas', function () {
    foreach (visitorPages() as $html) {
        expect($html)->toContain('<title>Archivo compartido</title>')->toContain('<html lang="es">');
    }
});

it('deja ampliar las páginas', function () {
    $pages = visitorPages() + ['error' => get('/a/b', HTML)->assertNotFound()->body()];

    foreach ($pages as $html) {
        expect($html)->not->toContain('user-scalable')->not->toContain('maximum-scale');
    }
});

it('pone el foco en la casilla del código', function () {
    $link = share()->assertCreated()->json('data');
    $autofocus = '/<input[^>]*id="inputcode"[^>]*\sautofocus[\s>]/';

    expect(get("/{$link['slug']}")->assertOk()->body())->toMatch($autofocus)
        ->and(post("/{$link['slug']}", ['otp' => wrongOtp($link['otp'])])->assertUnprocessable()->body())
        ->toContain('Código inválido')
        ->toMatch($autofocus);
});

it('escapa el nombre del archivo', function (bool $qr) {
    $link = share(['qr' => $qr])->assertCreated()->json('data');
    // La API no acepta estas letras en el nombre: se escribe en la base para comprobar que la página no se fía.
    database()->table('sharedlinks')->where('slug', $link['slug'])->update(['name' => 'a & "b" \'c\'.conf']);

    expect(post("/{$link['slug']}", ['otp' => $link['otp']])->assertOk()->body())
        ->toContain('>a &amp; &quot;b&quot; &#039;c&#039;.conf</h3>');
})->with(['con QR' => [true], 'sin QR' => [false]]);

it('explica qué hacer si el link venció', function () {
    expect(get('/no-existe')->assertOk()->body())->toContain('Pide un link nuevo a quien te lo envió.');
});
