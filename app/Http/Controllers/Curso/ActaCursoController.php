<?php

declare(strict_types=1);

namespace App\Http\Controllers\Curso;

use App\Http\Controllers\Controller;
use App\Jobs\Curso\RecalcularPreActaCursoJob;
use App\Models\Curso\Acta;
use App\Models\Curso\ActaEnvio;
use App\Models\Curso\ActaEventoLog;
use App\Models\Curso\Curso;
use App\Models\Curso\InscripcionCurso;
use App\Models\Usuario\Usuario;
use App\Services\Curso\ActaColaQueryService;
use App\Services\Curso\ActaEnvioService;
use App\Services\Intranet\OracleActaStatusService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;

/**
 * Controlador HTTP unificado para Pre-Actas y Emisión de Actas por Curso (`FEAT-05.3`).
 *
 * Atiende tanto las rutas `/docente/cursos/{curso}/acta...` como `/admin/cursos/{curso}/acta...`,
 * delegando la autorización en {@see \App\Policies\ActaPolicy} y la lógica de dominio en
 * {@see ActaEnvioService}, {@see OracleActaStatusService} y {@see Curso}.
 *
 * El armado de datos está separado en métodos protegidos (`buildShowPayload`, etc.) para que
 * en cuanto se agreguen las vistas Svelte/Inertia pueda devolverse `Inertia::render(...)`
 * o JSON reutilizando exactamente el mismo contrato.
 */
class ActaCursoController extends Controller
{
    public function __construct(
        private readonly ActaEnvioService $actaEnvioService,
        private readonly OracleActaStatusService $oracleStatusService,
        private readonly ActaColaQueryService $colaQueryService,
    ) {}

    /**
     * Lista el estado completo de la pre-acta del curso: cabecera, precondiciones,
     * tabla de inscritos, envíos (exitosos/fallidos), bitácora, cola del curso y permisos.
     *
     * Para navegación web/Inertia en `/docente/cursos/{curso}/acta` y `/admin/cursos/{curso}/acta`
     * renderiza `docente/Acta` o `admin/Acta`; en peticiones JSON puras (API/polling/tests)
     * devuelve `JsonResponse`.
     */
    public function show(Request $request, Curso $curso): JsonResponse|InertiaResponse
    {
        $this->authorize('view', [Acta::class, $curso]);

        /** @var Usuario $actor */
        $actor = $request->user();
        $limiteEventos = min(max((int) $request->integer('limite_eventos', 50), 1), 200);
        $payload = $this->buildShowPayload($curso, $actor, $limiteEventos);

        if (
            ($request->routeIs('docente.cursos.acta.show') || $request->routeIs('admin.cursos.acta.show'))
            && ($request->header('X-Inertia') || ! $request->expectsJson())
        ) {
            $vista = $request->routeIs('admin.cursos.acta.show') ? 'admin/Acta' : 'docente/Acta';

            return Inertia::render($vista, $payload);
        }

        return response()->json($payload);
    }

    /**
     * Encola un recálculo manual de la pre-acta del curso.
     */
    public function recalcular(Request $request, Curso $curso): JsonResponse
    {
        $this->authorize('recalcular', [Acta::class, $curso]);

        /** @var Usuario $actor */
        $actor = $request->user();

        RecalcularPreActaCursoJob::dispatch((int) $curso->id_curso, (int) $actor->id_usuario);

        return response()->json([
            'message'  => 'Recálculo de pre-acta encolado correctamente.',
            'id_curso' => (int) $curso->id_curso,
            'encolado' => true,
        ], 202);
    }

    /**
     * Rellena notas sumativas visibles y examen faltantes con 1.0 (`nota_cierre_automatica = true`).
     * Restringido a titulares firmantes del curso (y SuperAdmin `*` en representación).
     */
    public function rellenarMinimas(Request $request, Curso $curso): JsonResponse
    {
        $this->authorize('rellenarMinimas', [Acta::class, $curso]);

        $validated = $request->validate([
            'motivo' => ['nullable', 'string', 'max:500'],
        ]);

        /** @var Usuario $actor */
        $actor = $request->user();

        $resumen = $curso->rellenarNotasFaltantesConMinima($actor, $validated['motivo'] ?? null);

        return response()->json([
            'message'  => $resumen['total_rellenadas'] > 0
                ? 'Notas faltantes rellenadas con nota mínima (1.0).'
                : 'No había notas faltantes por rellenar.',
            'id_curso' => (int) $curso->id_curso,
            'resumen'  => $resumen,
        ]);
    }

    /**
     * Valida precondiciones, recalcula síncronamente y envía/reenvía el acta a Intranet/Oracle.
     * Excepciones de negocio (`422` ActaNoEnviableException, `423` CursoCerradoException,
     * `503` OracleActaUnavailableException) son renderizadas por `bootstrap/app.php`.
     */
    public function enviar(Request $request, Curso $curso): JsonResponse
    {
        $this->authorize('enviar', [Acta::class, $curso]);

        /** @var Usuario $actor */
        $actor = $request->user();

        $envio = $this->actaEnvioService->enviar($curso, $actor, $request->ip());
        $envio->loadMissing('actor');

        $curso->refresh();
        $acta = $curso->acta()->first();

        return response()->json([
            'message'        => $envio->version > 1
                ? "Acta reenviada correctamente (v{$envio->version})."
                : 'Acta enviada correctamente (v1).',
            'id_curso'       => (int) $curso->id_curso,
            'estado_acta'    => $curso->estado_acta,
            'version_actual' => (int) ($acta?->version_actual ?? $envio->version),
            'envio'          => $this->formatEnvio($envio),
        ]);
    }

