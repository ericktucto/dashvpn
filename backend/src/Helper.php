<?php

namespace App;

use App\Domain\Wireguard\WireguardException;

final class Helper
{
    public static function getProperty(string $line, string $property): ?string
    {
        if (str_contains($line, "$property = ")) {
            $exploded = explode("$property = ", $line);
            if (count($exploded) === 2) {
                return $exploded[1];
            }
        }
        return null;
    }

    /** Escribe el archivo entero o lanza una excepción. */
    public static function writeFile(string $path, #[\SensitiveParameter] string $content): void
    {
        if (@file_put_contents($path, $content) !== strlen($content)) {
            throw new WireguardException("No se puede escribir {$path}");
        }
    }
}
