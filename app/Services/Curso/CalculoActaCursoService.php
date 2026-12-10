<?php

namespace App\Services\Curso;

use App\DTOs\Curso\ResultadoCalculoPreActa;
use App\Enums\Curso\EstadoActa;
use App\Enums\Curso\SituacionActa;
use App\Enums\DB\TipoActividad;
use App\Models\Agenda\Actividad;
use App\Models\Curso\Acta;
use App\Models\Curso\Componente;
use App\Models\Curso\Curso;
use App\Models\Curso\InscripcionCurso;
use App\Models\Curso\Programa;
use App\Models\Curso\TipoComponente;
use App\Models\Usuario\Usuario;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Motor determinístico de cálculo reglamentario de pre-actas de curso (Pilar 1).
 */
class CalculoActaCursoService
{
    public const PESO_PRESENTACION = 0.80;

    public const PESO_EXAMEN = 0.20;

    public const NOTA_APROBACION = 4.0;

    public const TOPE_NP_CON_ROJO = 3.9;

    public const UMBRAL_DERECHO_EXAMEN = 3.2;

    public const UMBRAL_APROBACION_EXAMEN = 4.2;

    public const ASISTENCIA_DEFAULT_CATEDRA = 0.0;

    public const ASISTENCIA_DEFAULT_PRACTICO = 70.0;

    public const MOTIVO_ANULACION_INASISTENCIA = 'REPROBADO_POR_INASISTENCIA';

    public const MOTIVO_ANULACION_NOTA_MINIMA = 'REPROBADO_POR_NOTA_MINIMA';

    public const MOTIVO_ANULACION_EXIMIDO = 'EXIMIDO_SIN_EXAMEN';

    public function __construct(
        private readonly ActaDigestBuilder $digestBuilder,
    ) {}

    /**
     * Redondeo reglamentario en doble paso (Art. 25).
     */
    public function redondearNota(float $valor): float
    {
        return round(round($valor, 2, PHP_ROUND_HALF_UP), 1, PHP_ROUND_HALF_UP);
    }

    /**
     * Normaliza nombres de tipo de componente eliminando tildes, espacios múltiples y pasando a mayúsculas.
     */
    public function normalizarTipoComponente(string $nombre): string
    {
        $limpio = preg_replace('/\s+/u', ' ', trim($nombre)) ?? trim($nombre);
        $mayus = mb_strtoupper($limpio, 'UTF-8');

        return strtr($mayus, [
            'Á' => 'A',
            'É' => 'E',
            'Í' => 'I',
            'Ó' => 'O',
            'Ú' => 'U',
            'Ü' => 'U',
            'Ñ' => 'N',
        ]);
    }