    /**
     * Consulta en vivo el estado del acta en Oracle (`REG_CAB_ACTA`) y cierra el curso
     * atómicamente si detecta firma oficial externa. Idempotente en cursos ya cerrados.
     */
    public function verificarEstado(Request $request, Curso $curso): JsonResponse
    {
        $this->authorize('verificarEstadoExterno', [Acta::class, $curso]);

        /** @var Usuario $actor */
        $actor = $request->user();

        $estadoExterno = $this->oracleStatusService->sincronizarEstadoExterno($curso, $actor);
        $curso->refresh();
        $acta = $curso->acta()->first();

        return response()->json([
            'message'        => $estadoExterno->estaCerradaOficialmente()
                ? 'Se detectó cierre oficial en Intranet; el curso quedó cerrado.'
                : 'Estado externo verificado: el acta aún no se encuentra cerrada en Intranet.',
            'id_curso'       => (int) $curso->id_curso,
            'estado_externo' => $estadoExterno->toCacheArray(),
            'estado_local'   => [
                'estado_interno' => $curso->estado_interno,
                'estado_acta'    => $curso->estado_acta,
                'esta_cerrado'   => $curso->estaCerrado(),
                'fecha_cierre'   => $curso->fecha_cierre?->toIso8601String(),
                'acta'           => $this->formatActa($acta),
            ],
        ]);
    }

