<?php

it('no escribe la clave ni el código si falla la base de datos', function () {
    // La tabla del esquema antiguo, como en una actualización a medias.
    $db = database();
    $db->unprepared('DROP TABLE sharedlinks');
    $db->unprepared(file_get_contents(glob(dirname(__DIR__, 2) . '/databases/migrations/*_create_*.sql')[0]));

    // Los datos de la consulta, para saber qué código se generó.
    $bindings = [];
    $db->beforeExecuting(function (string $query, array $values) use (&$bindings): void {
        if (str_starts_with($query, 'insert')) {
            $bindings = $values;
        }
    });

    $file = tempnam(sys_get_temp_dir(), 'sharedlinks');
    $log = ini_set('error_log', $file);
    // Que la traza incluya los argumentos, como en un PHP de desarrollo.
    $ignoreArgs = ini_set('zend.exception_ignore_args', '0');

    // Corto, porque la traza recorta los textos a 15 letras.
    $body = share(['contents' => 'zq-secreto'])->assertStatus(500)->body();

    ini_set('error_log', (string) $log);
    ini_set('zend.exception_ignore_args', (string) $ignoreArgs);
    $written = (string) file_get_contents($file);
    unlink($file);

    $otp = current(array_filter($bindings, fn(mixed $value): bool => is_string($value)
        && preg_match('/^[0-9]{6}\z/', $value) === 1));

    expect($otp)->toBeString()
        ->and($written)->toContain('no column named app')
        ->not->toContain('zq-secreto')
        ->not->toContain($otp)
        ->not->toContain('insert into')
        // config.testing.yml lleva debug: true, así que la respuesta trae el error.
        ->and($body)->toContain('no column named app')
        ->not->toContain('zq-secreto')
        ->not->toContain($otp)
        ->not->toContain('insert into');
});
