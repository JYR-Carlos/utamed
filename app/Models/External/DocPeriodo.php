<?php

declare(strict_types=1);

namespace App\Models\External;

/**
 * Período académico en Oracle (`DOCENCIA.DOC_PERIODO`, solo lectura).
 */
class DocPeriodo extends IntranetBaseModel
{
    public const TABLA_DEFAULT = 'DOCENCIA.DOC_PERIODO';

    protected $primaryKey = 'PER_CODIGO';

    protected $casts = [
        'PER_CODIGO' => 'integer',
        'SEM_CODIGO' => 'integer',
        'PER_ANIO'   => 'integer',
    ];

    public function getConnectionName(): string
    {
        return (string) config('services.intranet_actas.connection', IntranetWritableModel::DEFAULT_CONNECTION);
    }

    public function getTable(): string
    {
        $valor = trim((string) config('services.intranet_actas.writer.tabla_periodo', self::TABLA_DEFAULT));

        return $valor !== '' ? $valor : self::TABLA_DEFAULT;
    }
}
