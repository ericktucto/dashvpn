<?php

it('muestra el QR solo si la aplicación lo pide y cabe', function (array $data, bool $qr) {
    $html = openShared($data);

    expect(shownData($html)['qr'])->toBe($qr)
        ->and(str_contains($html, '<canvas id="qrcode">'))->toBe($qr)
        ->and(str_contains($html, '<script src="/js/vendor/qrcode.js">'))->toBe($qr)
        ->and($html)->toContain('DESCARGAR');
    expect(str_contains($html, '>laptop.conf</h3>'))->toBe(!$qr);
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
