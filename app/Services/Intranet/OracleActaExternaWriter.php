<?php

declare(strict_types=1);

namespace App\Services\Intranet;

use App\Contracts\Intranet\ActaExternaWriter;
use App\DTOs\Intranet\PayloadEnvioActaExterna;
use App\DTOs\Intranet\ResultadoEnvioActaExterna;
use App\Exceptions\Intranet\OracleActaUnavailableException;
use App\Models\External\IntranetWritableModel;
use App\Models\External\RegCabActa;
use App\Models\External\RegDetActa;
use App\Models\External\RegFolioDcto;
use App\Models\External\RegHistoriaDenota;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Adaptador transaccional de escritura de actas hacia Oracle/Intranet (FEAT-05 Sub-bloque 4).
 *
 * Opera mediante modelos Eloquent externos ({@see RegCabActa}, {@see RegDetActa},
 * {@see RegHistoriaDenota}, {@see RegFolioDcto}) con los códigos oficiales de TI:
 * - v1: obtiene folio (`F_OBTENERFOLIODOCTO` o `DOC_PERIODO`/`REG_FOLIO_DCTO` en `_DESA`),
 *   crea cabecera abierta en `REG_CAB_ACTA`, detalle en `REG_DET_ACTA` e historia en `REG_HISTORIA_DENOTA`.
 * - v2+: verifica `CBA_FECHA_CIERRE IS NULL` sin modificar `REG_CAB_ACTA`, actualiza/inserta
 *   `REG_DET_ACTA` (sin DELETE para conservar retirados previos) e inserta nuevas trazas en `REG_HISTORIA_DENOTA`.
 */
class OracleActaExternaWriter implements ActaExternaWriter
{
    public const DRIVER_UNCONFIGURED = 'unconfigured';

    public const DRIVER_ORACLE = 'oracle';

    public const SERVER_IP = '146.83.111.155';

    private const CONFIG_SERVER_IP = 'services.intranet_actas.writer.server_ip';

    private const IP_MAX_LENGTH = 20;

    public function enviar(PayloadEnvioActaExterna $payload): ResultadoEnvioActaExterna
    {
        $this->validarPayload($payload);

        $connectionName = (string) config('services.intranet_actas.connection', IntranetWritableModel::DEFAULT_CONNECTION);
        $serverIp = $this->resolverIpServidor();
        $curCodigo = (int) $payload->curCodigoOracle;
        $rutTitular = (int) $payload->rutTitularSinDv();
        $esCreacion = $payload->esPrimerEnvio();

        try {
            return DB::connection($connectionName)->transaction(function () use (
                $payload,
                $serverIp,
                $curCodigo,
                $rutTitular,
                $esCreacion,
            ): ResultadoEnvioActaExterna {
                $ahora = now();

                if ($esCreacion) {
                    $cbaId = RegFolioDcto::obtenerSiguienteFolio((int) $payload->agnoReal, (int) $payload->semestreReal);

                    $cabecera = RegCabActa::create([
                        'CBA_ID'             => $cbaId,
                        'ACT_CODIGO'         => RegCabActa::ACT_CODIGO_ACTA,
                        'CUR_CODIGO'         => $curCodigo,
                        'CBA_FECHA_CREACION' => $ahora,
                        'CBA_IP'             => $serverIp,
                        'CBA_USUARIO'        => $rutTitular,
                    ]);
                } else {
                    $cbaId = (int) $payload->cbaIdOracle;

                    /** @var RegCabActa|null $cabecera */
                    $cabecera = RegCabActa::query()->lockForUpdate()->find($cbaId);

                    if ($cabecera === null) {
                        throw new RuntimeException("No existe cabecera {$this->nombreTablaCabecera()} con CBA_ID={$cbaId} para reenvío v{$payload->version}.");
                    }

                    if ($cabecera->estaCerrada()) {
                        throw new RuntimeException("El acta CBA_ID={$cbaId} ya registra CBA_FECHA_CIERRE en Oracle y no puede modificarse.");
                    }
                    // La cabecera no se modifica tras su creación (definición oficial TI).
                }

                $nextHdnId = RegHistoriaDenota::maximoHdnId();

                foreach ($payload->alumnos as $alumno) {
                    $insId = (int) $alumno['ins_id_oracle'];
                    $notaFinal = round((float) $alumno['promedio_final'], 1);

                    RegDetActa::guardarNota($cbaId, $curCodigo, $insId, $notaFinal);

                    $nextHdnId++;
                    RegHistoriaDenota::create([
                        'HDN_ID'      => $nextHdnId,
                        'INS_ID'      => $insId,
                        'CUR_CODIGO'  => $curCodigo,
                        'CBA_ID'      => $cbaId,
                        'TNA_CODIGO'  => RegHistoriaDenota::TNA_CODIGO_FINAL,
                        'HDN_FECHA'   => $ahora,
                        'THN_CODIGO'  => RegHistoriaDenota::THN_CODIGO_VIGENTE,
                        'HDN_NOTA'    => $notaFinal,
                        'HDN_IP'      => $serverIp,
                        'HDN_USUARIO' => $rutTitular,
                    ]);
                }

                return new ResultadoEnvioActaExterna(
                    cbaIdOracle: $cbaId,
                    esCreacion: $esCreacion,
                    cabeceraOracleSnapshot: $cabecera->toSnapshotArray(),
                    metadata: [
                        'version'          => $payload->version,
                        'alumnos_escritos' => count($payload->alumnos),
                    ],
                );
            });
        } catch (InvalidArgumentException|OracleActaUnavailableException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            if ($e instanceof \PDOException) {
                $this->logYRelanzarUnavailable($payload, $connectionName, $e);
            }

            throw $e;
        } catch (Throwable $e) {
            $this->logYRelanzarUnavailable($payload, $connectionName, $e);
        }
    }

