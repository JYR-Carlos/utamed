<?php

declare(strict_types=1);

namespace App\Models\External;

use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Cabecera de acta en Oracle (`REGISTRADURIA.REG_CAB_ACTA`).
 */
class RegCabActa extends IntranetWritableModel
{
    public const ACT_CODIGO_ACTA = 3;

    public const TABLA_DEFAULT = 'REGISTRADURIA.REG_CAB_ACTA';

    protected $primaryKey = 'CBA_ID';

    protected $casts = [
        'CBA_ID'             => 'integer',
        'ACT_CODIGO'         => 'integer',
        'CUR_CODIGO'         => 'integer',
        'CBA_FECHA_CREACION' => 'datetime',
        'CBA_FECHA_CIERRE'   => 'datetime',
        'CBA_USUARIO'        => 'integer',
    ];

    public function getTable(): string
    {
        return self::tablaDesdeConfig('services.intranet_actas.tabla_cabecera', self::TABLA_DEFAULT);
    }

    public function detalles(): HasMany
    {
        return $this->hasMany(RegDetActa::class, 'CBA_ID', 'CBA_ID');
    }

    public function historias(): HasMany
    {
        return $this->hasMany(RegHistoriaDenota::class, 'CBA_ID', 'CBA_ID');
    }

    public function estaCerrada(): bool
    {
        $cierre = $this->getAttribute('CBA_FECHA_CIERRE');

        return $cierre !== null && (! is_string($cierre) || trim($cierre) !== '');
    }

    /**
     * @return array<string, mixed>
     */
    public function toSnapshotArray(): array
    {
        return array_change_key_case($this->attributesToArray(), CASE_UPPER);
    }
}
