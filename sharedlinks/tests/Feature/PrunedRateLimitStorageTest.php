<?php

use App\Services\PrunedRateLimitStorage;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Cache\Adapter\FilesystemAdapter;
use Symfony\Component\Cache\PruneableInterface;
use Touch\Http\CacheRateLimitStorage;

beforeEach(function () {
    $this->directory = sys_get_temp_dir() . '/sharedlinks-rate-' . bin2hex(random_bytes(8));
    $pool = new FilesystemAdapter('rate', directory: $this->directory);
    $this->storage = new PrunedRateLimitStorage(new CacheRateLimitStorage($pool), $pool);
});

afterEach(function () {
    foreach (cacheTree($this->directory) as $path) {
        $path->isDir() ? rmdir($path->getPathname()) : unlink($path->getPathname());
    }
    rmdir($this->directory);
});

// Todo lo que hay en la carpeta, con lo de dentro antes que su carpeta.
function cacheTree(string $directory): iterable
{
    return new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
}

// Los archivos del pool: la clave (segunda linea) y la ruta de cada uno.
function cacheFiles(string $directory): array
{
    $files = [];
    foreach (cacheTree($directory) as $path) {
        if ($path->isFile()) {
            $files[rawurldecode(rtrim(file($path->getPathname())[1]))] = $path->getPathname();
        }
    }
    ksort($files);

    return $files;
}

// Deja un archivo como si ya hubiera pasado su tiempo: la primera linea es cuándo caduca.
function expireFile(string $file): void
{
    $lines = file($file);
    $lines[0] = (time() - 1) . "\n";
    file_put_contents($file, implode('', $lines));
    clearstatcache();
}

it('borra los contadores caducados', function () {
    $this->storage->take('uno', 10, 900);
    $this->storage->take('dos', 10, 900);
    $files = cacheFiles($this->directory);
    array_map(expireFile(...), [$files['uno'], $files['dos'], $files['sharedlinks.pruned']]);

    $this->storage->take('tres', 10, 900);

    expect(array_keys(cacheFiles($this->directory)))->toBe(['sharedlinks.pruned', 'tres']);
});

it('conserva los contadores vigentes con su cuenta', function () {
    for ($i = 0; $i < 3; $i++) {
        $this->storage->take('uno', 10, 900);
    }
    expireFile(cacheFiles($this->directory)['sharedlinks.pruned']);

    $this->storage->take('dos', 10, 900);

    expect($this->storage->take('uno', 10, 900)->remaining)->toBe(6);
});

it('no vuelve a limpiar hasta pasados 15 minutos', function () {
    $before = time();
    $this->storage->take('uno', 10, 900);
    $files = cacheFiles($this->directory);
    expect((int) file($files['sharedlinks.pruned'])[0])->toBeBetween($before + 900, time() + 900);

    expireFile($files['uno']);
    $this->storage->take('dos', 10, 900);
    expect(cacheFiles($this->directory))->toHaveKey('uno');

    expireFile($files['sharedlinks.pruned']);
    $this->storage->take('dos', 10, 900);
    expect(cacheFiles($this->directory))->not->toHaveKey('uno');
});

it('responde igual si no puede limpiar', function (Closure $fail, string $cause) {
    $pool = new class ($fail) extends ArrayAdapter implements PruneableInterface {
        // Si la marca ya estaba guardada en cada limpieza.
        public array $marked = [];

        public function __construct(private readonly Closure $fail)
        {
            parent::__construct();
        }

        public function prune(): bool
        {
            $this->marked[] = $this->hasItem('sharedlinks.pruned');

            return ($this->fail)();
        }
    };
    $storage = new PrunedRateLimitStorage(new CacheRateLimitStorage($pool), $pool);
    $file = tempnam(sys_get_temp_dir(), 'sharedlinks');
    $log = ini_set('error_log', $file);

    $first = $storage->take('uno', 2, 900);
    $second = $storage->take('uno', 2, 900);
    $third = $storage->take('uno', 2, 900);

    ini_set('error_log', (string) $log);
    $written = (string) file_get_contents($file);
    unlink($file);

    expect([$first->allowed, $second->allowed, $third->allowed])->toBe([true, true, false])
        ->and($pool->marked)->toBe([true])
        ->and(substr_count($written, 'No se pudieron borrar los contadores caducados'))->toBe(1)
        ->and($written)->toContain($cause);
})->with([
    'prune da false' => [fn(): bool => false, 'el pool no pudo borrarlos todos'],
    'prune lanza' => [fn(): bool => throw new RuntimeException('disco roto'), 'disco roto'],
]);
