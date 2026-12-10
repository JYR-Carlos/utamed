<?php

declare(strict_types=1);

namespace App\Services\Intranet;

use App\Contracts\Intranet\ActaExternaStatusChecker;
use App\DTOs\Intranet\EstadoActaExterna;
use App\Exceptions\Intranet\OracleActaUnavailableException;
use App\Models\Curso\Acta;
use App\Models\Curso\Componente;
use App\Models\Curso\Curso;
use App\Models\Curso\TipoComponente;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

class OracleActaExternaChecker implements ActaExternaStatusChecker
{
    public function consultarEstado(Curso $curso, ?Acta $acta = null): EstadoActaExterna
    {
        $acta ??= $curso->relationLoaded('acta')
            ? $curso->getRelation('acta')
            : $curso->acta()->first();

        $cbaIdOracle = $acta?->cba_id_oracle !== null ? (int) $acta->cba_id_oracle : null;
        $curCodigoOracle = $this->resolverCurCodigoOracle($curso, $acta);

        if ($cbaIdOracle === null && $curCodigoOracle === null) {
            return EstadoActaExterna::noEncontrada();
        }

        $connectionName = (string) config('services.intranet_actas.connection', 'oracle');
        $tabla = $this->validarIdentificadorSql(
            (string) config('services.intranet_actas.tabla_cabecera', 'REGISTRADURIA.REG_CAB_ACTA'),
            'tabla_cabecera',
        );

        try {
            $connection = DB::connection($connectionName);
            $row = null;

            if ($cbaIdOracle !== null) {
                $row = $connection->table($tabla)
                    ->where('CBA_ID', $cbaIdOracle)
                    ->first();
            }

            if ($row === null && $curCodigoOracle !== null) {
                $row = $connection->table($tabla)
                    ->where('CUR_CODIGO', $curCodigoOracle)
                    ->orderByRaw('CASE WHEN CBA_FECHA_CIERRE IS NOT NULL THEN 0 ELSE 1 END ASC')
                    ->orderByDesc('CBA_ID')
                    ->first();
            }

            if ($row === null) {
                return EstadoActaExterna::noEncontrada(
                    curCodigoOracle: $curCodigoOracle,
                    cbaIdOracle: $cbaIdOracle,
                );
            }

            // yajra/laravel-oci8 usa PDO::CASE_LOWER por defecto; normalizamos a MAYÚSCULAS.
            $cabecera = array_change_key_case((array) $row, CASE_UPPER);

            $cbaIdResuelto = $this->toNullableInt($cabecera['CBA_ID'] ?? null) ?? $cbaIdOracle;
            $curCodigoResuelto = $this->toNullableInt($cabecera['CUR_CODIGO'] ?? null) ?? $curCodigoOracle;

            $rawFechaCierre = $cabecera['CBA_FECHA_CIERRE'] ?? null;
            $firmadaEnIntranet = $this->tieneValorNoVacio($rawFechaCierre);
            $fechaFirmaExterna = $firmadaEnIntranet
                ? $this->parsearFechaOracle($rawFechaCierre, 'CBA_FECHA_CIERRE', (int) $curso->id_curso)
                : null;

            $registraduria = $this->evaluarEnvioARegistraduria(
                $connection,
                $cabecera,
                $cbaIdResuelto,
                $curCodigoResuelto,
                (int) $curso->id_curso,
            );

            return new EstadoActaExterna(
                existeEnOracle: true,
                cbaIdOracle: $cbaIdResuelto,
                curCodigoOracle: $curCodigoResuelto,
                firmadaEnIntranet: $firmadaEnIntranet,
                enviadaARegistraduria: $registraduria['enviada'],
                fechaFirmaExterna: $fechaFirmaExterna,
                fechaEnvioRegistraduria: $registraduria['fecha'],
                cabeceraRaw: $cabecera,
            );
        } catch (Throwable $e) {
            Log::error('[OracleActaExternaChecker] Error consultando estado de acta en Oracle', [
                'id_curso' => $curso->id_curso,
                'cba_id_oracle' => $cbaIdOracle,
                'cur_codigo_oracle' => $curCodigoOracle,
                'connection' => $connectionName,
                'tabla' => $tabla,
                'exception_class' => $e::class,
                'code' => $e->getCode(),
                'message' => $e->getMessage(),
            ]);

            throw new OracleActaUnavailableException(
                idCurso: (int) $curso->id_curso,
                cbaIdOracle: $cbaIdOracle,
                curCodigoOracle: $curCodigoOracle,
                previous: $e,
            );
        }
    }

    /**
     * Hook configurable para la condición "Enviada a Registraduría".
     *
     * @param array<string, mixed> $cabecera
     * @return array{enviada: bool, fecha: ?CarbonInterface}
     */
    protected function evaluarEnvioARegistraduria(
        ConnectionInterface $connection,
        array $cabecera,
        ?int $cbaId,
        ?int $curCodigo,
        int $idCurso = 0,
    ): array {
        $config = config('services.intranet_actas.registraduria', []);

        if (! ($config['enabled'] ?? false)) {
            return ['enviada' => false, 'fecha' => null];
        }

        $strategy = (string) ($config['strategy'] ?? 'column');

        if ($strategy === 'column') {
            return $this->evaluarPorColumna($cabecera, $config, $idCurso);
        }

        if ($strategy === 'table') {
            return $this->evaluarPorTabla($connection, $config, $cbaId, $curCodigo, $idCurso);
        }

        throw new InvalidArgumentException("Estrategia de verificación de Registraduría no soportada: {$strategy}");
    }