    /**
     * Evalúa de forma pura (sin BD) la situación reglamentaria de un estudiante.
     *
     * @param  array<int, array{
     *   id_componente: int,
     *   tipo: string,
     *   peso_aplicado: float,
     *   peso_normalizado: float,
     *   actividades: array<int, array{id_actividad: int, nombre: string, ponderacion: float, nota: ?float}>
     * }>  $datosComponente
     * @param  array<int, array{
     *   id_componente: int,
     *   tipo: string,
     *   presentes?: int,
     *   total_clases: int,
     *   porcentaje?: ?float,
     *   umbral_exigido: ?float,
     *   umbral_origen?: string
     * }>  $asistenciaPorComponente
     * @param  array<int, string>  $advertenciasCurso
     * @return array{
     *   pp: ?float,
     *   np: ?float,
     *   nota_examen: ?float,
     *   examen_anulado: bool,
     *   motivo_anulacion_examen: ?string,
     *   porcentaje_asistencia: ?float,
     *   pf: ?float,
     *   situacion: SituacionActa,
     *   tiene_rojo_sumativo: bool,
     *   notas_pendientes_count: int,
     *   detalle: array<string, mixed>
     * }
     */
    public function evaluarSituacionEstudiante(
        array $datosComponente,
        array $asistenciaPorComponente,
        ?float $notaExamen,
        array $advertenciasCurso = [],
        string $origenPesos = 'UNICO_COMPONENTE',
        ?int $idActividadExamen = null,
    ): array {
        $advertencias = array_values(array_unique($advertenciasCurso));

        // 1. Asistencia por componente (siempre se calcula, incluso si queda INCOMPLETO)
        [$porcentajeAsistencia, $repruebaInasistencia, $detalleAsistencia] = $this->evaluarAsistencia($asistenciaPorComponente);

        // 2. Sumativas visibles, pendientes y detección de rojos
        $notasPendientesCount = 0;
        $actividadesPendientes = [];
        $tieneRojoSumativo = false;
        $rojosActividadIds = [];
        $sumativasEvaluablesCount = 0;

        foreach ($datosComponente as $comp) {
            foreach ($comp['actividades'] as $act) {
                $sumativasEvaluablesCount++;
                $nota = $act['nota'];

                if ($nota === null) {
                    $notasPendientesCount++;
                    $actividadesPendientes[] = [
                        'id_actividad' => (int) $act['id_actividad'],
                        'nombre' => (string) $act['nombre'],
                        'id_componente' => (int) $comp['id_componente'],
                    ];
                } elseif ($nota < self::NOTA_APROBACION) {
                    $tieneRojoSumativo = true;
                    $rojosActividadIds[] = (int) $act['id_actividad'];
                }
            }
        }

        // Paso 0: Sumativas incompletas o curso sin sumativas visibles
        if ($sumativasEvaluablesCount === 0 || $notasPendientesCount > 0) {
            $detalleComponentes = $this->construirDetalleComponentesSinPromedios($datosComponente);

            return [
                'pp' => null,
                'np' => null,
                'nota_examen' => $notaExamen,
                'examen_anulado' => false,
                'motivo_anulacion_examen' => null,
                'porcentaje_asistencia' => $porcentajeAsistencia,
                'pf' => null,
                'situacion' => SituacionActa::INCOMPLETO,
                'tiene_rojo_sumativo' => $tieneRojoSumativo,
                'notas_pendientes_count' => $notasPendientesCount,
                'detalle' => $this->armarDetalleJson(
                    origenPesos: $sumativasEvaluablesCount === 0 ? 'SIN_SUMATIVAS' : $origenPesos,
                    pp: null,
                    np: null,
                    pf: null,
                    tieneRojoSumativo: $tieneRojoSumativo,
                    rojosActividadIds: $rojosActividadIds,
                    notasPendientesCount: $notasPendientesCount,
                    actividadesPendientes: $actividadesPendientes,
                    componentes: $detalleComponentes,
                    asistencia: $detalleAsistencia,
                    idActividadExamen: $idActividadExamen,
                    notaExamen: $notaExamen,
                    examenAnulado: false,
                    motivoAnulacion: null,
                    formulaAplicada: null,
                    advertencias: $advertencias,
                ),
            ];
        }

        // Paso 1: Promedio Parcial (PP), Regla del Rojo y Nota de Presentación (NP)
        [$pp, $detalleComponentes, $advertenciasProm] = $this->calcularPPyDetalle($datosComponente);
        $advertencias = array_values(array_unique([...$advertencias, ...$advertenciasProm]));
        $np = $tieneRojoSumativo ? min($pp, self::TOPE_NP_CON_ROJO) : $pp;

        // Paso 2 a 5: Árbol de decisión determinístico
        $examenAnulado = false;
        $motivoAnulacion = null;
        $formulaAplicada = null;

        if ($repruebaInasistencia) {
            $situacion = SituacionActa::REPROBADO_INASISTENCIA;
            $pf = min($pp, self::TOPE_NP_CON_ROJO);
            if ($notaExamen !== null) {
                $examenAnulado = true;
                $motivoAnulacion = self::MOTIVO_ANULACION_INASISTENCIA;
            }
        } elseif ($np < self::UMBRAL_DERECHO_EXAMEN) {
            $situacion = SituacionActa::REPROBADO_NOTA;
            $pf = $np;
            if ($notaExamen !== null) {
                $examenAnulado = true;
                $motivoAnulacion = self::MOTIVO_ANULACION_NOTA_MINIMA;
            }
        } elseif (! $tieneRojoSumativo && $np >= self::NOTA_APROBACION) {
            $situacion = SituacionActa::EXIMIDO;
            $pf = $np;
            if ($notaExamen !== null) {
                $examenAnulado = true;
                $motivoAnulacion = self::MOTIVO_ANULACION_EXIMIDO;
            }
        } elseif ($notaExamen === null) {
            $situacion = SituacionActa::A_EXAMEN;
            $pf = null;
        } elseif ($notaExamen < self::UMBRAL_APROBACION_EXAMEN) {
            $situacion = SituacionActa::REPROBADO_EXAMEN;
            $pf = $this->redondearNota(self::PESO_PRESENTACION * $np + self::PESO_EXAMEN * $notaExamen);
            $formulaAplicada = '0.8*NP+0.2*EX';
        } else {
            $situacion = SituacionActa::APROBADO_EXAMEN;
            $pf = $this->redondearNota(self::PESO_PRESENTACION * $pp + self::PESO_EXAMEN * $notaExamen);
            $formulaAplicada = '0.8*PP+0.2*EX';
        }

        return [
            'pp' => $pp,
            'np' => $np,
            'nota_examen' => $notaExamen,
            'examen_anulado' => $examenAnulado,
            'motivo_anulacion_examen' => $motivoAnulacion,
            'porcentaje_asistencia' => $porcentajeAsistencia,
            'pf' => $pf,
            'situacion' => $situacion,
            'tiene_rojo_sumativo' => $tieneRojoSumativo,
            'notas_pendientes_count' => 0,
            'detalle' => $this->armarDetalleJson(
                origenPesos: $origenPesos,
                pp: $pp,
                np: $np,
                pf: $pf,
                tieneRojoSumativo: $tieneRojoSumativo,
                rojosActividadIds: $rojosActividadIds,
                notasPendientesCount: 0,
                actividadesPendientes: [],
                componentes: $detalleComponentes,
                asistencia: $detalleAsistencia,
                idActividadExamen: $idActividadExamen,
                notaExamen: $notaExamen,
                examenAnulado: $examenAnulado,
                motivoAnulacion: $motivoAnulacion,
                formulaAplicada: $formulaAplicada,
                advertencias: $advertencias,
            ),
        ];
    }

