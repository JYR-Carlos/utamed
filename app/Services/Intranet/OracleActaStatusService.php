<?php

declare(strict_types=1);

namespace App\Services\Intranet;

use App\Contracts\Intranet\ActaExternaStatusChecker;
use App\DTOs\Intranet\EstadoActaExterna;
use App\Enums\Curso\EstadoActa;
use App\Events\Curso\ActaFirmaExternaDetectada;
use App\Exceptions\Intranet\OracleActaUnavailableException;
use App\Models\Curso\Acta;
use App\Models\Curso\Componente;
use App\Models\Curso\Curso;
use App\Models\Curso\TipoComponente;
use App\Models\Usuario\Usuario;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OracleActaStatusService
{
    public function __construct(
        private readonly ActaExternaStatusChecker $checker,
    ) {}

    /**
     * Consulta en vivo el estado externo sin mutar PostgreSQL.
     *
     * @throws OracleActaUnavailableException
     */
    public function consultarEstado(Curso $curso): EstadoActaExterna
    {
        $acta = $curso->relationLoaded('acta')
            ? $curso->getRelation('acta')
            : $curso->acta()->first();

        return $this->checker->consultarEstado($curso, $acta);
    }

    /**
     * Consulta en vivo el estado externo en Oracle y sincroniza atómicamente
     * `curso.acta`, `curso.curso` y `curso.acta_evento_log`.
     *
     * - Si Oracle reporta cierre oficial (`estaCerradaOficialmente()`):
     *   persiste `FIRMADO_INTRANET` en `curso.acta`, cierra el curso vía
     *   `Curso::cerrarPorFirmaExterna()` y despacha `ActaFirmaExternaDetectada`
     *   tras el commit (`DB::afterCommit`).
     * - Si el curso ya estaba cerrado (`CERRADO` + `FIRMADO_INTRANET`), es
     *   estrictamente idempotente: no lanza `CursoCerradoException`, no duplica
     *   registros en `curso.acta_evento_log` ni vuelve a despachar el evento.
     * - Si Oracle falla, propaga `OracleActaUnavailableException` antes de abrir
     *   la transacción PostgreSQL (fail-safe).
     *
     * @throws OracleActaUnavailableException
     */
    public function sincronizarEstadoExterno(Curso $curso, ?Usuario $actor = null): EstadoActaExterna
    {
        // 1. Consulta en vivo FUERA de la transacción PG para no retener locks durante I/O Oracle.
        $estado = $this->consultarEstado($curso);

        $ahora = now();

        // 2. Sincronización atómica con bloqueo pesimista en orden fijo: curso -> acta.
        DB::transaction(function () use ($curso, $actor, $estado, $ahora): void {
            /** @var Curso $cursoLocked */
            $cursoLocked = Curso::whereKey($curso->id_curso)
                ->lockForUpdate()
                ->firstOrFail();

            /** @var Acta|null $actaLocked */
            $actaLocked = Acta::where('id_curso', $cursoLocked->id_curso)
                ->lockForUpdate()
                ->first();

            if ($actaLocked === null) {
                $actaLocked = $this->crearActaSiHayComponentePrincipal($cursoLocked, $estado);
            }

            // 2a. Persistir metadatos de verificación y caché en curso.acta (si existe)
            if ($actaLocked !== null) {
                $actaLocked->fecha_ultima_verificacion_externa = $ahora;
                $actaLocked->cabecera_oracle_cache = $estado->toCacheArray();

                if ($actaLocked->cba_id_oracle === null && $estado->cbaIdOracle !== null) {
                    $actaLocked->cba_id_oracle = $estado->cbaIdOracle;
                }

                if ($actaLocked->cur_codigo_oracle === null && $estado->curCodigoOracle !== null) {
                    $actaLocked->cur_codigo_oracle = $estado->curCodigoOracle;
                }

                if ($estado->estaCerradaOficialmente()) {
                    $actaLocked->estado_acta = EstadoActa::FIRMADO_INTRANET->value;

                    if ($estado->fechaFirmaExterna !== null && $actaLocked->fecha_firma_externa === null) {
                        $actaLocked->fecha_firma_externa = $estado->fechaFirmaExterna;
                    }

                    if ($estado->fechaEnvioRegistraduria !== null && $actaLocked->fecha_envio_registraduria === null) {
                        $actaLocked->fecha_envio_registraduria = $estado->fechaEnvioRegistraduria;
                    }
                }

                $actaLocked->save();
            }

            // 2b. Si el acta está cerrada oficialmente en Oracle, cerrar curso de forma idempotente
            if ($estado->estaCerradaOficialmente()) {
                $cerroAhora = $cursoLocked->cerrarPorFirmaExterna(
                    actor: $actor,
                    mensaje: $this->construirMensajeCierre($estado),
                    payload: $this->construirPayloadCierre($estado),
                    idActa: $actaLocked?->id_acta,
                );

                if ($cerroAhora) {
                    $evento = new ActaFirmaExternaDetectada(
                        idCurso: (int) $cursoLocked->id_curso,
                        cbaIdOracle: $estado->cbaIdOracle ?? $actaLocked?->cba_id_oracle,
                        fechaFirmaExterna: $estado->fechaFirmaExterna?->toIso8601String(),
                        fechaEnvioRegistraduria: $estado->fechaEnvioRegistraduria?->toIso8601String(),
                        idUsuarioActor: $actor?->id_usuario,
                    );

                    DB::afterCommit(static function () use ($evento): void {
                        event($evento);
                    });
                }
            }
        });

        // 3. Mantener coherente la instancia recibida por el llamador (ej. ActaEnvioService)
        $curso->refresh();
        $curso->unsetRelation('acta');

        return $estado;
    }

    private function crearActaSiHayComponentePrincipal(Curso $curso, EstadoActaExterna $estado): ?Acta
    {
        $componente = $this->resolverComponentePrincipal($curso);
        if ($componente === null) {
            Log::warning('[OracleActaStatusService] El curso no posee componentes; no es posible crear fila en curso.acta.', [
                'id_curso' => $curso->id_curso,
            ]);

            return null;
        }

        return Acta::create([
            'id_curso'          => $curso->id_curso,
            'id_componente'     => $componente->id_componente,
            'cba_id_oracle'     => $estado->cbaIdOracle,
            'cur_codigo_oracle' => $estado->curCodigoOracle ?? $componente->intranet_cur_codigo,
            'estado_acta'       => $curso->estadoActaEnum()->value,
            'version_actual'    => 0,
        ]);
    }

    private function resolverComponentePrincipal(Curso $curso): ?Componente
    {
        $principal = Componente::where('id_curso', $curso->id_curso)
            ->where('genera_acta', true)
            ->orderBy('id_componente')
            ->first();

        return $principal ?? TipoComponente::getComponentePrincipal((int) $curso->id_curso);
    }

    private function construirMensajeCierre(EstadoActaExterna $estado): string
    {
        if ($estado->firmadaEnIntranet && $estado->enviadaARegistraduria) {
            return 'Curso cerrado automáticamente al confirmar firma oficial en Intranet y envío a Registraduría.';
        }

        if ($estado->enviadaARegistraduria) {
            return 'Curso cerrado automáticamente al confirmar envío oficial del acta a Registraduría.';
        }

        return 'Curso cerrado automáticamente al confirmar firma/cierre oficial del acta en Intranet (REG_CAB_ACTA).';
    }

    /**
     * @return array<string, mixed>
     */
    private function construirPayloadCierre(EstadoActaExterna $estado): array
    {
        return [
            'origen'                    => 'ORACLE_REG_CAB_ACTA',
            'cba_id_oracle'             => $estado->cbaIdOracle,
            'cur_codigo_oracle'         => $estado->curCodigoOracle,
            'firmada_en_intranet'       => $estado->firmadaEnIntranet,
            'enviada_a_registraduria'   => $estado->enviadaARegistraduria,
            'fecha_firma_externa'       => $estado->fechaFirmaExterna?->toIso8601String(),
            'fecha_envio_registraduria' => $estado->fechaEnvioRegistraduria?->toIso8601String(),
        ];
    }
}
