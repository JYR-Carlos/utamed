<?php

declare(strict_types=1);

namespace App\Models\External;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use PDO;
use RuntimeException;

/**
 * Correlativo de folios por período y tipo de documento (`REGISTRADURIA.REG_FOLIO_DCTO`).
 */
class RegFolioDcto extends IntranetWritableModel
{
    public const TDF_CODIGO_ACTA = 1;

    public const TABLA_DEFAULT = 'REGISTRADURIA.REG_FOLIO_DCTO';

    public const FUNCION_DEFAULT = 'REGISTRADURIA.F_OBTENERFOLIODOCTO';

    protected $primaryKey = 'PER_CODIGO';

    protected $casts = [
        'PER_CODIGO' => 'integer',
        'TDF_CODIGO' => 'integer',
        'RFD_FOLIO'  => 'integer',
        'RFD_FECHA'  => 'datetime',
    ];

    public function getTable(): string
    {
        return self::tablaDesdeConfig('services.intranet_actas.writer.tabla_folio', self::TABLA_DEFAULT);
    }

    public function periodo(): BelongsTo
    {
        return $this->belongsTo(DocPeriodo::class, 'PER_CODIGO', 'PER_CODIGO');
    }

    /**
     * Obtiene el siguiente folio (CBA_ID) usando `F_OBTENERFOLIODOCTO` vía PL/SQL
     * o operando directamente sobre `DOC_PERIODO` + `REG_FOLIO_DCTO` (entornos `_DESA`).
     */
    public static function obtenerSiguienteFolio(int $anio, int $semestre): int
    {
        $rawFuncion = config('services.intranet_actas.writer.funcion_folio', self::FUNCION_DEFAULT);
        $funcion = is_string($rawFuncion) && trim($rawFuncion) !== '' ? trim($rawFuncion) : null;

        if ($funcion !== null) {
            return self::obtenerPorFuncionPlSql($funcion, $anio, $semestre);
        }

        return self::incrementarEnTabla($anio, $semestre);
    }

    private static function obtenerPorFuncionPlSql(string $funcion, int $anio, int $semestre): int
    {
        if (preg_match('/^[A-Z0-9_.]+$/i', $funcion) !== 1) {
            throw new InvalidArgumentException("Identificador SQL inválido en 'writer.funcion_folio': {$funcion}");
        }

        $connection = DB::connection((string) config('services.intranet_actas.connection', self::DEFAULT_CONNECTION));

        if (method_exists($connection, 'executeFunction')) {
            $folio = (int) $connection->executeFunction($funcion, [
                'anio' => $anio,
                'sem'  => $semestre,
            ], PDO::PARAM_INT);
        } else {
            $row = $connection->selectOne("SELECT {$funcion}(?, ?) AS FOLIO FROM DUAL", [$anio, $semestre]);
            $data = $row !== null ? array_change_key_case((array) $row, CASE_UPPER) : [];
            $folio = (int) ($data['FOLIO'] ?? 0);
        }

        if ($folio <= 0) {
            throw new RuntimeException("La función Oracle {$funcion}({$anio}, {$semestre}) retornó un folio inválido.");
        }

        return $folio;
    }

    private static function incrementarEnTabla(int $anio, int $semestre): int
    {
        $periodo = DocPeriodo::query()
            ->where('PER_ANIO', $anio)
            ->where('SEM_CODIGO', $semestre)
            ->first();

        $perCodigo = (int) ($periodo?->PER_CODIGO ?? 0);
        if ($perCodigo <= 0) {
            $tablaPeriodo = (new DocPeriodo())->getTable();
            throw new RuntimeException("No existe período ({$anio}, semestre {$semestre}) en {$tablaPeriodo}.");
        }

        $actual = static::query()
            ->where('PER_CODIGO', $perCodigo)
            ->where('TDF_CODIGO', self::TDF_CODIGO_ACTA)
            ->lockForUpdate()
            ->first();

        if ($actual === null) {
            $nuevoFolio = (int) sprintf('%d%d0001', $anio, $semestre);
            static::create([
                'PER_CODIGO' => $perCodigo,
                'TDF_CODIGO' => self::TDF_CODIGO_ACTA,
                'RFD_FOLIO'  => $nuevoFolio,
                'RFD_FECHA'  => now(),
            ]);

            return $nuevoFolio;
        }

        $nuevoFolio = ((int) $actual->RFD_FOLIO) + 1;
        static::query()
            ->where('PER_CODIGO', $perCodigo)
            ->where('TDF_CODIGO', self::TDF_CODIGO_ACTA)
            ->update([
                'RFD_FOLIO' => $nuevoFolio,
                'RFD_FECHA' => now(),
            ]);

        return $nuevoFolio;
    }
}