    /**
     * Resuelve la IP para CBA_IP / HDN_IP (VARCHAR2(20)):
     * 1) Override explícito vía config/env (`ORACLE_ACTAS_SERVER_IP`)
     * 2) IP del servidor/dispositivo actual (`SERVER_ADDR`, `gethostbyname`, o `net_get_interfaces`)
     * 3) Fallback oficial hardcodeado (`146.83.111.155`)
     */
    public function resolverIpServidor(): string
    {
        $configIp = config(self::CONFIG_SERVER_IP);
        if (is_string($configIp)) {
            $limpia = trim($configIp);
            if ($limpia !== '' && strlen($limpia) <= self::IP_MAX_LENGTH && filter_var($limpia, FILTER_VALIDATE_IP) !== false) {
                return $limpia;
            }
        }

        $serverAddr = $_SERVER['SERVER_ADDR'] ?? null;
        if ($this->esIpv4Valida($serverAddr)) {
            return trim((string) $serverAddr);
        }

        $hostname = gethostname();
        if (is_string($hostname) && $hostname !== '') {
            $hostIp = gethostbyname($hostname);
            if ($this->esIpv4Valida($hostIp)) {
                return $hostIp;
            }
        }

        $ipInterfaz = $this->resolverIpDesdeInterfaces();

        return $ipInterfaz ?? self::SERVER_IP;
    }

    private function nombreTablaCabecera(): string
    {
        return (new RegCabActa())->getTable();
    }

    private function resolverIpDesdeInterfaces(): ?string
    {
        if (! function_exists('net_get_interfaces')) {
            return null;
        }

        $interfaces = net_get_interfaces();
        if (! is_array($interfaces)) {
            return null;
        }

        foreach ($interfaces as $interfaz) {
            foreach ($interfaz['unicast'] ?? [] as $unicast) {
                $direccion = $unicast['address'] ?? null;
                if ($this->esIpv4Valida($direccion)) {
                    return trim((string) $direccion);
                }
            }
        }

        return null;
    }

    private function esIpv4Valida(mixed $valor): bool
    {
        if (! is_string($valor)) {
            return false;
        }

        $limpia = trim($valor);

        return $limpia !== ''
            && strlen($limpia) <= self::IP_MAX_LENGTH
            && filter_var($limpia, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_RES_RANGE) !== false;
    }

    private function validarPayload(PayloadEnvioActaExterna $payload): void
    {
        if ($payload->curCodigoOracle === null || $payload->curCodigoOracle <= 0) {
            throw new InvalidArgumentException('curCodigoOracle es obligatorio para escribir el acta en Oracle.');
        }

        $rutSinDv = $payload->rutTitularSinDv();
        if ($rutSinDv === '' || ! ctype_digit($rutSinDv) || (int) $rutSinDv <= 0) {
            throw new InvalidArgumentException('rutTitularPrincipal es obligatorio y debe contener cuerpo numérico válido.');
        }

        if ($payload->alumnos === []) {
            throw new InvalidArgumentException('El payload de envío debe contener al menos un estudiante.');
        }

        if ($payload->esPrimerEnvio() && ($payload->agnoReal === null || $payload->agnoReal <= 0 || $payload->semestreReal === null || $payload->semestreReal <= 0)) {
            throw new InvalidArgumentException('agnoReal y semestreReal son obligatorios para obtener el folio en el primer envío (v1).');
        }

        foreach ($payload->alumnos as $alumno) {
            $insId = $alumno['ins_id_oracle'] ?? null;
            if (! is_numeric($insId) || (int) $insId <= 0) {
                $idEst = $alumno['id_estudiante'] ?? '?';
                throw new InvalidArgumentException("El estudiante #{$idEst} no posee ins_id_oracle válido para Oracle.");
            }
        }
    }

    private function logYRelanzarUnavailable(
        PayloadEnvioActaExterna $payload,
        string $connectionName,
        Throwable $e,
    ): never {
        Log::error('[OracleActaExternaWriter] Error escribiendo acta en Oracle', [
            'id_curso'          => $payload->idCurso,
            'cba_id_oracle'     => $payload->cbaIdOracle,
            'cur_codigo_oracle' => $payload->curCodigoOracle,
            'version'           => $payload->version,
            'connection'        => $connectionName,
            'exception_class'   => $e::class,
            'code'              => $e->getCode(),
            'message'           => $e->getMessage(),
        ]);

        throw new OracleActaUnavailableException(
            idCurso: $payload->idCurso,
            cbaIdOracle: $payload->cbaIdOracle,
            curCodigoOracle: $payload->curCodigoOracle,
            previous: $e,
        );
    }
}