    /**
     * Recalcula y persiste de forma transaccional y determinística la pre-acta completa de un curso.
     */
    public function recalcularParaCurso(Curso|int $curso, ?Usuario $actor = null): ResultadoCalculoPreActa
    {
        return DB::transaction(function () use ($curso, $actor): ResultadoCalculoPreActa {
            $idCurso = $curso instanceof Curso ? (int) $curso->id_curso : $curso;
            $ahora = now();

            /** @var Curso $cursoBloqueado */
            $cursoBloqueado = Curso::whereKey($idCurso)->lockForUpdate()->firstOrFail();
            $actaExistente = Acta::where('id_curso', $idCurso)->lockForUpdate()->first();

            if ($cursoBloqueado->estaCerrado()) {
                $estadoActual = $actaExistente?->estadoActaEnum() ?? $cursoBloqueado->estadoActaEnum();

                return new ResultadoCalculoPreActa(
                    acta: $actaExistente,
                    hashActual: $actaExistente?->hash_preacta_actual,
                    estadoAnterior: $estadoActual,
                    estadoNuevo: $estadoActual,
                    totalInscritos: 0,
                    incompletosCount: 0,
                    aExamenSinNotaCount: 0,
                    examenesAnulados: 0,
                    examenesRehabilitados: 0,
                    omitidoPorCursoCerrado: true,
                    cambioEstadoActa: false,
                    advertencias: ['CURSO_CERRADO_RECALCULO_OMITIDO'],
                );
            }

            $advertenciasCurso = [];

            // Paso 2: Componentes y creación/obtención de curso.acta
            $componentes = TipoComponente::ordenarCTL(
                Componente::where('id_curso', $idCurso)->with('tipoComponente')->get()
            );

            $componenteActa = $this->resolverComponenteActa($componentes, $advertenciasCurso);
            $acta = $this->obtenerOCrearActa($actaExistente, $cursoBloqueado, $componenteActa);
            $estadoAnterior = $acta?->estadoActaEnum() ?? $cursoBloqueado->estadoActaEnum();

            // Paso 3: Recolección en lote (sin N+1)
            $inscripciones = InscripcionCurso::where('id_curso', $idCurso)
                ->where('estado_inscripcion', 'INSCRITO')
                ->orderBy('id_estudiante')
                ->get();

            $estudiantesIds = $inscripciones->pluck('id_estudiante')->map(fn ($id) => (int) $id)->all();
            $componentesIds = $componentes->pluck('id_componente')->map(fn ($id) => (int) $id)->all();

            [$componentesPorEstudiante, $insIdsPorEstudiante] = $this->cargarInscripcionesComponentes(
                $inscripciones,
                $componentes,
                $componentesIds,
                $estudiantesIds
            );

            $pesosPrograma = $this->cargarPesosSeccionIX($idCurso, $advertenciasCurso);

            [$sumativasPorComponente, $actividadExamen] = $this->cargarActividades($componentesIds, $componenteActa);

            $notas = $this->cargarNotasEfectivas($sumativasPorComponente, $actividadExamen, $estudiantesIds);

            [$clasesPorComponente, $asistenciaPresentes] = $this->cargarAsistencias($componentesIds, $estudiantesIds);

            // Componentes evaluables = aquellos que tienen al menos 1 sumativa visible
            $componentesEvaluables = $componentes->filter(
                fn (Componente $c): bool => ($sumativasPorComponente[(int) $c->id_componente] ?? collect())->isNotEmpty()
            )->values();

            if ($componentesEvaluables->isEmpty()) {
                $advertenciasCurso[] = 'SIN_SUMATIVAS_VISIBLES';
            }

            // Paso 4 y 5: Evaluación y persistencia por estudiante
            $incompletosCount = 0;
            $aExamenSinNotaCount = 0;
            $examenesAnulados = 0;
            $examenesRehabilitados = 0;
            $filasDigest = [];

            foreach ($inscripciones as $inscripcion) {
                $idEstudiante = (int) $inscripcion->id_estudiante;
                $inscritoCompIds = array_keys($componentesPorEstudiante[$idEstudiante] ?? []);
                $usaSubconjunto = $inscritoCompIds !== [];

                $componentesAsistencia = $usaSubconjunto
                    ? $componentes->filter(fn (Componente $c): bool => in_array((int) $c->id_componente, $inscritoCompIds, true))
                    : $componentes;

                $componentesEvaluablesEst = $usaSubconjunto
                    ? $componentesEvaluables->filter(fn (Componente $c): bool => in_array((int) $c->id_componente, $inscritoCompIds, true))->values()
                    : $componentesEvaluables;

                [$pesosEfectivos, $origenPesos, $advPesos] = $this->resolverPesosEfectivos(
                    $componentesEvaluablesEst,
                    $pesosPrograma
                );

                $datosComponenteEst = $this->construirDatosComponenteEstudiante(
                    $componentesEvaluablesEst,
                    $pesosEfectivos,
                    $sumativasPorComponente,
                    $notas[$idEstudiante] ?? []
                );

                $asistenciaEst = $this->construirDatosAsistenciaEstudiante(
                    $componentesAsistencia,
                    $clasesPorComponente,
                    $asistenciaPresentes[$idEstudiante] ?? []
                );

                $notaExamen = $actividadExamen !== null
                    ? ($notas[$idEstudiante][(int) $actividadExamen->id_actividad] ?? null)
                    : null;

                $evaluacion = $this->evaluarSituacionEstudiante(
                    datosComponente: $datosComponenteEst,
                    asistenciaPorComponente: $asistenciaEst,
                    notaExamen: $notaExamen,
                    advertenciasCurso: array_values(array_unique([...$advertenciasCurso, ...$advPesos])),
                    origenPesos: $origenPesos,
                    idActividadExamen: $actividadExamen?->id_actividad !== null ? (int) $actividadExamen->id_actividad : null,
                );

                /** @var SituacionActa $situacion */
                $situacion = $evaluacion['situacion'];
                if ($situacion === SituacionActa::INCOMPLETO) {
                    $incompletosCount++;
                } elseif ($situacion === SituacionActa::A_EXAMEN) {
                    $aExamenSinNotaCount++;
                }

                // Detección de transición no destructiva de anulación / rehabilitación
                $examenAnuladoAnterior = (bool) $inscripcion->examen_anulado;
                $examenAnuladoNuevo = $evaluacion['examen_anulado'];
                $motivoAnulacion = $evaluacion['motivo_anulacion_examen'];

                if (! $examenAnuladoAnterior && $examenAnuladoNuevo && $notaExamen !== null) {
                    $examenesAnulados++;
                    $cursoBloqueado->registrarEventoActa(
                        tipoEvento: 'EXAMEN_ANULADO',
                        actor: $actor,
                        mensaje: "Examen anulado para estudiante #{$idEstudiante} ({$motivoAnulacion}).",
                        payload: [
                            'id_estudiante' => $idEstudiante,
                            'nota_examen' => $notaExamen,
                            'motivo' => $motivoAnulacion,
                            'situacion_acta' => $situacion->value,
                        ],
                        idActa: $acta?->id_acta,
                    );
                } elseif (
                    $examenAnuladoAnterior
                    && ! $examenAnuladoNuevo
                    && $notaExamen !== null
                    && in_array($situacion, [SituacionActa::APROBADO_EXAMEN, SituacionActa::REPROBADO_EXAMEN], true)
                ) {
                    $examenesRehabilitados++;
                    $cursoBloqueado->registrarEventoActa(
                        tipoEvento: 'EXAMEN_REHABILITADO',
                        actor: $actor,
                        mensaje: "Examen rehabilitado para estudiante #{$idEstudiante}.",
                        payload: [
                            'id_estudiante' => $idEstudiante,
                            'nota_examen' => $notaExamen,
                            'situacion_acta' => $situacion->value,
                            'promedio_final' => $evaluacion['pf'],
                        ],
                        idActa: $acta?->id_acta,
                    );
                }

                $inscripcion->fill([
                    'promedio_parcial' => $evaluacion['pp'],
                    'nota_presentacion' => $evaluacion['np'],
                    'nota_examen' => $notaExamen,
                    'examen_anulado' => $examenAnuladoNuevo,
                    'motivo_anulacion_examen' => $motivoAnulacion,
                    'porcentaje_asistencia' => $evaluacion['porcentaje_asistencia'],
                    'promedio_final' => $evaluacion['pf'],
                    'situacion_acta' => $situacion->value,
                    'tiene_rojo_sumativo' => $evaluacion['tiene_rojo_sumativo'],
                    'notas_pendientes_count' => $evaluacion['notas_pendientes_count'],
                    'detalle_calculo_acta' => $evaluacion['detalle'],
                    'fecha_calculo_preacta' => $ahora,
                ]);
                $inscripcion->saveQuietly();

                $filasDigest[] = [
                    'id_estudiante' => $idEstudiante,
                    'estado_inscripcion' => 'INSCRITO',
                    'pp' => $evaluacion['pp'],
                    'np' => $evaluacion['np'],
                    'nota_examen' => $notaExamen,
                    'examen_anulado' => $examenAnuladoNuevo,
                    'asistencia' => $evaluacion['porcentaje_asistencia'],
                    'pf' => $evaluacion['pf'],
                    'situacion' => $situacion->value,
                    'pendientes' => $evaluacion['notas_pendientes_count'],
                ];
            }

            // Paso 6: SHA-256, transición de estado_acta y sincronización curso.acta <-> curso.curso
            $hashActual = $this->digestBuilder->calcularHash($filasDigest, $insIdsPorEstudiante);
            $advertenciasFinales = array_values(array_unique($advertenciasCurso));

            if ($acta === null) {
                return new ResultadoCalculoPreActa(
                    acta: null,
                    hashActual: $hashActual,
                    estadoAnterior: $estadoAnterior,
                    estadoNuevo: $estadoAnterior,
                    totalInscritos: $inscripciones->count(),
                    incompletosCount: $incompletosCount,
                    aExamenSinNotaCount: $aExamenSinNotaCount,
                    examenesAnulados: $examenesAnulados,
                    examenesRehabilitados: $examenesRehabilitados,
                    omitidoPorCursoCerrado: false,
                    cambioEstadoActa: false,
                    advertencias: $advertenciasFinales,
                );
            }

            if ((int) $acta->version_actual === 0) {
                $estadoNuevo = EstadoActa::PREACTA_CALCULADA;
            } elseif ($hashActual !== $acta->hash_ultimo_envio) {
                $estadoNuevo = EstadoActa::DESACTUALIZADO;
            } else {
                $estadoNuevo = EstadoActa::ENVIADO;
            }

            $cambioEstadoActa = $estadoAnterior !== $estadoNuevo;

            $acta->fill([
                'hash_preacta_actual' => $hashActual,
                'fecha_ultima_preacta' => $ahora,
                'estado_acta' => $estadoNuevo->value,
                'cur_codigo_oracle' => $acta->cur_codigo_oracle ?? $componenteActa?->intranet_cur_codigo,
            ]);
            $acta->save();

            if ($cursoBloqueado->estadoActaEnum() !== $estadoNuevo) {
                Curso::whereKey($cursoBloqueado->id_curso)->update([
                    'estado_acta' => $estadoNuevo->value,
                    Curso::UPDATED_AT => $ahora,
                ]);
                $cursoBloqueado->forceFill(['estado_acta' => $estadoNuevo->value])
                    ->syncOriginalAttributes(['estado_acta']);
            }

            if ($estadoAnterior === EstadoActa::ENVIADO && $estadoNuevo === EstadoActa::DESACTUALIZADO) {
                $cursoBloqueado->registrarEventoActa(
                    tipoEvento: 'ACTA_DESACTUALIZADA',
                    actor: $actor,
                    estadoAnterior: $estadoAnterior->value,
                    estadoNuevo: $estadoNuevo->value,
                    mensaje: 'La pre-acta difiere del último envío registrado en Intranet/Oracle.',
                    payload: [
                        'hash_ultimo_envio' => $acta->hash_ultimo_envio,
                        'hash_preacta_actual' => $hashActual,
                        'version_actual' => (int) $acta->version_actual,
                    ],
                    idActa: $acta->id_acta,
                );
            }

            return new ResultadoCalculoPreActa(
                acta: $acta,
                hashActual: $hashActual,
                estadoAnterior: $estadoAnterior,
                estadoNuevo: $estadoNuevo,
                totalInscritos: $inscripciones->count(),
                incompletosCount: $incompletosCount,
                aExamenSinNotaCount: $aExamenSinNotaCount,
                examenesAnulados: $examenesAnulados,
                examenesRehabilitados: $examenesRehabilitados,
                omitidoPorCursoCerrado: false,
                cambioEstadoActa: $cambioEstadoActa,
                advertencias: $advertenciasFinales,
            );
        });
    }