    /**
     * @param array<string, mixed> $cabecera
     * @param array<string, mixed> $config
     * @return array{enviada: bool, fecha: ?CarbonInterface}
     */
    private function evaluarPorColumna(array $cabecera, array $config, int $idCurso): array
    {
        $colFecha = $config['column_fecha'] ?? null;
        if (is_string($colFecha) && trim($colFecha) !== '') {
            $colFechaKey = strtoupper($this->validarIdentificadorSql($colFecha, 'column_fecha'));
            $valorFecha = $cabecera[$colFechaKey] ?? null;

            if ($this->tieneValorNoVacio($valorFecha)) {
                return [
                    'enviada' => true,
                    'fecha' => $this->parsearFechaOracle($valorFecha, $colFechaKey, $idCurso),
                ];
            }
        }

        $colFlag = $config['column_flag'] ?? null;
        if (is_string($colFlag) && trim($colFlag) !== '') {
            $colFlagKey = strtoupper($this->validarIdentificadorSql($colFlag, 'column_flag'));
            $valorFlag = $cabecera[$colFlagKey] ?? null;

            if ($this->tieneValorNoVacio($valorFlag)) {
                $normalizado = strtoupper(trim((string) $valorFlag));
                $valoresAceptados = array_map(
                    static fn (mixed $v): string => strtoupper(trim((string) $v)),
                    (array) ($config['flag_values'] ?? ['S', '1', 'E', 'ENVIADA']),
                );

                if (in_array($normalizado, $valoresAceptados, true)) {
                    return ['enviada' => true, 'fecha' => null];
                }
            }
        }

        return ['enviada' => false, 'fecha' => null];
    }

    /**
     * @param array<string, mixed> $config
     * @return array{enviada: bool, fecha: ?CarbonInterface}
     */
    private function evaluarPorTabla(
        ConnectionInterface $connection,
        array $config,
        ?int $cbaId,
        ?int $curCodigo,
        int $idCurso,
    ): array {
        $table = $config['table'] ?? null;
        if (! is_string($table) || trim($table) === '') {
            return ['enviada' => false, 'fecha' => null];
        }

        $tableValidada = $this->validarIdentificadorSql($table, 'registraduria.table');
        $fkColumn = strtoupper($this->validarIdentificadorSql(
            (string) ($config['table_fk_column'] ?? 'CBA_ID'),
            'registraduria.table_fk_column',
        ));

        $lookupValue = $fkColumn === 'CUR_CODIGO' ? $curCodigo : $cbaId;
        if ($lookupValue === null) {
            return ['enviada' => false, 'fecha' => null];
        }

        $row = $connection->table($tableValidada)
            ->where($fkColumn, $lookupValue)
            ->first();

        if ($row === null) {
            return ['enviada' => false, 'fecha' => null];
        }

        $registro = array_change_key_case((array) $row, CASE_UPPER);
        $fecha = null;

        $fechaColumn = $config['table_fecha_column'] ?? null;
        if (is_string($fechaColumn) && trim($fechaColumn) !== '') {
            $fechaKey = strtoupper($this->validarIdentificadorSql($fechaColumn, 'registraduria.table_fecha_column'));
            if ($this->tieneValorNoVacio($registro[$fechaKey] ?? null)) {
                $fecha = $this->parsearFechaOracle($registro[$fechaKey], $fechaKey, $idCurso);
            }
        }

        return ['enviada' => true, 'fecha' => $fecha];
    }

    private function resolverCurCodigoOracle(Curso $curso, ?Acta $acta): ?int
    {
        if ($acta?->cur_codigo_oracle !== null) {
            return (int) $acta->cur_codigo_oracle;
        }

        $curCodigoComponente = Componente::where('id_curso', $curso->id_curso)
            ->where('genera_acta', true)
            ->whereNotNull('intranet_cur_codigo')
            ->orderBy('id_componente')
            ->value('intranet_cur_codigo');

        if ($curCodigoComponente !== null) {
            return (int) $curCodigoComponente;
        }

        $principal = TipoComponente::getComponentePrincipal((int) $curso->id_curso);

        return $principal?->intranet_cur_codigo !== null
            ? (int) $principal->intranet_cur_codigo
            : null;
    }

    private function validarIdentificadorSql(string $identificador, string $campo): string
    {
        $limpio = trim($identificador);

        if ($limpio === '' || preg_match('/^[A-Z0-9_.]+$/i', $limpio) !== 1) {
            throw new InvalidArgumentException("Identificador SQL inválido en configuración '{$campo}': {$identificador}");
        }

        return $limpio;
    }

    private function tieneValorNoVacio(mixed $valor): bool
    {
        if ($valor === null) {
            return false;
        }

        if (is_string($valor)) {
            return trim($valor) !== '';
        }

        return true;
    }

    private function toNullableInt(mixed $valor): ?int
    {
        if (! $this->tieneValorNoVacio($valor)) {
            return null;
        }

        return (int) $valor;
    }

    private function parsearFechaOracle(mixed $valor, string $columna, int $idCurso): ?CarbonInterface
    {
        if ($valor instanceof CarbonInterface) {
            return $valor->toImmutable();
        }

        if ($valor instanceof \DateTimeInterface) {
            return CarbonImmutable::instance($valor);
        }

        $texto = trim((string) $valor);
        if ($texto === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($texto, config('app.timezone', 'America/Santiago'));
        } catch (Throwable $e) {
            Log::warning('[OracleActaExternaChecker] No se pudo parsear fecha Oracle; se conserva el estado de cierre.', [
                'id_curso' => $idCurso,
                'columna' => $columna,
                'valor' => $texto,
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }
}
