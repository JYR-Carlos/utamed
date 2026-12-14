<?php

namespace App\Models\Curso;

use App\Enums\Curso\EstadoActa;
use App\Enums\Curso\EstadoCurso;
use App\Enums\Curso\OrigenHistorialNota;
use App\Enums\Curso\SituacionActa;
use App\Enums\DB\TipoActividad;
use App\Events\Curso\NotasMinimasRellenadas;
use App\Exceptions\CursoCerradoException;
use App\Models\Agenda\Actividad;
use App\Models\Agenda\ActividadAsignadaGrupo;
use App\Models\Agenda\HistorialNota;
use App\Models\Agenda\IntegranteGrupo;
use App\Models\Base\Curso\BaseCurso;
use App\Models\Usuario\Usuario;
use App\Services\Agenda\GrupoIndividualService;
use App\Services\Curso\ExamenActividadService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

/**
 * Modelo Curso
 * 
 * Extiende de BaseCurso (auto-generado)
 * Agrega aquí tus personalizaciones, relaciones adicionales, etc.
 */
class Curso extends BaseCurso
{
    use HasFactory;

    /**
     * Atributos asignables masivamente
     */
    protected $fillable = [
        'cod_curso',
        'nombre',
        'indice_grupo',
        'fecha_inicio',
        'fecha_fin',
        'agno_real',
        'semestre_real',
        'estado_interno',
        'estado_acta',
        'es_plantilla',
        'es_colegiado',
        'fecha_limite_entrega_basico',
        'fecha_limite_entrega_syllabus',
        'id_asignacion_plan',
        'id_docente_titular',
        'id_curso_padre',
        'version_plantilla',
        'letra_grupo',
        'fecha_ultima_sincronizacion',
        'fecha_cierre',
        'cerrado_por',
    ];

    /**
     * Casts adicionales para fechas límite de entrega de programa y sincronización
     */
    protected $casts = [
        'fecha_inicio' => 'date',
        'fecha_fin' => 'date',
        'fecha_creacion' => 'datetime',
        'fecha_modificacion' => 'datetime',
        'fecha_eliminacion' => 'datetime',
        'fecha_limite_entrega_basico' => 'datetime',
        'fecha_limite_entrega_syllabus' => 'datetime',
        'fecha_ultima_sincronizacion' => 'datetime',
        'fecha_cierre' => 'datetime',
        'es_plantilla' => 'boolean',
        'es_colegiado' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::updating(function (self $curso) {
            $origInterno = EstadoCurso::fromRaw($curso->getOriginal('estado_interno'));
            $origActa = EstadoActa::fromRaw($curso->getOriginal('estado_acta'));

            if ($origInterno === EstadoCurso::CERRADO || $origActa === EstadoActa::FIRMADO_INTRANET) {
                throw new CursoCerradoException($curso);
            }
        });

        static::deleting(function (self $curso) {
            $curso->asegurarAbierto();
        });

        static::restoring(function (self $curso) {
            $curso->asegurarAbierto();
        });
    }

    public function sincronizacionesLog(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(IntranetSincronizacionLog::class, 'id_curso', 'id_curso')
            ->orderByDesc('fecha_sincronizacion');
    }

    public function ultimaSincronizacionLog(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(IntranetSincronizacionLog::class, 'id_curso', 'id_curso')
            ->latestOfMany('fecha_sincronizacion');
    }

    public function cerradoPor(): BelongsTo
    {
        return $this->belongsTo(Usuario::class, 'cerrado_por', 'id_usuario');
    }

    public function actaEventos(): HasMany
    {
        return $this->hasMany(ActaEventoLog::class, 'id_curso', 'id_curso')
            ->orderByDesc('fecha_evento')
            ->orderByDesc('id_acta_evento_log');
    }

    public function estadoInternoEnum(): EstadoCurso
    {
        return EstadoCurso::fromRaw($this->estado_interno);
    }

    public function estadoActaEnum(): EstadoActa
    {
        return EstadoActa::fromRaw($this->estado_acta);
    }

    public function scopeAbiertos(Builder $query): Builder
    {
        $colInterno = $this->qualifyColumn('estado_interno');
        $colActa = $this->qualifyColumn('estado_acta');

        return $query
            ->whereRaw("UPPER(TRIM(COALESCE({$colInterno}::text, ''))) <> ?", [EstadoCurso::CERRADO->value])
            ->whereRaw("UPPER(TRIM(COALESCE({$colActa}::text, ''))) <> ?", [EstadoActa::FIRMADO_INTRANET->value]);
    }