    /**
     * @param  Collection<int, Componente>  $componentes
     * @param  array<int, string>  $advertenciasCurso
     */
    private function resolverComponenteActa(Collection $componentes, array &$advertenciasCurso): ?Componente
    {
        if ($componentes->isEmpty()) {
            $advertenciasCurso[] = 'CURSO_SIN_COMPONENTES';

            return null;
        }

        $oficial = $componentes->first(fn (Componente $c): bool => (bool) $c->genera_acta);
        if ($oficial !== null) {
            return $oficial;
        }

        $advertenciasCurso[] = 'COMPONENTE_GENERA_ACTA_NO_MARCADO_FALLBACK_CTL';

        return $componentes->first();
    }

    private function obtenerOCrearActa(?Acta $actaExistente, Curso $cursoBloqueado, ?Componente $componenteActa): ?Acta
    {
        if ($actaExistente !== null) {
            return $actaExistente;
        }

        if ($componenteActa === null) {
            return null;
        }

        return Acta::create([
            'id_curso' => $cursoBloqueado->id_curso,
            'id_componente' => $componenteActa->id_componente,
            'cur_codigo_oracle' => $componenteActa->intranet_cur_codigo,
            'estado_acta' => $cursoBloqueado->estadoActaEnum()->value,
            'version_actual' => 0,
        ]);
    }

