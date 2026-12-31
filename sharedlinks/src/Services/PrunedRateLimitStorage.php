<?php

namespace App\Services;

use Override;
use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;
use Symfony\Component\Cache\PruneableInterface;
use Throwable;
use Touch\Http\RateLimitResult;
use Touch\Http\RateLimitStorage;

/**
 * Borra los contadores caducados antes de usar el almacén que envuelve. El pool
 * solo borra uno cuando se vuelve a pedir su clave, así que sin esto se
 * acumulan en el disco.
 */
final class PrunedRateLimitStorage implements RateLimitStorage
{
    // No empieza por `touch.rate.`, que son las claves de los contadores.
    private const string MARK = 'sharedlinks.pruned';

    private const int SECONDS_BETWEEN_PRUNES = 900;

    public function __construct(
        private readonly RateLimitStorage $storage,
        private readonly CacheItemPoolInterface&PruneableInterface $pool,
    ) {
    }

    #[Override]
    public function take(string $key, int $max, int $perSeconds): RateLimitResult
    {
        // Antes de guardar el contador: con el disco lleno eso falla, y así ya se ha hecho sitio.
        $this->prune();

        return $this->storage->take($key, $max, $perSeconds);
    }

    private function prune(): void
    {
        try {
            $mark = $this->pool->getItem(self::MARK);
            if ($mark->isHit()) {
                return;
            }
            // La marca se guarda antes de limpiar, para que dos peticiones no limpien a la vez.
            $this->pool->save($mark->set(true)->expiresAfter(self::SECONDS_BETWEEN_PRUNES));
            if (!$this->pool->prune()) {
                throw new RuntimeException('el pool no pudo borrarlos todos');
            }
        } catch (Throwable $e) {
            // Limpiar no es parte de la petición: se anota y se sigue.
            error_log("No se pudieron borrar los contadores caducados: {$e->getMessage()}");
        }
    }
}
