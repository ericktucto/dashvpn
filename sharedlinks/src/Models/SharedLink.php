<?php

namespace App\Models;

use Carbon\Carbon;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Model;

/**
 * @property string $slug
 * @property string $app
 * @property string $name
 * @property bool $qr
 * @property string $otp
 * @property string $contents
 * @property DateTimeImmutable $exp
 */
final class SharedLink extends Model
{
    public $table = 'sharedlinks';
    public $incrementing = false;
    protected $primaryKey = 'slug';
    protected $keyType = 'string';
    protected $casts = ['qr' => 'boolean'];
    public $dateFormat = 'Y-m-d H:i:s';
    public $timestamps = false;
    public $dates = ['exp'];

    // Los vencidos guardan claves privadas: no se quedan en la base.
    public static function deleteExpired(): void
    {
        self::query()->where('exp', '<=', Carbon::now()->format('Y-m-d H:i:s'))->delete();
    }
}

