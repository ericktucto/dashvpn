<?php

it('rechaza un nombre que no vale', function (mixed $name) {
    share(['name' => $name])->assertInvalid(['name']);
})->with([
    'vacío' => [''],
    'número' => [123],
    'lista' => [['a.conf']],
    'nulo' => [null],
    'más de 100 letras' => [str_repeat('a', 101)],
    'empieza por punto' => ['.bashrc'],
    'ruta' => ['../a.conf'],
    'salto de línea' => ["a.conf\n"],
    'etiqueta' => ['<b>'],
]);

it('acepta un nombre valido', function (string $name) {
    share(['name' => $name])->assertCreated();
})->with(['reporte enero_2026-01.csv', 'año.txt', str_repeat('ñ', 100)]);

it('rechaza un contenido que no vale', function (mixed $contents) {
    share(['contents' => $contents])->assertInvalid(['contents']);
})->with([
    'vacío' => [''],
    'número' => [123],
    'booleano' => [true],
    'nulo' => [null],
    'lista' => [['a']],
    'objeto' => [['a' => 'b']],
    'más de 256 KB' => [str_repeat('a', 256 * 1024 + 1)],
    'más de 256 KB en bytes' => [str_repeat('ñ', 128 * 1024 + 1)],
]);

it('acepta un contenido de 256 KB', function () {
    share(['contents' => str_repeat('a', 256 * 1024)])->assertCreated();
});

it('rechaza si faltan los campos', function () {
    $body = '{}';

    upload($body, signedHeaders($body))->assertInvalid(['name', 'contents']);
});

it('rechaza un qr que no es booleano', function (mixed $qr) {
    share(['qr' => $qr])->assertInvalid(['qr']);
})->with(['si', 1, 'true']);

it('rechaza un cuerpo que no es JSON valido', function (string $body) {
    upload($body, signedHeaders($body))->assertBadRequest();
})->with([
    'mal formado' => ['{"name": "a.conf",'],
    'UTF-8 invalido' => ["{\"name\": \"a.conf\", \"contents\": \"\xff\"}"],
]);
