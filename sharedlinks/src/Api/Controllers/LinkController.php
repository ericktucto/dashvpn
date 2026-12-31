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
        ]);

        $now = Carbon::now();
        $exp = $now->copy()->addMinutes(15);

        $sharedLink = new SharedLink();
        $sharedLink->slug = bin2hex(random_bytes(16));
        $sharedLink->app = (string) $request->getAttribute('app');
        $sharedLink->name = (string) $data['name'];
        $sharedLink->contents = (string) $data['contents'];
        $sharedLink->qr = ($data['qr'] ?? false) === true;
        $sharedLink->otp = $this->generateOTP();
        $sharedLink->exp = $exp;

        try {
            // Los vencidos guardan claves privadas: no se quedan en la base.
            SharedLink::query()->where('exp', '<=', $now->format('Y-m-d H:i:s'))->delete();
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
}
