<?php

namespace App\Models;

use Carbon\Carbon;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $slug
 * @property string $app
 * @property string $name
 * @property bool $qr
 * @property string $otp
 * @property string $contents
 * @property DateTimeInterface $exp
 * @property bool $once
 * @property DateTimeInterface|null $opened_at
 */
final class SharedLink extends Model
{
    public $table = 'sharedlinks';
    public $incrementing = false;
    protected $primaryKey = 'slug';
    protected $keyType = 'string';
    protected $casts = [
        'qr' => 'boolean',
        'once' => 'boolean',
        'exp' => 'datetime',
        'opened_at' => 'datetime',
    ];
    public $dateFormat = 'Y-m-d H:i:s';
    public $timestamps = false;

    // Lo que se borra cuando el link deja de servir: contents puede llevar claves privadas.
    private const array WIPED = ['name' => '', 'contents' => '', 'otp' => ''];

    /**
     * Borra los datos de los links vencidos. La fila se queda un día más, para
     * que la aplicación que lo creó pueda preguntar si se abrió.
     */
    public static function cleanExpired(): void
    {
        $now = Carbon::now();

        self::query()->where('exp', '<=', $now->copy()->subDay()->format('Y-m-d H:i:s'))->delete();
        self::query()
            ->where('exp', '<=', $now->format('Y-m-d H:i:s'))
            ->where('contents', '<>', '')
            ->update(self::WIPED);
    }

    public function isUsed(): bool
    {
        return $this->once && $this->opened_at !== null;
    }

    /**
     * Anota la primera vez que se abre y, si es de un solo uso, borra sus datos de
     * la base. Devuelve false si ya no se puede abrir, porque otra petición lo usó
     * o lo anuló después de leerlo: la condición y el cambio van en la misma
     * consulta, así solo gana una.
     */
    public function markOpened(): bool
    {
        $changes = ['opened_at' => ($this->opened_at ?? Carbon::now())->format('Y-m-d H:i:s')];

        return self::query()
            ->where('slug', $this->slug)
            ->where('contents', '<>', '')
            ->update($this->once ? $changes + self::WIPED : $changes) === 1;
    }

    /**
     * Hace que el link venza ahora y borra sus datos. Si ya había vencido no cambia nada.
     */
    public function revoke(): void
    {
        $now = Carbon::now()->format('Y-m-d H:i:s');

        self::query()
            ->where('slug', $this->slug)
            ->where('exp', '>', $now)
            ->update(['exp' => $now] + self::WIPED);
        $this->refresh();
    }
}