    public static function asegurarAbiertoPorId(int $idCurso, ?string $mensaje = null): void
    {
        $curso = static::withTrashed()
            ->select(['id_curso', 'cod_curso', 'nombre', 'estado_interno', 'estado_acta'])
            ->find($idCurso);

        $curso?->asegurarAbierto($mensaje);
    }

    public function estaCerrado(): bool
    {
        return $this->estadoInternoEnum() === EstadoCurso::CERRADO
            || $this->estadoActaEnum() === EstadoActa::FIRMADO_INTRANET;
    }

    /**
     * Lanza CursoCerradoException (HTTP 423) si el curso está cerrado o su acta
     * ya fue firmada oficialmente en Intranet/Oracle.
     */
    public function asegurarAbierto(?string $mensaje = null): void
    {
        if ($this->estaCerrado()) {
            throw new CursoCerradoException($this, $mensaje);
        }
    }

    /**
     * Cierra el curso localmente tras confirmar firma/cierre oficial del acta en
     * Intranet/Oracle, registrando el evento hito de forma idempotente.
     */
    public function cerrarPorFirmaExterna(
        ?Usuario $actor = null,
        ?string $mensaje = null,
        ?array $payload = null,
        ?int $idActa = null,
    ): bool {
        if ($this->estadoInternoEnum() === EstadoCurso::CERRADO
            && $this->estadoActaEnum() === EstadoActa::FIRMADO_INTRANET) {
            return false;
        }

        return DB::transaction(function () use ($actor, $mensaje, $payload, $idActa) {
            $estadoAnterior = $this->estado_acta;
            $ahora = now();
            $datosCierre = [
                'estado_interno' => EstadoCurso::CERRADO->value,
                'estado_acta'    => EstadoActa::FIRMADO_INTRANET->value,
                'fecha_cierre'   => $this->fecha_cierre ?? $ahora,
            ];
            if ($actor && $this->cerrado_por === null) {
                $datosCierre['cerrado_por'] = $actor->id_usuario;
            }

            // Update explícito por PK para no intentar persistir atributos
            // transitorios en memoria (ej. intranet_estado en CursoService::create).
            static::whereKey($this->id_curso)->update($datosCierre + [
                static::UPDATED_AT => $ahora,
            ]);
            $this->forceFill($datosCierre)->syncOriginalAttributes(array_keys($datosCierre));

            $this->registrarEventoActa(
                tipoEvento: 'ACTA_FIRMADA_INTRANET',
                actor: $actor,
                estadoAnterior: $estadoAnterior,
                estadoNuevo: EstadoActa::FIRMADO_INTRANET->value,
                mensaje: $mensaje ?? 'Curso cerrado automáticamente por firma/cierre oficial del acta en Intranet.',
                payload: $payload,
                idActa: $idActa,
            );

            return true;
        });
    }