    /**
     * Construye el payload completo de vista/detalle de Pre-Acta.
     * Reutilizable directamente para futura renderización Inertia sin cambiar consultas.
     *
     * @return array<string, mixed>
     */
    protected function buildShowPayload(Curso $curso, Usuario $actor, int $limiteEventos = 50): array
    {
        $curso->loadMissing(['acta', 'asignacionPlan.asignatura']);

        $acta = $curso->acta;
        $precondiciones = $this->actaEnvioService->validarPrecondiciones($curso);

        $estudiantes = InscripcionCurso::with(['estudiante.usuario'])
            ->where('id_curso', $curso->id_curso)
            ->where('estado_inscripcion', 'INSCRITO')
            ->orderBy('id_estudiante')
            ->get()
            ->map(fn (InscripcionCurso $inscripcion): array => $this->formatEstudiante($inscripcion))
            ->values()
            ->all();

        $envios = ActaEnvio::with('actor')
            ->where('id_curso', $curso->id_curso)
            ->orderByDesc('version')
            ->orderByDesc('id_acta_envio')
            ->get()
            ->map(fn (ActaEnvio $envio): array => $this->formatEnvio($envio))
            ->values()
            ->all();

        $eventos = ActaEventoLog::with('actor')
            ->where('id_curso', $curso->id_curso)
            ->orderByDesc('fecha_evento')
            ->orderByDesc('id_acta_evento_log')
            ->limit($limiteEventos)
            ->get()
            ->map(fn (ActaEventoLog $evento): array => $this->formatEvento($evento))
            ->values()
            ->all();

        $asignatura = $curso->asignacionPlan?->asignatura;

        return [
            'curso' => [
                'id_curso'          => (int) $curso->id_curso,
                'cod_curso'         => $curso->cod_curso,
                'nombre'            => $curso->nombre,
                'etiqueta'          => $curso->etiqueta(),
                'letra_grupo'       => $curso->letra_grupo,
                'agno_real'         => $curso->agno_real,
                'semestre_real'     => $curso->semestre_real,
                'cod_asignatura'    => $asignatura?->cod_asignatura,
                'nombre_asignatura' => $asignatura?->nombre,
                'estado_interno'    => $curso->estado_interno,
                'estado_acta'       => $curso->estado_acta,
                'esta_cerrado'      => $curso->estaCerrado(),
                'fecha_cierre'      => $curso->fecha_cierre?->toIso8601String(),
            ],
            'acta'           => $this->formatActa($acta),
            'precondiciones' => $precondiciones,
            'estudiantes'    => $estudiantes,
            'envios'         => $envios,
            'eventos'        => $eventos,
            'cola'                    => $this->colaQueryService->estadoColaParaCurso((int) $curso->id_curso),
            'permisos'                => $this->buildPermisos($curso, $actor),
            'es_admin_representacion' => $curso->esEjecutadoPorAdmin($actor),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    protected function formatActa(?Acta $acta): ?array
    {
        if ($acta === null) {
            return null;
        }

        return [
            'id_acta'                           => (int) $acta->id_acta,
            'id_componente'                     => $acta->id_componente !== null ? (int) $acta->id_componente : null,
            'cba_id_oracle'                     => $acta->cba_id_oracle,
            'cur_codigo_oracle'                 => $acta->cur_codigo_oracle,
            'estado_acta'                       => $acta->estado_acta,
            'version_actual'                    => (int) ($acta->version_actual ?? 0),
            'hash_preacta_actual'               => $acta->hash_preacta_actual,
            'hash_ultimo_envio'                 => $acta->hash_ultimo_envio,
            'fecha_primer_envio'                => $acta->fecha_primer_envio?->toIso8601String(),
            'fecha_ultimo_envio'                => $acta->fecha_ultimo_envio?->toIso8601String(),
            'fecha_ultima_preacta'              => $acta->fecha_ultima_preacta?->toIso8601String(),
            'fecha_firma_externa'               => $acta->fecha_firma_externa?->toIso8601String(),
            'fecha_envio_registraduria'         => $acta->fecha_envio_registraduria?->toIso8601String(),
            'fecha_ultima_verificacion_externa' => $acta->fecha_ultima_verificacion_externa?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function formatEstudiante(InscripcionCurso $inscripcion): array
    {
        $usuario = $inscripcion->estudiante?->usuario;

        return [
            'id_inscripcion_curso'    => (int) $inscripcion->id_inscripcion_curso,
            'id_estudiante'           => (int) $inscripcion->id_estudiante,
            'rut'                     => $usuario?->rut,
            'nombre_completo'         => $usuario?->nombre_completo ?? "Estudiante #{$inscripcion->id_estudiante}",
            'promedio_parcial'        => $inscripcion->promedio_parcial !== null ? round((float) $inscripcion->promedio_parcial, 2) : null,
            'nota_presentacion'       => $inscripcion->nota_presentacion !== null ? round((float) $inscripcion->nota_presentacion, 1) : null,
            'nota_examen'             => $inscripcion->nota_examen !== null ? round((float) $inscripcion->nota_examen, 1) : null,
            'examen_anulado'          => (bool) $inscripcion->examen_anulado,
            'motivo_anulacion_examen' => $inscripcion->motivo_anulacion_examen,
            'porcentaje_asistencia'   => $inscripcion->porcentaje_asistencia !== null ? round((float) $inscripcion->porcentaje_asistencia, 2) : null,
            'promedio_final'          => $inscripcion->promedio_final !== null ? round((float) $inscripcion->promedio_final, 1) : null,
            'situacion_acta'          => $inscripcion->situacion_acta,
            'tiene_rojo_sumativo'     => (bool) $inscripcion->tiene_rojo_sumativo,
            'notas_pendientes_count'  => (int) ($inscripcion->notas_pendientes_count ?? 0),
            'fecha_calculo_preacta'   => $inscripcion->fecha_calculo_preacta !== null
                ? (string) $inscripcion->fecha_calculo_preacta
                : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function formatEnvio(ActaEnvio $envio): array
    {
        return [
            'id_acta_envio'           => (int) $envio->id_acta_envio,
            'version'                 => (int) $envio->version,
            'estado_envio'            => $envio->estado_envio,
            'cba_id_oracle'           => $envio->cba_id_oracle,
            'hash_contenido'          => $envio->hash_contenido,
            'enviado_por_admin'       => (bool) $envio->enviado_por_admin,
            'titulares_firmantes_ids' => $envio->titulares_firmantes_ids ?? [],
            'actor'                   => $envio->actor ? [
                'id_usuario'      => (int) $envio->actor->id_usuario,
                'nombre_completo' => $envio->actor->nombre_completo,
            ] : null,
            'fecha_envio'             => $envio->fecha_envio?->toIso8601String(),
            'error_detalle'           => $envio->error_detalle,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function formatEvento(ActaEventoLog $evento): array
    {
        return [
            'id_acta_evento_log'  => (int) $evento->id_acta_evento_log,
            'tipo_evento'         => $evento->tipo_evento,
            'estado_anterior'     => $evento->estado_anterior,
            'estado_nuevo'        => $evento->estado_nuevo,
            'ejecutado_por_admin' => (bool) $evento->ejecutado_por_admin,
            'mensaje'             => $evento->mensaje,
            'actor'               => $evento->actor ? [
                'id_usuario'      => (int) $evento->actor->id_usuario,
                'nombre_completo' => $evento->actor->nombre_completo,
            ] : null,
            'fecha_evento'        => $evento->fecha_evento?->toIso8601String(),
        ];
    }

    /**
     * @return array{
     *   puede_recalcular: bool,
     *   puede_rellenar_minimas: bool,
     *   puede_enviar: bool,
     *   puede_verificar_estado: bool
     * }
     */
    protected function buildPermisos(Curso $curso, Usuario $actor): array
    {
        $gate = Gate::forUser($actor);

        return [
            'puede_recalcular'       => $gate->allows('recalcular', [Acta::class, $curso]),
            'puede_rellenar_minimas' => $gate->allows('rellenarMinimas', [Acta::class, $curso]),
            'puede_enviar'           => $gate->allows('enviar', [Acta::class, $curso]),
            'puede_verificar_estado' => $gate->allows('verificarEstadoExterno', [Acta::class, $curso]),
        ];
    }
}