    /**
     * @param  Collection<int, InscripcionCurso>  $inscripciones
     * @param  Collection<int, Componente>  $componentes
     * @param  array<int, int>  $componentesIds
     * @param  array<int, int>  $estudiantesIds
     * @return array{0: array<int, array<int, int>>, 1: array<int, ?int>}
     */
    private function cargarInscripcionesComponentes(
        Collection $inscripciones,
        Collection $componentes,
        array $componentesIds,
        array $estudiantesIds,
    ): array {
        $componentesPorEstudiante = [];
        $codigosPorEstudiante = [];

        if ($componentesIds !== [] && $estudiantesIds !== []) {
            $filas = DB::table('curso.inscripcion_componente')
                ->whereIn('id_componente', $componentesIds)
                ->whereIn('id_estudiante', $estudiantesIds)
                ->get(['id_inscripcion_componente', 'id_estudiante', 'id_componente', 'cod_inscripcion_curso_uta']);

            foreach ($filas as $fila) {
                $idEst = (int) $fila->id_estudiante;
                $idComp = (int) $fila->id_componente;
                $componentesPorEstudiante[$idEst][$idComp] = (int) $fila->id_inscripcion_componente;

                if ($fila->cod_inscripcion_curso_uta !== null && is_numeric($fila->cod_inscripcion_curso_uta) && (int) $fila->cod_inscripcion_curso_uta > 0) {
                    $codigosPorEstudiante[$idEst][$idComp] = (int) $fila->cod_inscripcion_curso_uta;
                }
            }
        }

        $ordenComponentesIds = $componentes
            ->sortByDesc(fn (Componente $c): int => $c->genera_acta ? 1 : 0)
            ->pluck('id_componente')
            ->map(fn ($id) => (int) $id)
            ->all();

        $insIdsPorEstudiante = [];
        foreach ($inscripciones as $inscripcion) {
            $idEst = (int) $inscripcion->id_estudiante;
            $insId = null;

            foreach ($ordenComponentesIds as $idComp) {
                if (isset($codigosPorEstudiante[$idEst][$idComp])) {
                    $insId = $codigosPorEstudiante[$idEst][$idComp];
                    break;
                }
            }

            if ($insId === null && $inscripcion->cod_inscripcion_uta !== null && is_numeric($inscripcion->cod_inscripcion_uta) && (int) $inscripcion->cod_inscripcion_uta > 0) {
                $insId = (int) $inscripcion->cod_inscripcion_uta;
            }

            $insIdsPorEstudiante[$idEst] = $insId;
        }

        return [$componentesPorEstudiante, $insIdsPorEstudiante];
    }