    /**
     * Resuelve los `id_usuario` de todos los docentes titulares firmantes del curso
     * (docente titular principal + docentes marcados `es_titular = true` en sus componentes).
     *
     * Soporta cursos con múltiples titulares/colegiados, retornando IDs únicos y ordenados.
     *
     * @return array<int, int>
     */
    public function titularesFirmantesIds(): array
    {
        $docenteIds = collect();

        if ($this->id_docente_titular) {
            $docenteIds->push((int) $this->id_docente_titular);
        }

        $titularesComponentes = DB::table('curso.docente_componente as dc')
            ->join('curso.componente as c', 'c.id_componente', '=', 'dc.id_componente')
            ->where('c.id_curso', $this->id_curso)
            ->where('dc.es_titular', true)
            ->pluck('dc.id_docente');

        $docenteIds = $docenteIds
            ->merge($titularesComponentes->map(fn ($id) => (int) $id))
            ->unique()
            ->filter()
            ->values();

        if ($docenteIds->isEmpty()) {
            return [];
        }

        return DB::table('usuario.docente')
            ->whereIn('id_docente', $docenteIds->all())
            ->whereNotNull('id_usuario')
            ->pluck('id_usuario')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * Determina si el actor está operando en representación administrativa del titular
     * (Admin/SuperAdmin que no figura entre los titulares firmantes del curso).
     */
    public function esEjecutadoPorAdmin(?Usuario $actor): bool
    {
        if (!$actor) {
            return false;
        }

        if (in_array((int) $actor->id_usuario, $this->titularesFirmantesIds(), true)) {
            return false;
        }

        return $actor->isSuperAdmin() || $actor->hasAnyRole(Usuario::ROLES_ADMINISTRATIVOS);
    }

    /**
     * Registra un evento hito del ciclo de vida del curso/acta en `curso.acta_evento_log`.
     */
    public function registrarEventoActa(
        string $tipoEvento,
        ?Usuario $actor = null,
        ?string $estadoAnterior = null,
        ?string $estadoNuevo = null,
        ?string $mensaje = null,
        ?array $payload = null,
        ?int $idActa = null,
    ): ActaEventoLog {
        $titularesIds = $this->titularesFirmantesIds();

        return ActaEventoLog::create([
            'id_curso'                => $this->id_curso,
            'id_acta'                 => $idActa ?? $this->acta()->value('id_acta'),
            'tipo_evento'             => $tipoEvento,
            'estado_anterior'         => $estadoAnterior,
            'estado_nuevo'            => $estadoNuevo,
            'id_usuario_actor'        => $actor?->id_usuario,
            'titulares_firmantes_ids' => $titularesIds,
            'ejecutado_por_admin'     => $this->esEjecutadoPorAdmin($actor),
            'mensaje'                 => $mensaje,
            'payload'                 => $payload,
            'fecha_evento'            => now(),
        ]);
    }

    /**
     * Registra un cambio individual de calificación/décimas en `agenda.historial_nota`.
     *
     * Es no-op (retorna null) si ni la nota ni las décimas cambiaron efectivamente.
     */
    public function registrarCambioNota(
        Actividad $actividad,
        IntegranteGrupo $integrante,
        ?float $notaAnterior,
        ?float $notaNueva,
        ?float $decimasAnteriores = null,
        ?float $decimasNuevas = null,
        OrigenHistorialNota|string $origen = OrigenHistorialNota::EVALUACION_DOCENTE,
        ?Usuario $actor = null,
        ?string $motivo = null,
    ): ?HistorialNota {
        $normNotaAnt = $notaAnterior !== null ? round($notaAnterior, 2) : null;
        $normNotaNva = $notaNueva !== null ? round($notaNueva, 2) : null;
        $normDecAnt  = $decimasAnteriores !== null ? round($decimasAnteriores, 2) : null;
        $normDecNva  = $decimasNuevas !== null ? round($decimasNuevas, 2) : null;

        if ($normNotaAnt === $normNotaNva && $normDecAnt === $normDecNva) {
            return null;
        }

        $tipoActividad = $actividad->tipo_actividad instanceof TipoActividad
            ? $actividad->tipo_actividad->value
            : (string) $actividad->tipo_actividad;

        $origenStr = $origen instanceof OrigenHistorialNota ? $origen->value : $origen;

        return HistorialNota::create([
            'id_curso'                => $this->id_curso,
            'id_actividad'            => $actividad->id_actividad,
            'id_asignado_actividad'   => $integrante->id_asignado_actividad,
            'id_estudiante'           => $integrante->id_estudiante,
            'tipo_actividad'          => $tipoActividad,
            'nota_anterior'           => $normNotaAnt,
            'nota_nueva'              => $normNotaNva,
            'decimas_anteriores'      => $normDecAnt,
            'decimas_nuevas'          => $normDecNva,
            'origen'                  => $origenStr,
            'motivo'                  => $motivo,
            'id_usuario_actor'        => $actor?->id_usuario,
            'titulares_firmantes_ids' => $this->titularesFirmantesIds(),
            'ejecutado_por_admin'     => $this->esEjecutadoPorAdmin($actor),
            'fecha_cambio'            => now(),
        ]);
    }

    /**
     * Acción explícita e independiente: asigna nota mínima `1.0` (`nota_cierre_automatica = true`)
     * únicamente a las evaluaciones sin calificar del curso, dejando trazabilidad completa:
     *
     * 1. Actividades `SUMATIVA` con `visible = true`: para todo alumno `INSCRITO` sin nota.
     * 2. Actividad `EXAMEN`: solo para alumnos `INSCRITO` cuya `situacion_acta` sea `A_EXAMEN`
     *    y no tengan nota de examen registrada.
     *
     * Nunca sobrescribe notas existentes y es idempotente.
     *
     * @return array{
     *   sumativas_rellenadas: int,
     *   examenes_rellenados: int,
     *   total_rellenadas: int,
     *   ejecutado_por_admin: bool,
     *   titulares_firmantes_ids: array<int, int>
     * }
     */
    public function rellenarNotasFaltantesConMinima(Usuario $actor, ?string $motivo = null): array
    {
        $this->asegurarAbierto();

        return DB::transaction(function () use ($actor, $motivo) {
            $grupoIndividualService = app(GrupoIndividualService::class);
            $examenActividadService = app(ExamenActividadService::class);

            $titularesIds      = $this->titularesFirmantesIds();
            $ejecutadoPorAdmin = $this->esEjecutadoPorAdmin($actor);

            $inscritosIds = InscripcionCurso::where('id_curso', $this->id_curso)
                ->where('estado_inscripcion', 'INSCRITO')
                ->pluck('id_estudiante')
                ->map(fn ($id) => (int) $id)
                ->all();

            $sumativasRellenadas = 0;
            $examenesRellenados  = 0;

            if (!empty($inscritosIds)) {
                // 1. Actividades SUMATIVA visibles del curso
                $sumativasVisibles = Actividad::whereHas('componente', fn ($q) => $q->where('id_curso', $this->id_curso))
                    ->where('tipo_actividad', TipoActividad::SUMATIVA->value)
                    ->where('visible', true)
                    ->orderBy('id_actividad')
                    ->get();

                foreach ($sumativasVisibles as $actividad) {
                    $gruposRespaldoIds = [];

                    if (!$actividad->es_grupal) {
                        $grupoIndividualService->asegurarGruposDelCurso($this, $actividad);
                    }

                    $integrantes = IntegranteGrupo::whereIn('id_estudiante', $inscritosIds)
                        ->whereHas('actividadAsignadaGrupo', fn ($q) => $q->where('id_actividad', $actividad->id_actividad))
                        ->with('actividadAsignadaGrupo')
                        ->get();

                    // Opción A: si la actividad es grupal, crear grupo individual de respaldo
                    // para cada estudiante INSCRITO sin fila en agenda.integrante_grupo.
                    if ($actividad->es_grupal) {
                        $conGrupoIds = $integrantes->pluck('id_estudiante')->map(fn ($id) => (int) $id)->all();
                        $sinGrupoIds = array_values(array_diff($inscritosIds, $conGrupoIds));

                        foreach ($sinGrupoIds as $idEstudiante) {
                            $grupoRespaldo = $grupoIndividualService->asegurarGrupo($actividad, $idEstudiante);
                            $gruposRespaldoIds[(int) $grupoRespaldo->id_actividad_asignada_grupo] = true;
                        }

                        if ($sinGrupoIds !== []) {
                            $integrantes = IntegranteGrupo::whereIn('id_estudiante', $inscritosIds)
                                ->whereHas('actividadAsignadaGrupo', fn ($q) => $q->where('id_actividad', $actividad->id_actividad))
                                ->with('actividadAsignadaGrupo')
                                ->get();
                        }
                    }

                    foreach ($integrantes as $integrante) {
                        $grupo = $integrante->actividadAsignadaGrupo;
                        $esGrupoRespaldo = $grupo !== null && isset($gruposRespaldoIds[(int) $grupo->id_actividad_asignada_grupo]);
                        $motivoIntegrante = $esGrupoRespaldo
                            ? ($motivo !== null && trim($motivo) !== ''
                                ? "{$motivo} (grupo individual de respaldo)"
                                : 'Relleno mínimo con grupo individual de respaldo (actividad grupal sin grupo asignado)')
                            : $motivo;

                        if ($this->aplicarRellenoMinimoIntegrante(
                            actividad: $actividad,
                            integrante: $integrante,
                            grupo: $grupo,
                            actualizarNotaGrupo: !$actividad->es_grupal || $esGrupoRespaldo,
                            actor: $actor,
                            motivo: $motivoIntegrante,
                        )) {
                            $sumativasRellenadas++;
                        }
                    }
                }

                // 2. Actividad EXAMEN (solo para alumnos INSCRITO en situación A_EXAMEN sin nota)
                $aExamenIds = InscripcionCurso::where('id_curso', $this->id_curso)
                    ->where('estado_inscripcion', 'INSCRITO')
                    ->where('situacion_acta', SituacionActa::A_EXAMEN->value)
                    ->pluck('id_estudiante')
                    ->map(fn ($id) => (int) $id)
                    ->all();

                if (!empty($aExamenIds)) {
                    $examen = $examenActividadService->obtenerExamenDeCurso($this);

                    if ($examen) {
                        foreach ($aExamenIds as $idEstudiante) {
                            $grupo = $grupoIndividualService->asegurarGrupo($examen, $idEstudiante);

                            $integrante = IntegranteGrupo::where('id_actividad_asignada_grupo', $grupo->id_actividad_asignada_grupo)
                                ->where('id_estudiante', $idEstudiante)
                                ->first();

                            if (!$integrante) {
                                continue;
                            }

                            if ($this->aplicarRellenoMinimoIntegrante(
                                actividad: $examen,
                                integrante: $integrante,
                                grupo: $grupo,
                                actualizarNotaGrupo: true,
                                actor: $actor,
                                motivo: $motivo,
                            )) {
                                $examenesRellenados++;
                            }
                        }
                    }
                }
            }

            $totalRellenadas = $sumativasRellenadas + $examenesRellenados;

            if ($totalRellenadas > 0) {
                $this->registrarEventoActa(
                    tipoEvento: 'RELLENO_NOTAS_MINIMAS',
                    actor: $actor,
                    mensaje: $motivo ?? "Se rellenaron {$totalRellenadas} nota(s) faltante(s) con 1.0.",
                    payload: [
                        'sumativas_rellenadas' => $sumativasRellenadas,
                        'examenes_rellenados'  => $examenesRellenados,
                        'total_rellenadas'     => $totalRellenadas,
                    ],
                );

                NotasMinimasRellenadas::dispatch(
                    idCurso: $this->id_curso,
                    idActor: $actor->id_usuario,
                    ejecutadoPorAdmin: $ejecutadoPorAdmin,
                    totalRellenadas: $totalRellenadas,
                );
            }

            return [
                'sumativas_rellenadas'    => $sumativasRellenadas,
                'examenes_rellenados'     => $examenesRellenados,
                'total_rellenadas'        => $totalRellenadas,
                'ejecutado_por_admin'     => $ejecutadoPorAdmin,
                'titulares_firmantes_ids' => $titularesIds,
            ];
        });
    }

    /**
     * Aplica nota mínima `1.0` a un integrante sin calificación previa y deja trazabilidad.
     */
    private function aplicarRellenoMinimoIntegrante(
        Actividad $actividad,
        IntegranteGrupo $integrante,
        ?ActividadAsignadaGrupo $grupo,
        bool $actualizarNotaGrupo,
        Usuario $actor,
        ?string $motivo,
    ): bool {
        $notaActual = $integrante->nota_individual ?? $grupo?->nota;
        if ($notaActual !== null) {
            return false;
        }

        $decimas = $integrante->diferencia_decimas !== null
            ? (float) $integrante->diferencia_decimas
            : null;

        $integrante->nota_individual = 1.0;
        $integrante->nota_cierre_automatica = true;
        $integrante->save();

        if ($actualizarNotaGrupo && $grupo && $grupo->nota === null) {
            $grupo->nota = 1.0;
            $grupo->save();
        }

        $this->registrarCambioNota(
            actividad: $actividad,
            integrante: $integrante,
            notaAnterior: null,
            notaNueva: 1.0,
            decimasAnteriores: $decimas,
            decimasNuevas: $decimas,
            origen: OrigenHistorialNota::RELLENO_MINIMA,
            actor: $actor,
            motivo: $motivo,
        );

        return true;
    }

    /**
     * Rótulo del curso para breadcrumbs, menús y encabezados:
     * «Taller de Multimedia II Grupo A».
     *
     * El nombre es el de la asignatura, no `curso.nombre` (que suele repetirlo)
     * ni `cod_curso`, y la letra del grupo es lo que distingue a dos cursos
     * hermanos del mismo docente. Lee `asignacionPlan.asignatura`: en listados,
     * cargarla antes con `with()` para no hacer una consulta por curso.
     */
    public function etiqueta(): string
    {
        $base = $this->asignacionPlan?->asignatura?->nombre ?: ($this->nombre ?: 'Curso');

        return $this->letra_grupo ? "{$base} Grupo {$this->letra_grupo}" : $base;
    }

    /**
     * Un curso es colegiado cuando algún componente lo dictan dos o más docentes.
     * Tener un docente distinto en cada componente NO lo hace colegiado.
     *
     * No es una opción manual: se deriva de docente_componente, así que debe
     * recalcularse cada vez que cambian los docentes de un componente.
     */
    public function recalcularColegiado(): bool
    {
        $esColegiado = DocenteComponente::query()
            ->whereHas('componente', fn ($q) => $q->where('id_curso', $this->id_curso))
            ->groupBy('id_componente')
            ->havingRaw('COUNT(DISTINCT id_docente) > 1')
            ->select('id_componente')
            ->exists();

        if ($this->es_colegiado !== $esColegiado) {
            $this->es_colegiado = $esColegiado;
            $this->save();
        }

        return $esColegiado;
    }
}
