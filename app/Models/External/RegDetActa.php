<?php

declare(strict_types=1);

namespace App\Models\External;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Detalle de notas por alumno en Oracle (`REGISTRADURIA.REG_DET_ACTA`).
 */
class RegDetActa extends IntranetWritableModel
{
    public const TNA_CODIGO_FINAL = 4;

    public const THN_CODIGO_VIGENTE = 1;

    public const TABLA_DEFAULT = 'REGISTRADURIA.REG_DET_ACTA';

    protected $primaryKey = 'INS_ID';

    protected $casts = [
        'INS_ID'     => 'integer',
        'CUR_CODIGO' => 'integer',
        'CBA_ID'     => 'integer',
        'TNA_CODIGO' => 'integer',
        'THN_CODIGO' => 'integer',
        'DAC_NOTA'   => 'float',
    ];

    public function getTable(): string
    {
        return self::tablaDesdeConfig('services.intranet_actas.writer.tabla_detalle', self::TABLA_DEFAULT);
    }

    public function cabecera(): BelongsTo
    {
        return $this->belongsTo(RegCabActa::class, 'CBA_ID', 'CBA_ID');
    }

    public static function guardarNota(int $cbaId, int $curCodigo, int $insId, float $notaFinal): void
    {
        $datos = [
            'CUR_CODIGO' => $curCodigo,
            'TNA_CODIGO' => self::TNA_CODIGO_FINAL,
            'THN_CODIGO' => self::THN_CODIGO_VIGENTE,
            'DAC_NOTA'   => $notaFinal,
        ];

        $actualizadas = static::query()
            ->where('CBA_ID', $cbaId)
            ->where('INS_ID', $insId)
            ->update($datos);

        if ($actualizadas === 0) {
            static::create([
                'INS_ID' => $insId,
                'CBA_ID' => $cbaId,
            ] + $datos);
        }
    }
}
