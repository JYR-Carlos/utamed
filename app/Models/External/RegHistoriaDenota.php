<?php

declare(strict_types=1);

namespace App\Models\External;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Trazabilidad histórica de notas en Oracle (`REGISTRADURIA.REG_HISTORIA_DENOTA`).
 */
class RegHistoriaDenota extends IntranetWritableModel
{
    public const TNA_CODIGO_FINAL = 4;

    public const THN_CODIGO_VIGENTE = 1;

    public const TABLA_DEFAULT = 'REGISTRADURIA.REG_HISTORIA_DENOTA';

    protected $primaryKey = 'HDN_ID';

    protected $casts = [
        'HDN_ID'      => 'integer',
        'INS_ID'      => 'integer',
        'CUR_CODIGO'  => 'integer',
        'CBA_ID'      => 'integer',
        'TNA_CODIGO'  => 'integer',
        'HDN_FECHA'   => 'datetime',
        'THN_CODIGO'  => 'integer',
        'HDN_NOTA'    => 'float',
        'HDN_USUARIO' => 'integer',
    ];

    public function getTable(): string
    {
        return self::tablaDesdeConfig('services.intranet_actas.writer.tabla_historia', self::TABLA_DEFAULT);
    }

    public function cabecera(): BelongsTo
    {
        return $this->belongsTo(RegCabActa::class, 'CBA_ID', 'CBA_ID');
    }

    public static function maximoHdnId(): int
    {
        return (int) (static::query()->max('HDN_ID') ?? 0);
    }
}