    /**
     * @param  array<int, string>  $advertenciasCurso
     * @return array<string, float>
     */
    public function cargarPesosSeccionIX(int $idCurso, array &$advertenciasCurso = []): array
    {
        $programa = Programa::where('id_curso', $idCurso)
            ->where('es_actual', true)
            ->orderByRaw("CASE estado
                WHEN 'APROBADO' THEN 0
                WHEN 'PUBLICADO' THEN 1
                WHEN 'COMPLETO' THEN 2
                WHEN 'BASICO_COMPLETO' THEN 3
                ELSE 4
            END")
            ->orderByDesc('version_programa')
            ->first();

        if ($programa === null) {
            $programa = Programa::where('id_curso', $idCurso)
                ->orderByDesc('version_programa')
                ->first();
        }

        if ($programa === null || ! is_array($programa->data_syllabus)) {
            return [];
        }

        try {
            $seccionIX = $programa->getSecciones()->seccionIX();
        } catch (\Throwable) {
            $advertenciasCurso[] = 'SYLLABUS_SECCION_IX_INVALIDA';

            return [];
        }

        if ($seccionIX === null) {
            return [];
        }

        $pesos = [];
        foreach ($seccionIX->tablaComponentes as $item) {
            $clave = $this->normalizarTipoComponente($item->componente);
            if ($clave !== '') {
                $pesos[$clave] = (float) $item->porcentaje;
            }
        }

        return $pesos;
    }

    /**
     * @param  array<int, int>  $componentesIds
     * @return array{0: array<int, Collection<int, Actividad>>, 1: ?Actividad}
     */
    private function cargarActividades(array $componentesIds, ?Componente $componenteActa): array
    {
        if ($componentesIds === []) {
            return [[], null];
        }

        $actividades = Actividad::whereIn('id_componente', $componentesIds)
            ->where(function ($q): void {
                $q->where(function ($sq): void {
                    $sq->where('tipo_actividad', TipoActividad::SUMATIVA->value)
                        ->where('visible', true);
                })->orWhere('tipo_actividad', TipoActividad::EXAMEN->value);
            })
            ->orderBy('id_actividad')
            ->get();

        $sumativasPorComponente = [];
        $examenes = collect();

        foreach ($actividades as $actividad) {
            if ($actividad->esExamen()) {
                $examenes->push($actividad);
            } else {
                $idComp = (int) $actividad->id_componente;
                $sumativasPorComponente[$idComp] ??= collect();
                $sumativasPorComponente[$idComp]->push($actividad);
            }
        }

        $actividadExamen = $componenteActa !== null
            ? $examenes->first(fn (Actividad $a): bool => (int) $a->id_componente === (int) $componenteActa->id_componente)
            : null;
        $actividadExamen ??= $examenes->first();

        return [$sumativasPorComponente, $actividadExamen];
    }

    /**
     * @param  array<int, Collection<int, Actividad>>  $sumativasPorComponente
     * @param  array<int, int>  $estudiantesIds
     * @return array<int, array<int, float>>
     */
    private function cargarNotasEfectivas(
        array $sumativasPorComponente,
        ?Actividad $actividadExamen,
        array $estudiantesIds,
    ): array {
        if ($estudiantesIds === []) {
            return [];
        }

        $idsActividades = [];
        foreach ($sumativasPorComponente as $coleccion) {
            foreach ($coleccion as $actividad) {
                $idsActividades[] = (int) $actividad->id_actividad;
            }
        }
        if ($actividadExamen !== null) {
            $idsActividades[] = (int) $actividadExamen->id_actividad;
        }

        if ($idsActividades === []) {
            return [];
        }

        $filas = DB::table('agenda.integrante_grupo as ig')
            ->join('agenda.actividad_asignada_grupo as aag', 'aag.id_actividad_asignada_grupo', '=', 'ig.id_actividad_asignada_grupo')
            ->whereIn('aag.id_actividad', $idsActividades)
            ->whereIn('ig.id_estudiante', $estudiantesIds)
            ->orderBy('ig.id_asignado_actividad')
            ->get([
                'ig.id_estudiante',
                'aag.id_actividad',
                'ig.nota_individual',
                'ig.diferencia_decimas',
                'aag.nota as nota_grupal',
            ]);

        $notas = [];
        foreach ($filas as $fila) {
            if ($fila->nota_individual !== null) {
                $notaEfectiva = (float) $fila->nota_individual;
            } elseif ($fila->nota_grupal !== null) {
                $notaEfectiva = $fila->diferencia_decimas !== null
                    ? round(max(1.0, min(7.0, (float) $fila->nota_grupal + (float) $fila->diferencia_decimas)), 1, PHP_ROUND_HALF_UP)
                    : (float) $fila->nota_grupal;
            } else {
                $notaEfectiva = null;
            }

            if ($notaEfectiva !== null) {
                $notas[(int) $fila->id_estudiante][(int) $fila->id_actividad] = $notaEfectiva;
            }
        }

        return $notas;
    }

    /**
     * @param  array<int, int>  $componentesIds
     * @param  array<int, int>  $estudiantesIds
     * @return array{0: array<int, int>, 1: array<int, array<int, int>>}
     */
    private function cargarAsistencias(array $componentesIds, array $estudiantesIds): array
    {
        if ($componentesIds === []) {
            return [[], []];
        }

        $clasesPorComponente = DB::table('curso.clase')
            ->whereIn('id_componente', $componentesIds)
            ->groupBy('id_componente')
            ->selectRaw('id_componente, COUNT(*) as total_clases')
            ->pluck('total_clases', 'id_componente')
            ->map(fn ($v): int => (int) $v)
            ->all();

        $asistenciaPresentes = [];
        if ($estudiantesIds !== []) {
            $filasAsist = DB::table('curso.asistencia as a')
                ->join('curso.inscripcion_componente as ic', 'ic.id_inscripcion_componente', '=', 'a.id_inscripcion_componente')
                ->join('curso.clase as cl', 'cl.id_clase', '=', 'a.id_clase')
                ->whereIn('cl.id_componente', $componentesIds)
                ->whereIn('ic.id_estudiante', $estudiantesIds)
                ->groupBy('ic.id_estudiante', 'cl.id_componente')
                ->selectRaw('ic.id_estudiante, cl.id_componente, COUNT(*) FILTER (WHERE a.esta_presente) as presentes')
                ->get();

            foreach ($filasAsist as $fila) {
                $asistenciaPresentes[(int) $fila->id_estudiante][(int) $fila->id_componente] = (int) $fila->presentes;
            }
        }

        return [$clasesPorComponente, $asistenciaPresentes];
    }

    /**
     * @param  Collection<int, Componente>  $componentesEvaluables
     * @param  array<string, float>  $pesosPrograma
     * @return array{0: array<int, array{aplicado: float, normalizado: float}>, 1: string, 2: array<int, string>}
     */
    private function resolverPesosEfectivos(Collection $componentesEvaluables, array $pesosPrograma): array
    {
        $cantidad = $componentesEvaluables->count();
        if ($cantidad === 0) {
            return [[], 'SIN_SUMATIVAS', []];
        }

        if ($cantidad === 1) {
            $unico = $componentesEvaluables->first();

            return [
                [(int) $unico->id_componente => ['aplicado' => 100.0, 'normalizado' => 1.0]],
                'UNICO_COMPONENTE',
                [],
            ];
        }

        $advertencias = [];
        $pesosBrutos = [];
        $todosPresentes = true;

        foreach ($componentesEvaluables as $componente) {
            $clave = $this->normalizarTipoComponente($componente->tipoComponente?->tipo ?? '');
            $peso = $pesosPrograma[$clave] ?? null;
            if ($peso === null || $peso <= 0.0) {
                $todosPresentes = false;
                break;
            }
            $pesosBrutos[(int) $componente->id_componente] = $peso;
        }

        if ($todosPresentes) {
            $suma = array_sum($pesosBrutos);
            $requiereNormalizacion = abs($suma - 100.0) >= 0.01;
            if ($requiereNormalizacion) {
                $advertencias[] = 'PESOS_SYLLABUS_NO_SUMAN_100';
            }

            $resultado = [];
            foreach ($pesosBrutos as $idComp => $peso) {
                $resultado[$idComp] = [
                    'aplicado' => round($peso, 4),
                    'normalizado' => $peso / $suma,
                ];
            }

            return [
                $resultado,
                $requiereNormalizacion ? 'SECCION_IX_NORMALIZADO' : 'SECCION_IX',
                $advertencias,
            ];
        }

        $advertencias[] = $pesosPrograma === []
            ? 'SIN_PESOS_SYLLABUS_FALLBACK_EQUITATIVO'
            : 'PESOS_SYLLABUS_INCOMPLETOS_FALLBACK';

        $pesoEquitativo = 100.0 / $cantidad;
        $normEquitativo = 1.0 / $cantidad;
        $resultado = [];
        foreach ($componentesEvaluables as $componente) {
            $resultado[(int) $componente->id_componente] = [
                'aplicado' => round($pesoEquitativo, 4),
                'normalizado' => $normEquitativo,
            ];
        }

        return [$resultado, 'FALLBACK_EQUITATIVO', $advertencias];
    }

    /**
     * @param  Collection<int, Componente>  $componentesEvaluables
     * @param  array<int, array{aplicado: float, normalizado: float}>  $pesosEfectivos
     * @param  array<int, Collection<int, Actividad>>  $sumativasPorComponente
     * @param  array<int, float>  $notasEstudiante
     * @return array<int, array{
     *   id_componente: int,
     *   tipo: string,
     *   peso_aplicado: float,
     *   peso_normalizado: float,
     *   actividades: array<int, array{id_actividad: int, nombre: string, ponderacion: float, nota: ?float}>
     * }>
     */
    private function construirDatosComponenteEstudiante(
        Collection $componentesEvaluables,
        array $pesosEfectivos,
        array $sumativasPorComponente,
        array $notasEstudiante,
    ): array {
        $datos = [];

        foreach ($componentesEvaluables as $componente) {
            $idComp = (int) $componente->id_componente;
            $actividades = [];

            foreach ($sumativasPorComponente[$idComp] ?? collect() as $actividad) {
                $idAct = (int) $actividad->id_actividad;
                $actividades[] = [
                    'id_actividad' => $idAct,
                    'nombre' => (string) $actividad->nombre,
                    'ponderacion' => (float) $actividad->ponderacion,
                    'nota' => $notasEstudiante[$idAct] ?? null,
                ];
            }

            $datos[] = [
                'id_componente' => $idComp,
                'tipo' => (string) ($componente->tipoComponente?->tipo ?? ''),
                'peso_aplicado' => $pesosEfectivos[$idComp]['aplicado'] ?? 0.0,
                'peso_normalizado' => $pesosEfectivos[$idComp]['normalizado'] ?? 0.0,
                'actividades' => $actividades,
            ];
        }

        return $datos;
    }

    /**
     * @param  Collection<int, Componente>  $componentesAsistencia
     * @param  array<int, int>  $clasesPorComponente
     * @param  array<int, int>  $presentesEstudiante
     * @return array<int, array{
     *   id_componente: int,
     *   tipo: string,
     *   presentes: int,
     *   total_clases: int,
     *   umbral_exigido: ?float,
     *   umbral_origen: string
     * }>
     */
    private function construirDatosAsistenciaEstudiante(
        Collection $componentesAsistencia,
        array $clasesPorComponente,
        array $presentesEstudiante,
    ): array {
        $datos = [];

        foreach ($componentesAsistencia as $componente) {
            $idComp = (int) $componente->id_componente;
            $tipoNombre = (string) ($componente->tipoComponente?->tipo ?? '');
            $esCatedra = $this->normalizarTipoComponente($tipoNombre) === 'CATEDRA';

            if ($componente->porcentaje_asistencia_obligatoria !== null) {
                $umbral = (float) $componente->porcentaje_asistencia_obligatoria;
                $umbralOrigen = 'COMPONENTE';
            } else {
                $umbral = $esCatedra ? self::ASISTENCIA_DEFAULT_CATEDRA : self::ASISTENCIA_DEFAULT_PRACTICO;
                $umbralOrigen = $esCatedra ? 'FALLBACK_CATEDRA' : 'FALLBACK_PRACTICO';
            }

            $datos[] = [
                'id_componente' => $idComp,
                'tipo' => $tipoNombre,
                'presentes' => $presentesEstudiante[$idComp] ?? 0,
                'total_clases' => $clasesPorComponente[$idComp] ?? 0,
                'umbral_exigido' => $umbral,
                'umbral_origen' => $umbralOrigen,
            ];
        }

        return $datos;
    }

    /**
     * @param  array<int, array<string, mixed>>  $asistenciaPorComponente
     * @return array{0: ?float, 1: bool, 2: array<int, array<string, mixed>>}
     */
    private function evaluarAsistencia(array $asistenciaPorComponente): array
    {
        $reprueba = false;
        $detalle = [];
        $pctConExigencia = [];
        $pctInformativos = [];

        foreach ($asistenciaPorComponente as $item) {
            $tipo = (string) ($item['tipo'] ?? '');
            $esCatedra = $this->normalizarTipoComponente($tipo) === 'CATEDRA';

            if (array_key_exists('umbral_exigido', $item) && $item['umbral_exigido'] !== null) {
                $umbral = (float) $item['umbral_exigido'];
                $umbralOrigen = (string) ($item['umbral_origen'] ?? 'COMPONENTE');
            } else {
                $umbral = $esCatedra ? self::ASISTENCIA_DEFAULT_CATEDRA : self::ASISTENCIA_DEFAULT_PRACTICO;
                $umbralOrigen = $esCatedra ? 'FALLBACK_CATEDRA' : 'FALLBACK_PRACTICO';
            }

            $totalClases = (int) ($item['total_clases'] ?? 0);
            $presentes = (int) ($item['presentes'] ?? 0);

            if (array_key_exists('porcentaje', $item) && $item['porcentaje'] !== null) {
                $pct = round((float) $item['porcentaje'], 2, PHP_ROUND_HALF_UP);
            } elseif ($totalClases > 0) {
                $pct = round(($presentes / $totalClases) * 100, 2, PHP_ROUND_HALF_UP);
            } else {
                $pct = null;
            }

            $cumple = ($umbral <= 0.0) || ($totalClases === 0) || ($pct >= $umbral);
            if (! $cumple) {
                $reprueba = true;
            }

            if ($pct !== null) {
                $pctInformativos[] = $pct;
                if ($umbral > 0.0) {
                    $pctConExigencia[] = $pct;
                }
            }

            $detalle[] = [
                'id_componente' => (int) ($item['id_componente'] ?? 0),
                'tipo' => $tipo,
                'presentes' => $presentes,
                'total_clases' => $totalClases,
                'porcentaje' => $pct,
                'umbral_exigido' => $umbral,
                'umbral_origen' => $umbralOrigen,
                'cumple' => $cumple,
            ];
        }

        $consolidado = null;
        if ($pctConExigencia !== []) {
            $consolidado = min($pctConExigencia);
        } elseif ($pctInformativos !== []) {
            $consolidado = min($pctInformativos);
        }

        return [$consolidado, $reprueba, $detalle];
    }

    /**
     * @param  array<int, array<string, mixed>>  $datosComponente
     * @return array{0: float, 1: array<int, array<string, mixed>>, 2: array<int, string>}
     */
    private function calcularPPyDetalle(array $datosComponente): array
    {
        $sumaPonderada = 0.0;
        $sumaPesos = 0.0;
        $detalle = [];
        $advertencias = [];

        foreach ($datosComponente as $comp) {
            $actividades = $comp['actividades'];
            $sumaPondAct = 0.0;
            $sumaNotasPond = 0.0;
            $sumaNotasSimple = 0.0;
            $detalleActs = [];

            foreach ($actividades as $act) {
                $nota = (float) $act['nota'];
                $pond = (float) $act['ponderacion'];

                $sumaPondAct += $pond;
                $sumaNotasPond += $nota * $pond;
                $sumaNotasSimple += $nota;

                $detalleActs[] = [
                    'id_actividad' => (int) $act['id_actividad'],
                    'nombre' => (string) $act['nombre'],
                    'ponderacion' => $pond,
                    'nota' => $nota,
                    'es_rojo' => $nota < self::NOTA_APROBACION,
                ];
            }

            if ($sumaPondAct > 0.0) {
                $promSinRedondeo = $sumaNotasPond / $sumaPondAct;
            } else {
                $promSinRedondeo = $sumaNotasSimple / count($actividades);
                $advertencias[] = 'SUMATIVAS_SIN_PONDERACION_PROMEDIO_SIMPLE';
            }

            $pesoNorm = (float) $comp['peso_normalizado'];
            $sumaPonderada += $promSinRedondeo * $pesoNorm;
            $sumaPesos += $pesoNorm;

            $detalle[] = [
                'id_componente' => (int) $comp['id_componente'],
                'tipo' => (string) $comp['tipo'],
                'peso_aplicado' => (float) $comp['peso_aplicado'],
                'peso_normalizado' => $pesoNorm,
                'promedio_sin_redondeo' => round($promSinRedondeo, 4),
                'promedio_redondeado' => $this->redondearNota($promSinRedondeo),
                'actividades' => $detalleActs,
            ];
        }

        $pp = $sumaPesos > 0.0 ? $this->redondearNota($sumaPonderada / $sumaPesos) : 0.0;

        return [$pp, $detalle, $advertencias];
    }

    /**
     * @param  array<int, array<string, mixed>>  $datosComponente
     * @return array<int, array<string, mixed>>
     */
    private function construirDetalleComponentesSinPromedios(array $datosComponente): array
    {
        $detalle = [];
        foreach ($datosComponente as $comp) {
            $detalleActs = [];
            foreach ($comp['actividades'] as $act) {
                $nota = $act['nota'];
                $detalleActs[] = [
                    'id_actividad' => (int) $act['id_actividad'],
                    'nombre' => (string) $act['nombre'],
                    'ponderacion' => (float) $act['ponderacion'],
                    'nota' => $nota,
                    'es_rojo' => $nota !== null && $nota < self::NOTA_APROBACION,
                ];
            }

            $detalle[] = [
                'id_componente' => (int) $comp['id_componente'],
                'tipo' => (string) $comp['tipo'],
                'peso_aplicado' => (float) $comp['peso_aplicado'],
                'peso_normalizado' => (float) $comp['peso_normalizado'],
                'promedio_sin_redondeo' => null,
                'promedio_redondeado' => null,
                'actividades' => $detalleActs,
            ];
        }

        return $detalle;
    }

    /**
     * @param  array<int, int>  $rojosActividadIds
     * @param  array<int, array<string, mixed>>  $actividadesPendientes
     * @param  array<int, array<string, mixed>>  $componentes
     * @param  array<int, array<string, mixed>>  $asistencia
     * @param  array<int, string>  $advertencias
     * @return array<string, mixed>
     */
    private function armarDetalleJson(
        string $origenPesos,
        ?float $pp,
        ?float $np,
        ?float $pf,
        bool $tieneRojoSumativo,
        array $rojosActividadIds,
        int $notasPendientesCount,
        array $actividadesPendientes,
        array $componentes,
        array $asistencia,
        ?int $idActividadExamen,
        ?float $notaExamen,
        bool $examenAnulado,
        ?string $motivoAnulacion,
        ?string $formulaAplicada,
        array $advertencias,
    ): array {
        return [
            'version_esquema' => 1,
            'origen_pesos' => $origenPesos,
            'pp' => $pp,
            'np' => $np,
            'pf' => $pf,
            'tiene_rojo_sumativo' => $tieneRojoSumativo,
            'rojos_actividad_ids' => $rojosActividadIds,
            'notas_pendientes_count' => $notasPendientesCount,
            'actividades_pendientes' => $actividadesPendientes,
            'componentes' => $componentes,
            'asistencia' => $asistencia,
            'examen' => [
                'id_actividad' => $idActividadExamen,
                'nota' => $notaExamen,
                'anulado' => $examenAnulado,
                'motivo_anulacion' => $motivoAnulacion,
                'formula_aplicada' => $formulaAplicada,
            ],
            'advertencias' => $advertencias,
        ];
    }
}
