<?php

namespace App\Api\Controllers;

use App\Models\SharedLink;
use Carbon\Carbon;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\QueryException;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Touch\Http\Request;
use Touch\Http\Response;
use Touch\Http\ValidationException;

final class LinkController
{
    private const int MAX_CONTENTS_BYTES = 256 * 1024;

    public function __construct(
        ConnectionResolverInterface $resolver,
    ) {
        SharedLink::setConnectionResolver($resolver);
    }

    protected function generateOTP(): string
    {
        return str_pad(
            (string) random_int(0, 999999),
            6,
            '0',
            STR_PAD_LEFT
        );
    }

    /**
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function store(
        Request $request
    ): ResponseInterface {
        $data = $request->validate([
            'name' => [
                'required',
                [
                    // Sirve como nombre del archivo que descarga el visitante.
                    fn(string $_field, mixed $value): bool => is_string($value)
                        && preg_match('/^(?!\.)[\p{L}\p{M}\p{N} ._-]{1,100}\z/u', $value) === 1,
                    'must have 1 to 100 letters, numbers, spaces, dots, _ or -, and not start with a dot',
                ],
            ],
            'contents' => [
                'required',
                [
                    fn(string $_field, mixed $value): bool => is_string($value)
                        && strlen($value) <= self::MAX_CONTENTS_BYTES,
                    'must be a text of up to 256 KB',
                ],
            ],
            'qr' => ['boolean'],
            'once' => ['boolean'],
        ]);
        // La regla `boolean` no mira los campos opcionales que llegan vacíos.
        foreach (['qr', 'once'] as $option) {
            if (($data[$option] ?? null) === '') {
                throw new ValidationException([$option => [ucfirst($option) . ' must be a boolean']]);
            }
        }

        $now = Carbon::now();
        $exp = $now->copy()->addMinutes(15);

        $sharedLink = new SharedLink();
        $sharedLink->slug = bin2hex(random_bytes(16));
        $sharedLink->app = (string) $request->getAttribute('app');
        $sharedLink->name = (string) $data['name'];
        $sharedLink->contents = (string) $data['contents'];
        $sharedLink->qr = ($data['qr'] ?? false) === true;
        $sharedLink->once = ($data['once'] ?? false) === true;
        $sharedLink->otp = $this->generateOTP();
        $sharedLink->exp = $exp;

        try {
            SharedLink::cleanExpired();
            $sharedLink->save();
        } catch (QueryException $e) {
            // El mensaje de QueryException lleva la consulta con sus datos (la clave
            // privada y el código) y acabaría en el log. Se deja solo el error de PDO
            // y no se encadena la original.
            throw new RuntimeException('No se pudo guardar el link: ' . (string) $e->getPrevious()?->getMessage());
        }

        return Response::json([
            'data' => [
                'slug' => $sharedLink->slug,
                'otp' => $sharedLink->otp,
                'exp' => $exp->toIso8601String(),
            ],
        ], 201);
    }

    /**
     * Dice a la aplicación que creó un link si alguien lo abrió. El slug va en el
     * cuerpo porque la firma cubre el cuerpo, no la ruta.
     *
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function status(
        Request $request
    ): ResponseInterface {
        $sharedLink = $this->findOwn($request);

        return $sharedLink === null ? $this->notFound() : $this->show($sharedLink);
    }

    /**
     * Anula un link de la aplicación. Como la firma no cubre la ruta, `revoke` evita
     * que se pueda anular con el cuerpo firmado para preguntar si se abrió.
     *
     * @psalm-suppress PossiblyUnusedMethod
     */
    public function revoke(
        Request $request
    ): ResponseInterface {
        $request->validate([
            'revoke' => [
                'required',
                [
                    fn(string $_field, mixed $value): bool => $value === true,
                    'must be true',
                ],
            ],
        ]);

        $sharedLink = $this->findOwn($request);
        if ($sharedLink === null) {
            return $this->notFound();
        }
        $sharedLink->revoke();

        return $this->show($sharedLink);
    }

    // El link del `slug` que llega en el cuerpo, solo si es de la aplicación que firma.
    private function findOwn(Request $request): ?SharedLink
    {
        $data = $request->validate([
            'slug' => [
                'required',
                [
                    fn(string $_field, mixed $value): bool => is_string($value),
                    'must be a text',
                ],
            ],
        ]);

        SharedLink::cleanExpired();

        return SharedLink::query()
            ->where('slug', (string) $data['slug'])
            ->where('app', (string) $request->getAttribute('app'))
            ->first();
    }

    // Un link de otra aplicación responde igual que uno que no existe.
    private function notFound(): ResponseInterface
    {
        return Response::json(['message' => 'Not Found'], 404);
    }

    private function show(SharedLink $sharedLink): ResponseInterface
    {
        return Response::json([
            'data' => [
                'slug' => $sharedLink->slug,
                'opened_at' => $sharedLink->opened_at?->format(DATE_ATOM),
                'exp' => $sharedLink->exp->format(DATE_ATOM),
            ],
        ]);
    }
}
