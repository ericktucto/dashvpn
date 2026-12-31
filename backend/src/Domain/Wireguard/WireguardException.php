<?php

namespace App\Domain\Wireguard;

/** Fallo al leer o aplicar la configuración. El mensaje va al registro: sin llaves. */
final class WireguardException extends \Exception
{
}
