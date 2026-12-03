<?php

namespace App\Http\Controllers\Docente;

use App\Enums\Curso\OrigenHistorialNota;
use App\Enums\DB\EstadoActividadAsignada;
use App\Enums\DB\EstadoRubrica;
use App\Enums\DB\TipoActividad;
use App\Enums\DB\TipoMensaje;
use App\Events\Curso\EstructuraEvaluativaModificada;
use App\Events\Curso\NotaCursoModificada;
use App\Exceptions\Archive\ArchiveException;
use App\Exceptions\Archive\CompressionException;
use App\Exceptions\Archive\FileValidationException;
use App\Exceptions\Archive\StorageException;
use App\Exceptions\Archive\VirusDetectedException;
use App\Http\Controllers\Concerns\AutorizaSobreActividad;
use App\Http\Controllers\Controller;
use App\Http\Requests\Archive\ActivityFileRequest;
use App\Models\Agenda\Actividad;
use App\Models\Agenda\ActividadAsignadaGrupo;
use App\Models\Agenda\Agenda;
use App\Models\Agenda\Evaluacion;
use App\Models\Agenda\IntegranteGrupo;
use App\Models\Agenda\Rubrica;
use App\Models\Curso\Componente;
use App\Models\Curso\Curso;
use App\Models\Curso\InscripcionCurso;
use App\Models\Curso\Unidad;
use App\Models\Operaciones\Archivo;
use App\Models\Usuario\Usuario;
use App\Policies\CursoPolicy;
use App\Support\Permissions;
use App\Services\Agenda\AvanceEvaluacionService;
use App\Services\Agenda\CopiaGruposService;
use App\Services\Agenda\GrupoIndividualService;
use App\Services\Agenda\LecturaAgendaService;
use App\Services\Archive\Handlers\ActivityArchiveHandler;
use App\Services\Docente\ConversacionDocenteService;
use App\Services\Docente\NombreUsuario;
use App\Services\Docente\SeccionesCurso;
use App\Services\FotoIntranetService;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Controlador para gestión de actividades/tareas en los cursos del docente.
 *
 * Tablas implicadas:
 * - curso.curso: Cursos donde existen actividades
 * - agenda.actividad: Actividades/tareas del curso
 * - curso.seccion: Secciones del curso (para validar acceso docente)
 * - curso.unidad: Unidades temáticas donde se agrupan actividades
 * - usuario.docente: Perfil del docente autenticado
 *
 * Permite al docente ver, crear, actualizar y eliminar actividades en sus cursos,
 * validando siempre que sea responsable de alguna sección del curso.
 */
class DocenteActivityController extends Controller
{
    use AutorizaSobreActividad;
    use ContaPendientesMensajes;

    // =========================================================================
    // HELPERS PRIVADOS
    // =========================================================================

    /**
     * Verifica que la actividad pertenezca al curso indicado; si no, aborta 404.
     *
     * Centraliza el guard repetido a lo largo del controlador (B-12).
     */
    private function assertActividadDeCurso(Curso $curso, Actividad $actividad): void
    {
        if ($actividad->componente?->id_curso === $curso->id_curso) {
            return;
        }

        abort(404, 'Actividad no encontrada en este curso.');
    }

    /**
     * Guard de escritura sobre la evaluación de una actividad (por defecto,
     * `actividades:evaluar`; cada endpoint puede aceptar alternativas).
     *
     * Estas operaciones estaban gobernadas por `viewPrograma`, un permiso de
     * **lectura** que basta con estar asignado a cualquier componente del curso:
     * el docente de un laboratorio podía borrar los grupos y fijar las notas de la
     * cátedra completa (B-5). Ver {@see AutorizaSobreActividad}.
     */
    private function assertPuedeEditarEvaluacion(
        Curso $curso,
        Actividad $actividad,
        Permissions ...$alternativas
    ): void {
        $permisos = empty($alternativas) ? [Permissions::ACTIVIDADES_EVALUAR] : $alternativas;
        $this->assertPermisoEnActividad(
            $curso,
            $actividad,
            $permisos,
            'ESCRITURA_EVALUACION_SIN_PERMISO',
            'No puedes modificar la evaluación de un componente sin permiso en su contexto.'
        );
    }

    /**
     * Resuelve los slugs efectivos del usuario sobre el contexto del componente
     * (si aplica) o sobre el curso.
     *
     * @return string[]
     */
    private function userPermissionsParaCurso(Curso $curso, ?Componente $componente = null): array
    {
        /** @var Usuario $user */
        $user = Auth::user();

        return app(\App\Services\Authorization\PermissionValidator::class)
            ->resolveEffectiveSlugsFor($user, $componente ?? $curso);
    }

    /**
     * Muestra todas las actividades de un curso específico.
     *
     * Valida que el docente autenticado sea responsable de alguna sección del curso.
     * Obtiene actividades ordenadas por fecha límite y secciones/unidades para edición.
     *
     * @param  Curso  $curso  Curso cuyas actividades se solicitan
     * @return \Illuminate\Http\Response|Response Redirección si no autorizado, o vista con actividades
     */
    public function show(Curso $curso)
    {
        $this->authorize('verSeccion', [$curso, SeccionesCurso::ACTIVIDADES]);

        return Inertia::render('docente/Actividades', $this->propsListaActividades($curso));
    }

    /**
     * Props de la lista de actividades del curso. La comparten la lista sola
     * (show) y la lista con una actividad desplegada (showEvaluacion): desde la
     * revisión «Mi UTAmed» gestionar actividades y la hoja de la actividad son
     * una sola pantalla.
     */
    private function propsListaActividades(Curso $curso): array
    {
        $user = Auth::user();
        $idDocente = $user->docente?->id_docente;
        $esTitular = $idDocente !== null && $curso->id_docente_titular === $idDocente;

        // La cabecera de la lámina nombra la asignatura y el periodo; ambos
        // cuelgan de asignacion_plan, no de curso.
        $curso->loadMissing(['asignacionPlan.asignatura']);

        // Get activities for this course via componente relationship (actividad has no id_curso column)
        $actividades = Actividad::whereHas('componente', fn($q) => $q->where('id_curso', $curso->id_curso))
            ->with(['componente.tipoComponente', 'unidad', 'archivo'])
            ->orderBy('fecha_limite', 'asc')
            ->get();

        // Componentes en los que ESTE docente dicta (o, para el ayudante o el
        // delegado sin componente propio, los que le abren sus permisos). El
        // titular manda sobre todo el curso; el docente de componente sólo debe
        // ver lo suyo, y el filtro de la barra le viene puesto y bloqueado
        // (lámina f).
        $misComponentesIds = app(\App\Services\Docente\AccesoPortalDocente::class)
            ->idsComponentesPropios($user, $curso);

        // Get componentes for dropdown.
        //
        // El orden es Cátedra > Taller > Laboratorio y sale de
        // `TipoComponente::PRIORIDAD`, no de un `orderBy` en SQL: la jerarquía es
        // del dominio, no del catálogo, y el `id_tipo_componente` refleja el
        // orden en que se sembraron los tipos. Ordenar por id daría el orden
        // correcto sólo por casualidad, y dejaría de darlo en cuanto alguien
        // agregue un tipo nuevo o resiembre el catálogo.
        //
        // `sortBy` sobre la colección y no en la consulta porque `prioridad` es
        // un accessor de PHP: no existe como columna que Postgres pueda ordenar.
        $componentes = Componente::where('id_curso', $curso->id_curso)
            ->with('tipoComponente')
            ->get()
            ->sortBy(fn (Componente $c) => [
                $c->tipoComponente?->prioridad ?? 99,
                // Desempate estable entre componentes del mismo tipo (dos
                // talleres, por ejemplo); sin él el orden lo decide Postgres.
                $c->id_componente,
            ])
            ->values()
            ->map(fn (Componente $c) => array_merge($c->toArray(), [
                'es_mio' => in_array($c->id_componente, $misComponentesIds, true),
            ]));

        // Get units for dropdown
        $unidades = Unidad::where('id_curso', $curso->id_curso)
            ->get();

        // Get estados for display
        $estados = collect(EstadoActividadAsignada::cases())
            ->map(fn($e) => ['value' => $e->value, 'label' => $e->value])
            ->values()->all();

        // Permisos efectivos del usuario sobre el curso y por cada componente del curso
        /** @var Usuario $user */
        $user = Auth::user();
        $permissionValidator = app(\App\Services\Authorization\PermissionValidator::class);
        $userPermissions = $permissionValidator->resolveEffectiveSlugsFor($user, $curso);
        $componentesModelos = Componente::where('id_curso', $curso->id_curso)->get();
        $userPermissionsByComponent = $permissionValidator->resolveEffectiveSlugsForResources(
            $user,
            $componentesModelos->keyBy('id_componente')
        );

        // Mensajería de agenda: vive DENTRO de la actividad, así que el badge de
        // "por responder" se entrega junto a cada tarjeta. La mensajería de nivel
        // curso (curso.mensaje) es otra cosa y no se cuenta aquí.
        $pendientes = $this->pendientesPorActividad([$curso->id_curso]);

        $idsActividad = $actividades->pluck('id_actividad');

        // Avance de evaluación de cada actividad para las tarjetas del tablero
        // (mismo servicio que la pestaña Actividades de DocenteCursoController).
        $avancePorActividad = app(AvanceEvaluacionService::class)->porActividad($idsActividad);

        // Entregas realmente recibidas: filas de agenda.agenda del tipo
        // «Entrega de archivo» no canceladas, colgadas de los grupos de la actividad. Es lo que
        // la confirmación de borrado enumera como pérdida irreversible.
        $entregasPorActividad = $idsActividad->isEmpty()
            ? collect()
            : DB::table('agenda.agenda as a')
                ->join(
                    'agenda.actividad_asignada_grupo as aag',
                    'aag.id_actividad_asignada_grupo',
                    '=',
                    'a.id_actividad_asignada_grupo'
                )
                ->whereIn('aag.id_actividad', $idsActividad)
                ->where(fn ($q) => Agenda::soloEntregasVigentes($q, 'a'))
                ->groupBy('aag.id_actividad')
                ->selectRaw('aag.id_actividad, COUNT(*) AS total_entregas')
                ->pluck('total_entregas', 'id_actividad');

        // Con rúbrica o sin ella: el menú «⋯» ofrece «Crear rúbrica» o «Editar rúbrica».
        $conRubrica = $idsActividad->isEmpty()
            ? collect()
            : Rubrica::whereIn('id_actividad', $idsActividad)->distinct()->pluck('id_actividad')->flip();

        $actividades = $actividades->map(function (Actividad $actividad) use ($pendientes, $avancePorActividad, $entregasPorActividad, $conRubrica) {
            $datos = $actividad->toArray();
            $datos['mensajes_pendientes'] = $pendientes[$actividad->id_actividad] ?? 0;
            $datos['archivo_enunciado'] = $actividad->archivo ? [
                'nombre_original' => $actividad->archivo->nombre_original,
                'mime_type' => $actividad->archivo->mime_type,
                'peso_bytes' => $actividad->archivo->peso_bytes,
            ] : null;

            $datos = array_merge($datos, self::datosAvance($avancePorActividad->get($actividad->id_actividad)));
            $datos['total_entregas'] = (int) ($entregasPorActividad[$actividad->id_actividad] ?? 0);
            $datos['tiene_rubrica'] = $conRubrica->has($actividad->id_actividad);

            return $datos;
        });

        return [
            'curso' => array_merge($curso->toArray(), [
                'userPermissions' => $userPermissions,
                'userPermissionsByComponent' => $userPermissionsByComponent,
                'es_titular_curso' => $esTitular,
                // El header mostraba «{cod_asignatura} - {asignatura_nombre}» y
                // ambas claves llegaban vacías: no son columnas de curso.
                'cod_asignatura' => $curso->asignacionPlan?->asignatura?->cod_asignatura,
                'asignatura_nombre' => $curso->asignacionPlan?->asignatura?->nombre,
                'etiqueta' => $curso->etiqueta(),
                'mis_componentes_ids' => $misComponentesIds,
                'total_estudiantes' => $curso->inscripcionCursos()->count(),
                // «Copiar a otro curso» (CopiaActividadesController pide manageTeam).
                'puede_gestionar_equipo' => $permissionValidator->hasAny($user, CursoPolicy::PERMISOS_GESTIONAR_EQUIPO, $curso),
            ]),
            'actividades' => $actividades,
            'componentes' => $componentes,
            'unidades' => $unidades,
            'estados' => $estados,
            'reglas_enunciado' => $this->reglasEnunciado(),
        ];
    }

    /**
     * Métricas de AvanceEvaluacionService con las claves que lee el tablero
     * (tipo `Actividad` del frontend). Público para DocenteCursoController.
     */
    public static function datosAvance(?array $avance): array
    {
        return [
            'total_grupos'       => $avance['total_grupos'] ?? 0,
            'grupos_con_entrega' => $avance['grupos_con_entrega'] ?? 0,
            'calificados'        => $avance['calificados'] ?? 0,
            'por_calificar'      => $avance['por_calificar'] ?? 0,
            'revisados'          => $avance['revisados'] ?? 0,
            'por_revisar'        => $avance['por_revisar'] ?? 0,
            'promedio_nota'      => $avance['promedio'] ?? null,
        ];
    }

    /**
     * Extensiones y tamaños que acepta el enunciado (config/filetypes.php), para
     * que EnunciadoModal valide en el cliente con las mismas reglas del servidor.
     */
    private function reglasEnunciado(): array
    {
        return [
            'extensiones_pdf' => config('filetypes.pdf.extensions'),
            'extensiones_img' => config('filetypes.image.extensions'),
            'max_mb_pdf' => (int) (config('filetypes.pdf.max_size') / 1048576),
            'max_mb_imagen' => (int) (config('filetypes.image.max_size') / 1048576),
        ];
    }

    /**
     * Store a newly created activity
     */
    public function store(Request $request, Curso $curso)
    {
        /** @var Usuario $user */
        $user = Auth::user();
        $puedeCrearEnCurso = $user->isSuperAdmin()
            || $user->can(Permissions::ACTIVIDADES_CREAR, $curso)
            || $curso->componentes()->get()->contains(fn (Componente $c) => $user->can(Permissions::ACTIVIDADES_CREAR, $c));

        if (!$puedeCrearEnCurso) {
            abort(403, 'No tienes permiso para crear actividades en este curso.');
        }

        Log::info('[DocenteActivity::store] Inicio', [
            'id_curso' => $curso->id_curso,
            'payload' => $request->except(['_token']),
        ]);

        // Validate the request
        $validated = $request->validate([
            'nombre' => 'required|string|max:255',
            'fecha_limite' => 'required|date',
            'tipo_actividad' => 'required|string|in:SUMATIVA,FORMATIVA',
            'tipo_entrega' => 'required|string|in:online,presencial,hibrido',
            'es_grupal' => 'boolean',
            'max_integrantes' => 'integer|min:1|max:100',
            'visible' => 'boolean',
            'nro_dias_adicionales_para_bloqueo' => 'nullable|integer|min:0',
            'ponderacion' => 'required|integer|min:0|max:100',
            'exigencia' => 'required|integer|min:0|max:100',
            'id_componente' => 'required|integer|min:1',
            'id_unidad' => 'required|integer|min:1',
        ]);

        $componente = Componente::where('id_curso', $curso->id_curso)
            ->findOrFail($validated['id_componente']);

        if (!$user->isSuperAdmin() && !$user->can(Permissions::ACTIVIDADES_CREAR, $componente)) {
            abort(403, 'No tienes permiso para crear actividades en este componente.');
        }

        $validated['es_plantilla'] = false;

        Log::info('[DocenteActivity::store] Datos validados, intentando crear', ['validated' => $validated]);

        // Create the activity
        // id_contexto is handled automatically by the DB trigger tr_actividad_pre_insert
        try {
            $actividad = DB::transaction(function () use ($curso, $validated) {
                $actividad = Actividad::create($validated);

                // Las actividades individuales visibles crean su grupo de 1 por
                // estudiante inscrito; si nace oculta, los grupos se generan cuando
                // el docente la marque visible (regla visible <-> grupos).
                if (!$actividad->es_grupal && $actividad->visible) {
                    (new GrupoIndividualService)->asegurarGruposDelCurso($curso, $actividad);
                }

                if ($actividad->esEvaluacionNumerica() && (bool) $actividad->visible) {
                    EstructuraEvaluativaModificada::dispatch(
                        idCurso: $curso->id_curso,
                        motivo: 'ACTIVIDAD_CREADA',
                        idActor: Auth::id(),
                    );
                }

                return $actividad;
            });

            Log::info('[DocenteActivity::store] Actividad creada', [
                'id_actividad' => $actividad->id_actividad,
                'nombre' => $actividad->nombre,
                'id_contexto' => $actividad->id_contexto ?? null,
            ]);

            return redirect()->back()->with('success', "Actividad '{$actividad->nombre}' creada correctamente.");
        } catch (\Exception $e) {
            Log::error('[DocenteActivity::store] Error al crear actividad', [
                'message' => $e->getMessage(),
                'exception' => get_class($e),
                'trace' => $e->getTraceAsString(),
                'validated' => $validated,
            ]);

            return redirect()->back()
                ->with('error', 'No se pudo crear la actividad. Por favor, inténtalo nuevamente.');
        }
    }

    /**
     * Update an activity
     */
    public function update(Request $request, Curso $curso, Actividad $actividad)
    {
        $this->assertActividadDeCurso($curso, $actividad);
        $this->assertPermisoEnActividad($curso, $actividad, [Permissions::ACTIVIDADES_EDITAR], 'EDICION_ACTIVIDAD_SIN_PERMISO');

        $esExamen = $actividad->esExamen();

        if ($esExamen) {
            $validated = $request->validate([
                'nombre' => 'required|string|max:255',
                'fecha_limite' => 'nullable|date',
                'tipo_actividad' => 'sometimes|string|in:EXAMEN',
                'tipo_entrega' => 'sometimes|string|in:online,presencial,hibrido',
                'es_grupal' => 'sometimes|boolean',
                'max_integrantes' => 'sometimes|integer|min:1|max:1',
                'visible' => 'boolean',
                'nro_dias_adicionales_para_bloqueo' => 'nullable|integer|min:0',
                'ponderacion' => 'sometimes|integer|min:0|max:100',
                'exigencia' => 'required|integer|min:0|max:100',
                'id_componente' => 'sometimes|integer|min:1',
                'id_unidad' => 'nullable|integer|min:1',
            ]);

            if (array_key_exists('es_grupal', $validated) && (bool) $validated['es_grupal']) {
                throw ValidationException::withMessages([
                    'es_grupal' => 'El examen siempre es individual y no puede cambiarse a grupal.',
                ]);
            }

            if (array_key_exists('ponderacion', $validated) && (int) $validated['ponderacion'] !== 0) {
                throw ValidationException::withMessages([
                    'ponderacion' => 'El examen no lleva ponderación en el promedio parcial (siempre 0 %).',
                ]);
            }

            if (array_key_exists('id_componente', $validated) && (int) $validated['id_componente'] !== (int) $actividad->id_componente) {
                throw ValidationException::withMessages([
                    'id_componente' => 'El examen pertenece al componente que genera acta y no puede moverse.',
                ]);
            }

            $validated['tipo_actividad'] = TipoActividad::EXAMEN->value;
            $validated['es_grupal'] = false;
            $validated['max_integrantes'] = 1;
            $validated['ponderacion'] = 0;
            $validated['id_componente'] = $actividad->id_componente;
        } else {
            // tipo_entrega NO se valida al editar: el formulario lo muestra
            // deshabilitado —no es editable— y lo reenvía tal como está guardado. Los
            // datos existentes traen valores fuera de este vocabulario ('archivo'),
            // así que exigir in:online,presencial,hibrido tumbaba con un 422
            // *cualquier* edición, incluido el cambio SUMATIVA/FORMATIVA, y la
            // actividad seguía mostrando su tipo anterior. Al no validarlo tampoco
            // llega a $validated, de modo que la columna conserva su valor.
            $validated = $request->validate([
                'nombre' => 'required|string|max:255',
                'fecha_limite' => 'required|date',
                'tipo_actividad' => 'required|string|in:SUMATIVA,FORMATIVA',
                'es_grupal' => 'boolean',
                'max_integrantes' => 'integer|min:1|max:100',
                'visible' => 'boolean',
                'nro_dias_adicionales_para_bloqueo' => 'nullable|integer|min:0',
                'ponderacion' => 'required|integer|min:0|max:100',
                'exigencia' => 'required|integer|min:0|max:100',
                'id_componente' => 'required|integer|min:1',
                'id_unidad' => 'required|integer|min:1',
            ]);
        }

        // Pasar de individual a grupal (o al revés) cambia la forma de los grupos:
        // una individual tiene un «grupo» de 1 por inscrito, que sólo emula su
        // registro individual. Se valida antes del try: un ValidationException
        // dentro lo atraparía el catch y llegaría como un aviso genérico.
        $cambiaModalidad = !$esExamen
            && array_key_exists('es_grupal', $validated)
            && (bool) $validated['es_grupal'] !== (bool) $actividad->es_grupal;

        if ($cambiaModalidad && $this->gruposTienenTrabajo($actividad)) {
            throw ValidationException::withMessages([
                'es_grupal' => 'No se puede cambiar entre individual y grupal: la actividad ya tiene mensajes, entregas o notas de los estudiantes.',
            ]);
        }

        $pasaAOculta = array_key_exists('visible', $validated)
            && !(bool) $validated['visible']
            && (bool) $actividad->visible;

        if ($pasaAOculta && $actividad->actividadAsignadaGrupos()->exists()) {
            throw ValidationException::withMessages([
                'visible' => 'No se puede ocultar una actividad que ya tiene grupos creados.',
            ]);
        }

        $pasaAVisible = array_key_exists('visible', $validated)
            && (bool) $validated['visible']
            && !(bool) $actividad->visible;

        $eraNumerica = $actividad->esEvaluacionNumerica();
        $eraVisible = (bool) $actividad->visible;
        $ponderacionPrevia = (int) $actividad->ponderacion;
        $componentePrevio = (int) $actividad->id_componente;

        try {
            DB::transaction(function () use (
                $actividad,
                $validated,
                $curso,
                $cambiaModalidad,
                $pasaAVisible,
                $eraNumerica,
                $eraVisible,
                $ponderacionPrevia,
                $componentePrevio
            ) {
                if ($cambiaModalidad) {
                    $this->descartarGrupos($actividad);
                }

                $actividad->update($validated);

                // Hacia individual visible (o al publicar una individual oculta)
                // se generan los grupos de 1 de cada inscrito; hacia grupal los
                // estudiantes quedan «sin asignar» para que el docente arme los grupos.
                if (!$actividad->es_grupal && $actividad->visible && ($cambiaModalidad || $pasaAVisible)) {
                    (new GrupoIndividualService)->asegurarGruposDelCurso($curso, $actividad);
                }

                $esNumerica = $actividad->esEvaluacionNumerica();
                $esVisible = (bool) $actividad->visible;
                $cambioRelevante = ($eraNumerica !== $esNumerica)
                    || ($eraVisible !== $esVisible)
                    || ($ponderacionPrevia !== (int) $actividad->ponderacion)
                    || ($componentePrevio !== (int) $actividad->id_componente);

                if ($cambioRelevante && (($eraNumerica && $eraVisible) || ($esNumerica && $esVisible))) {
                    EstructuraEvaluativaModificada::dispatch(
                        idCurso: $curso->id_curso,
                        motivo: 'ACTIVIDAD_ACTUALIZADA',
                        idActor: Auth::id(),
                    );
                }
            });
            $this->sincronizarEstadosDeGrupos($actividad);

            return redirect()->back()->with('success', 'Actividad actualizada correctamente.');
        } catch (\Exception $e) {
            Log::error('Error updating activity: ' . $e->getMessage());

            return redirect()->back()
                ->with('error', 'No se pudo actualizar la actividad. Por favor, inténtalo nuevamente.');
        }
    }

    /**
     * Si algún grupo de la actividad ya tiene algo que perder: una nota o
     * cualquier fila de agenda (mensajes, entregas, evaluaciones).
     */
    private function gruposTienenTrabajo(Actividad $actividad): bool
    {
        return DB::table('agenda.actividad_asignada_grupo as aag')
            ->where('aag.id_actividad', $actividad->id_actividad)
            ->where(fn ($q) => $q
                ->whereNotNull('aag.nota')
                ->orWhereExists(fn ($s) => $s->selectRaw('1')
                    ->from('agenda.agenda as a')
                    ->whereColumn('a.id_actividad_asignada_grupo', 'aag.id_actividad_asignada_grupo')))
            ->exists();
    }

    /**
     * Borra los grupos de la actividad y sus integrantes. Sólo se llama cuando
     * {@see gruposTienenTrabajo()} dio falso: no hay agenda ni evaluaciones colgando.
     */
    private function descartarGrupos(Actividad $actividad): void
    {
        $idsGrupos = DB::table('agenda.actividad_asignada_grupo')
            ->where('id_actividad', $actividad->id_actividad)
            ->pluck('id_actividad_asignada_grupo');

        DB::table('agenda.integrante_grupo')->whereIn('id_actividad_asignada_grupo', $idsGrupos)->delete();
        DB::table('agenda.actividad_asignada_grupo')->whereIn('id_actividad_asignada_grupo', $idsGrupos)->delete();
    }

    /**
     * Alterna la visibilidad de una actividad para los estudiantes, sin pasar
     * por el formulario completo de edición (toggle del ojito en la lista).
     */
    public function toggleVisibilidad(Curso $curso, Actividad $actividad)
    {
        $this->assertActividadDeCurso($curso, $actividad);
        $this->assertPermisoEnActividad($curso, $actividad, [Permissions::ACTIVIDADES_EDITAR], 'EDICION_VISIBILIDAD_SIN_PERMISO');

        $nuevaVisibilidad = !$actividad->visible;

        if (!$nuevaVisibilidad && $actividad->actividadAsignadaGrupos()->exists()) {
            return redirect()->back()->withErrors([
                'visible' => 'No se puede ocultar una actividad que ya tiene grupos creados.',
            ]);
        }

        try {
            DB::transaction(function () use ($curso, $actividad, $nuevaVisibilidad) {
                $actividad->update(['visible' => $nuevaVisibilidad]);

                if ($nuevaVisibilidad && !$actividad->es_grupal) {
                    (new GrupoIndividualService)->asegurarGruposDelCurso($curso, $actividad);
                }

                if ($actividad->esEvaluacionNumerica()) {
                    EstructuraEvaluativaModificada::dispatch(
                        idCurso: $curso->id_curso,
                        motivo: $nuevaVisibilidad ? 'ACTIVIDAD_VISIBLE' : 'ACTIVIDAD_OCULTA',
                        idActor: Auth::id(),
                    );
                }
            });

            $actividad->unsetRelation('actividadAsignadaGrupos');
            $this->sincronizarEstadosDeGrupos($actividad);

            $mensaje = $actividad->visible
                ? "Actividad '{$actividad->nombre}' visible para los estudiantes."
                : "Actividad '{$actividad->nombre}' oculta para los estudiantes.";

            return redirect()->back()->with('success', $mensaje);
        } catch (\Exception $e) {
            Log::error('Error toggling activity visibility: ' . $e->getMessage());

            return redirect()->back()
                ->with('error', 'No se pudo cambiar la visibilidad de la actividad.');
        }
    }

    /**
     * Fija la holgura general de la actividad (la de todo el curso) sin pasar
     * por el formulario completo de edición. La holgura personal de cada grupo
     * no se toca: se suma a ésta.
     */
    public function updateHolgura(Request $request, Curso $curso, Actividad $actividad)
    {
        $this->authorize('manageTeam', $curso);
        $this->assertActividadDeCurso($curso, $actividad);

        // La columna es smallint: sin tope, un número mayor llega a la BD y falla.
        $validated = $request->validate([
            'nro_dias_adicionales_para_bloqueo' => 'required|integer|min:0|max:32767',
        ]);

        try {
            DB::transaction(function () use ($actividad, $validated) {
                $actividad->update($validated);
                $this->sincronizarEstadosDeGrupos($actividad);
            });

            $dias = (int) $validated['nro_dias_adicionales_para_bloqueo'];
            $mensaje = $dias === 0
                ? "Se quitó la holgura de todo el curso en '{$actividad->nombre}'."
                : "Holgura de todo el curso en '{$actividad->nombre}': {$dias} " . ($dias === 1 ? 'día.' : 'días.');

            return redirect()->back()->with('success', $mensaje);
        } catch (\Exception $e) {
            Log::error('Error updating activity grace days: ' . $e->getMessage());

            return redirect()->back()
                ->with('error', 'No se pudo guardar la holgura de la actividad.');
        }
    }

    /**
     * Recalcula y persiste el estado (PLANIFICADA/ACTIVA/CERRADA) de cada
     * grupo de la actividad. Se llama justo después de tocar 'visible',
     * 'fecha_limite' o la holgura, que son los campos de los que depende el
     * cálculo (ver ActividadAsignadaGrupo::calcularEstadoGrupo).
     */
    private function sincronizarEstadosDeGrupos(Actividad $actividad): void
    {
        // Sin each(): se corta con el primer `false`, que es lo que devuelve
        // sincronizarEstado() cuando ese grupo no cambió.
        foreach ($actividad->actividadAsignadaGrupos as $grupo) {
            $grupo->sincronizarEstado($actividad);
        }
    }

    /**
     * Delete an activity
     */
    public function destroy(Curso $curso, Actividad $actividad)
    {
        $this->assertActividadDeCurso($curso, $actividad);
        $this->assertPermisoEnActividad($curso, $actividad, [Permissions::ACTIVIDADES_ELIMINAR], 'ELIMINACION_ACTIVIDAD_SIN_PERMISO');

        if ($actividad->esExamen()) {
            return redirect()->back()->withErrors([
                'error' => 'El examen del curso no se puede eliminar.',
            ]);
        }

        try {
            $nombreActividad = $actividad->nombre;
            $afectaPreActa = $actividad->esEvaluacionNumerica() && (bool) $actividad->visible;
            $this->eliminarConDependencias($actividad, $curso->id_curso, $afectaPreActa);

            return redirect()->back()->with('success', "Actividad '{$nombreActividad}' eliminada correctamente.");
        } catch (\Exception $e) {
            Log::error('Error deleting activity: ' . $e->getMessage());

            return redirect()->back()
                ->withErrors(['error' => 'No se pudo eliminar la actividad. No se borró nada; inténtalo nuevamente.']);
        }
    }

    /**
     * Borra la actividad con todo lo que cuelga de ella, en una sola transacción.
     *
     * Toda actividad individual nace con un grupo por inscrito, y todas las FK
     * hacia agenda.actividad son RESTRICT: un `$actividad->delete()` a secas
     * fallaba siempre. El orden va de las hojas hacia la raíz. lectura_agenda
     * cae sola (ON DELETE CASCADE desde agenda.agenda).
     *
     * Los archivos entregados y el enunciado no se borran del disco aquí: se
     * marcan `pendiente_de_borrado` para la limpieza asíncrona, igual que una
     * cancelación de entrega. Si algo falla, la transacción deshace todo y los
     * archivos siguen intactos.
     */
    private function eliminarConDependencias(Actividad $actividad, ?int $idCurso = null, bool $emitirEventoPreActa = false): void
    {
        $idActividad = $actividad->id_actividad;
        $idContexto = $actividad->id_contexto;
        $uuidEnunciado = $actividad->uuid_archivo_enunciado;

        DB::transaction(function () use ($actividad, $idActividad, $idContexto, $uuidEnunciado, $idCurso, $emitirEventoPreActa) {
            $idsGrupos = DB::table('agenda.actividad_asignada_grupo')
                ->where('id_actividad', $idActividad)
                ->pluck('id_actividad_asignada_grupo');

            $agendas = DB::table('agenda.agenda')->whereIn('id_actividad_asignada_grupo', $idsGrupos);
            $idsAgenda = (clone $agendas)->pluck('id_agenda');
            $uuidsEntregados = (clone $agendas)->whereNotNull('uuid_archivo_subido')->pluck('uuid_archivo_subido');

            $idsRubrica = DB::table('agenda.rubrica')->where('id_actividad', $idActividad)->pluck('id_rubrica');

            DB::table('agenda.evaluacion')
                ->where(fn ($q) => $q->whereIn('id_agenda', $idsAgenda)->orWhereIn('id_rubrica', $idsRubrica))
                ->delete();
            DB::table('agenda.agenda')->whereIn('id_agenda', $idsAgenda)->delete();
            DB::table('agenda.integrante_grupo')->whereIn('id_actividad_asignada_grupo', $idsGrupos)->delete();
            DB::table('agenda.actividad_asignada_grupo')->whereIn('id_actividad_asignada_grupo', $idsGrupos)->delete();
            DB::table('agenda.rubrica')->where('id_actividad', $idActividad)->delete();

            $actividad->delete();

            // El contexto lo crea un trigger al insertar la actividad. Se borra
            // sólo si nadie más lo usa (roles, permisos especiales o hijos).
            if ($idContexto) {
                DB::delete(
                    'DELETE FROM usuario.contexto c WHERE c.id_contexto = ?
                       AND NOT EXISTS (SELECT 1 FROM usuario.usuario_rol_asignacion WHERE id_contexto = c.id_contexto)
                       AND NOT EXISTS (SELECT 1 FROM usuario.usuario_permiso_especial WHERE id_contexto = c.id_contexto)
                       AND NOT EXISTS (SELECT 1 FROM usuario.contexto h WHERE h.id_contexto_padre = c.id_contexto)',
                    [$idContexto]
                );
            }

            $uuidsArchivos = $uuidsEntregados->push($uuidEnunciado)->filter()->unique()->values();
            if ($uuidsArchivos->isNotEmpty()) {
                Archivo::whereIn('uuid_archivo', $uuidsArchivos)->update(['pendiente_de_borrado' => true]);
            }

            if ($emitirEventoPreActa && $idCurso !== null) {
                EstructuraEvaluativaModificada::dispatch(
                    idCurso: $idCurso,
                    motivo: 'ACTIVIDAD_ELIMINADA',
                    idActor: Auth::id(),
                );
            }
        });
    }

    // =========================================================================
    // ENUNCIADO DE LA ACTIVIDAD
    // =========================================================================

    /**
     * Sube/reemplaza el archivo de enunciado asociado a una actividad.
     *
     * Un solo archivo activo por actividad: si ya existe uno, se reemplaza
     * (el archivo anterior queda huérfano para limpieza asíncrona).
     *
     * El pipeline completo: ActivityFileRequest → ActivityArchiveHandler::store()
     * → ActivityArchiveService (valida tipo/tamaño, comprime) → Archivo DB →
     * uuid_archivo_enunciado en actividad.
     */
    public function subirEnunciado(ActivityFileRequest $request, Curso $curso, Actividad $actividad)
    {
        $this->assertActividadDeCurso($curso, $actividad);
        $this->assertPermisoEnActividad($curso, $actividad, [Permissions::ACTIVIDADES_EDITAR], 'SUBIDA_ENUNCIADO_SIN_PERMISO');

        try {
            $result = ActivityArchiveHandler::store(
                actividad: $actividad,
                file: $request->getFile(),
                fileName: $request->getFileName()
            );

            $actividad->uuid_archivo_enunciado = $result->uuidArchivo;
            $actividad->save();

            // Verificar que el campo persistió correctamente
            $actividad->refresh();

            Log::info('[DocenteActivity::subirEnunciado] Enunciado asignado', [
                'id_actividad' => $actividad->id_actividad,
                'uuid_archivo' => $result->uuidArchivo,
                'uuid_persistido_en_db' => $actividad->uuid_archivo_enunciado,
                'nombre_original' => $request->getFile()->getClientOriginalName(),
            ]);

            return redirect()->back()->with('success', 'Enunciado asignado correctamente.');
        } catch (FileValidationException $e) {
            return redirect()->back()->withErrors([
                'archivo' => 'El archivo no es válido: ' . $e->getMessage(),
            ]);
        } catch (VirusDetectedException $e) {
            return redirect()->back()->withErrors([
                'archivo' => 'Alerta de seguridad: se detectó un virus en el archivo.',
            ]);
        } catch (CompressionException $e) {
            return redirect()->back()->withErrors([
                'archivo' => 'Hubo un problema al comprimir el archivo.',
            ]);
        } catch (StorageException $e) {
            report($e);

            return redirect()->back()->withErrors([
                'archivo' => 'No se pudo guardar el archivo. ' . $e->getMessage(),
            ]);
        } catch (ArchiveException $e) {
            report($e);

            return redirect()->back()->withErrors([
                'archivo' => 'Error al procesar el archivo.',
            ]);
        } catch (\Throwable $e) {
            report($e);

            return redirect()->back()->withErrors([
                'archivo' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Descarga el archivo de enunciado de una actividad.
     *
     * Patrón idéntico a descargarEntrega() pero sin verificar grupo: el
     * enunciado es de nivel actividad completa.
     */
    public function descargarEnunciado(Curso $curso, Actividad $actividad)
    {
        $actividad->load('componente');
        $this->authorize('verSeccion', [$curso, SeccionesCurso::ACTIVIDADES]);
        $this->assertActividadDeCurso($curso, $actividad);

        Log::info('[DocenteActivity::descargarEnunciado] Solicitud', [
            'id_actividad' => $actividad->id_actividad,
            'uuid_archivo_enunciado' => $actividad->uuid_archivo_enunciado,
            'tiene_archivo' => $actividad->archivo !== null,
        ]);

        if (!$actividad->uuid_archivo_enunciado || !$actividad->archivo) {
            abort(404, 'Esta actividad no tiene enunciado asociado.');
        }

        $disk = config('files.storage.disk', 'local_archives');
        $rutaArchivo = Storage::disk($disk)->path($actividad->archivo->ruta_fisica);

        if (!file_exists($rutaArchivo)) {
            Log::warning('Archivo de enunciado no encontrado en disco', [
                'id_actividad' => $actividad->id_actividad,
                'ruta_fisica' => $actividad->archivo->ruta_fisica,
                'ruta_completa' => $rutaArchivo,
                'disk' => $disk,
            ]);
            abort(404, 'El archivo de enunciado no existe en el servidor.');
        }

        return response()->download(
            $rutaArchivo,
            $actividad->archivo->nombre_original,
            ['Content-Type' => $actividad->archivo->mime_type]
        );
    }

    /**
     * Retorna las actividades de un curso en formato JSON para el modal de programa.
     *
     * Nota: Las actividades se relacionan con cursos a través de la tabla seccion.
     *
     * @param  Curso  $curso  Curso cuyas actividades se solicitan
     * @return JsonResponse Array de actividades
     */
    public function actividadesJson(Curso $curso)
    {
        $this->authorize('verSeccion', [$curso, SeccionesCurso::ACTIVIDADES]);

        $actividades = Actividad::whereHas('componente', fn($q) => $q->where('id_curso', $curso->id_curso))
            ->orderBy('fecha_limite', 'asc')
            ->get(['id_actividad', 'nombre', 'fecha_limite', 'es_grupal']);

        return response()->json($actividades);
    }

    // =========================================================================
    // EVALUACIÓN / CALIFICACIÓN
    // =========================================================================

    /**
     * Centro de calificaciones (transversal a los cursos del docente).
     *
     * Lista los cursos del docente (titular o que imparte), sus componentes
     * visibles y, dentro de cada uno, las actividades evaluables. Desde aquí el
     * docente navega curso → componente → actividad → evaluar grupo.
     *
     * GET docente/calificaciones
     */
    public function centroCalificaciones()
    {
        /** @var Usuario $user */
        $user = Auth::user();
        // Null para quien califica sólo por permisos (ayudante, delegado).
        $idDocente = $user->docente?->id_docente;

        // Los cursos del portal: ficha y permisos, sin los que cursa como
        // alumno. El SuperAdmin, todos.
        $idsCursos = $user->isSuperAdmin()
            ? null
            : app(\App\Services\Docente\AccesoPortalDocente::class)->idsCursos($user);

        $cursos = Curso::when($idsCursos !== null, fn ($q) => $q->whereIn('id_curso', $idsCursos))
            ->whereNull('fecha_eliminacion')
            ->with(['asignacionPlan.asignatura', 'componentes' => function ($q) use ($idDocente) {
                // Sólo su propia fila de docente_componente (ninguna si no tiene ficha).
                $q->with(['tipoComponente', 'docenteComponentes' => fn ($dq) => $dq->where('id_docente', $idDocente ?? -1)]);
            }])
            ->orderByDesc('agno_real')
            ->orderByDesc('semestre_real')
            ->get();

        // Una sola consulta para las actividades de todos los componentes. Antes
        // se lanzaba una por componente de cada curso, anidada dentro del map
        // (B-8): un docente con seis cursos de tres componentes pagaba dieciocho.
        $componenteIds = $cursos
            ->flatMap(fn ($curso) => $curso->componentes->pluck('id_componente'))
            ->unique()
            ->values();

        $actividadesPorComponente = $componenteIds->isEmpty()
            ? collect()
            : Actividad::whereIn('id_componente', $componenteIds)
                ->withCount('actividadAsignadaGrupos')
                ->orderBy('fecha_limite', 'asc')
                ->get()
                ->groupBy('id_componente');

        // Avance por actividad (grupos que entregaron y esperan nota o
        // feedback), con el mismo criterio que la lista de actividades.
        $avance = app(AvanceEvaluacionService::class)->porActividad(
            $actividadesPorComponente->flatten(1)->pluck('id_actividad')
        );

        $data = $cursos->map(function ($curso) use ($idDocente, $user, $actividadesPorComponente, $avance) {
            $esTitularCurso = $idDocente !== null && $curso->id_docente_titular === $idDocente;

            $componentes = $curso->componentes
                ->filter(fn ($c) => $user->can(Permissions::ACTIVIDADES_VER, $c) || $user->can(Permissions::ACTIVIDADES_EVALUAR, $c))
                ->map(function ($c) use ($actividadesPorComponente, $avance) {
                    $actividades = $actividadesPorComponente
                        ->get($c->id_componente, collect())
                        ->map(fn ($a) => [
                            'id_actividad' => $a->id_actividad,
                            'nombre' => $a->nombre,
                            'tipo_actividad' => $a->tipo_actividad instanceof \BackedEnum ? $a->tipo_actividad->value : $a->tipo_actividad,
                            'es_grupal' => (bool) $a->es_grupal,
                            'fecha_limite' => $a->fecha_limite?->format('Y-m-d'),
                            'tiene_grupos' => $a->actividad_asignada_grupos_count > 0,
                            // Sumativas: por_calificar / calificados; formativas:
                            // por_revisar / revisados (evaluada = revisada).
                            'por_calificar' => $avance[$a->id_actividad]['por_calificar'] ?? 0,
                            'calificados' => $avance[$a->id_actividad]['calificados'] ?? 0,
                            'por_revisar' => $avance[$a->id_actividad]['por_revisar'] ?? 0,
                            'revisados' => $avance[$a->id_actividad]['revisados'] ?? 0,
                        ])
                        ->values();

                    return [
                        'id_componente' => $c->id_componente,
                        'tipo_componente' => $c->tipoComponente->tipo ?? 'N/A',
                        'imparte' => $c->docenteComponentes->isNotEmpty(),
                        'es_titular_componente' => (bool) ($c->docenteComponentes->first()?->es_titular),
                        'actividades' => $actividades,
                    ];
                })
                ->filter(fn ($c) => count($c['actividades']) > 0)
                ->sortBy('tipo_componente')
                ->values();

            return [
                'id_curso' => $curso->id_curso,
                'nombre' => $curso->nombre,
                // Igual que el menú lateral: «Asignatura Grupo A» y el código
                // de la asignatura; cod_curso es interno.
                'etiqueta' => $curso->etiqueta(),
                'letra_grupo' => $curso->letra_grupo,
                'cod_asignatura' => $curso->asignacionPlan?->asignatura?->cod_asignatura,
                'cod_curso' => $curso->cod_curso,
                'agno_real' => $curso->agno_real,
                'semestre_real' => $curso->semestre_real,
                'es_titular_curso' => $esTitularCurso,
                'componentes' => $componentes,
            ];
        })
            ->filter(fn ($c) => count($c['componentes']) > 0)
            ->values();

        return Inertia::render('docente/Calificaciones', [
            'cursos' => $data,
        ]);
    }

    /**
     * Muestra la vista de detalle/evaluación de una actividad (nueva UI):
     * grupos (actividad_asignada_grupo) con sus integrantes, notas e interacciones lazy.
     */
    public function showEvaluacion(Curso $curso, Actividad $actividad)
    {
        $this->authorize('verSeccion', [$curso, SeccionesCurso::ACTIVIDADES]);
        $this->assertActividadDeCurso($curso, $actividad);
        // La hoja de la actividad la abre quien tenga cualquier tarea sobre ella:
        // evaluar, gestionar grupos, dar feedback o descargar entregas. Antes sólo
        // `evaluar`, y quien recibía únicamente los permisos de grupos no llegaba.
        $this->assertPermisoEnActividad($curso, $actividad, $this->permisosHojaActividad(), 'VISTA_EVALUACION_SIN_PERMISO');

        $user = Auth::user();
        $esTitular = $user->docente !== null && $curso->id_docente_titular === $user->docente->id_docente;

        $actividad->load(['componente', 'unidad']);
        $puede = $this->capacidadesEnActividad($user, $curso, $actividad);

        // Aquí se reparaban al vuelo los grupos individuales faltantes, con un
        // bucle de consultas en cada carga de la pantalla (B-7). Ahora los crea
        // la escritura: al crear la actividad y al inscribir al estudiante
        // (evento en InscripcionCurso). Para los datos anteriores está el comando
        // `agenda:backfill-grupos-individuales`.

        $grupos = $this->gruposDeActividad($actividad);

        [$rubricaData, $rubricaId, $estadoRubrica] = $this->rubricaDeActividad($actividad);

        $tieneEvaluaciones = $actividad->hanComenzadoEvaluaciones();
        $puedeEditarRubrica = $puede['evaluar'] && !$tieneEvaluaciones;

        // Revisión «Mi UTAmed»: la hoja de la actividad ya no es una pantalla
        // aparte; es la fila desplegada de la lista de actividades del curso.
        return Inertia::render('docente/Actividades', $this->propsListaActividades($curso) + [
            'actividad' => $this->datosActividad($actividad, $esTitular, $puede),
            'grupos' => $grupos,
            'rubrica' => $rubricaData,
            'rubrica_id' => $rubricaId,
            'estado_rubrica' => $estadoRubrica,
            'tiene_evaluaciones' => $tieneEvaluaciones,
            'puede_editar_rubrica' => $puedeEditarRubrica,
            'interaccionesGrupo' => Inertia::lazy(function () {
                $grupoId = request('grupo_id') ?? session('agenda_grupo_id');
                if (!$grupoId) {
                    return [];
                }

                return (new LecturaAgendaService)->leerHilo(
                    Auth::id(),
                    (new ConversacionDocenteService)->hiloCompletoGrupo((int) $grupoId),
                );
            }),
        ]);
    }

    /**
     * La actividad tal como la usan la hoja desplegada y la agenda.
     */
    /**
     * @param array<string, bool> $puede Capacidades del usuario sobre la actividad
     *                                   ({@see AutorizaSobreActividad::capacidadesEnActividad()}).
     */
    private function datosActividad(Actividad $actividad, bool $esTitular, array $puede): array
    {
        $esSumativa = $actividad->esEvaluacionNumerica();
        $traeArchivo = $actividad->tipo_entrega !== 'presencial';

        return [
            'id_actividad' => $actividad->id_actividad,
            'nombre' => $actividad->nombre,
            'descripcion' => $actividad->descripcion ?? '',
            'fecha_limite' => $actividad->fecha_limite?->format('Y-m-d'),
            'es_sumativa' => $esSumativa,
            'es_examen' => $actividad->esExamen(),
            'tipo_actividad' => $actividad->tipo_actividad?->value,
            'trae_archivo' => $traeArchivo,
            'es_grupal' => (bool) $actividad->es_grupal,
            'max_integrantes' => $actividad->max_integrantes,
            'es_titular' => $esTitular,
            'puede' => $puede,
            'nro_dias_adicionales_para_bloqueo' => (int) ($actividad->nro_dias_adicionales_para_bloqueo ?? 0),
            // El enunciado se muestra junto a la rúbrica en «Sobre esta actividad».
            'archivo_enunciado' => $actividad->archivo ? [
                'nombre_original' => $actividad->archivo->nombre_original,
                'mime_type' => $actividad->archivo->mime_type,
                'peso_bytes' => $actividad->archivo->peso_bytes,
            ] : null,
        ];
    }

    /**
     * Grupos de la actividad con integrantes, nota, entrega vigente, feedback
     * y mensajes sin leer del docente, rotulados como se ven en pantalla.
     */
    private function gruposDeActividad(Actividad $actividad): \Illuminate\Support\Collection
    {
        // Mensajes que el docente aún no ha visto, por grupo: marcan el botón
        // de la agenda de cada uno (se borran al abrirla).
        $noLeidos = (new LecturaAgendaService)->noLeidosPorGrupo(
            Auth::id(),
            [TipoMensaje::MENSAJE_AL_PROFESOR->value, TipoMensaje::FEEDBACK->value],
            fn ($q) => $q->where('aag.id_actividad', $actividad->id_actividad),
        )->pluck('no_leidos', 'grupo');

        // Entregas vigentes (no canceladas) por grupo, para saber de un vistazo
        // quién entregó, cuándo y si llegó tarde. «Tarde» se mide contra la
        // fecha límite original: la holgura la ve sólo el docente.
        $entregasPorGrupo = Agenda::entregasVigentes()
            ->whereIn(
                'id_actividad_asignada_grupo',
                ActividadAsignadaGrupo::where('id_actividad', $actividad->id_actividad)
                    ->select('id_actividad_asignada_grupo')
            )
            ->orderBy('id_agenda')
            ->get(['id_agenda', 'id_actividad_asignada_grupo', 'fecha_envio'])
            ->groupBy('id_actividad_asignada_grupo');
        $limiteOriginal = $actividad->fecha_limite?->copy()->endOfDay();

        // Grupos con sus integrantes (modelo nuevo: actividad_asignada_grupo)
        $gruposActividad = ActividadAsignadaGrupo::where('id_actividad', $actividad->id_actividad)
            ->with(['integranteGrupos.estudiante.usuario'])
            ->get();

        // Grupos ya evaluados: en las formativas es lo que marca la entrega como
        // «Revisado» (mismo criterio que la lista). Escribir en la agenda no.
        $idsGrupo = $gruposActividad->pluck('id_actividad_asignada_grupo');
        $avance = new AvanceEvaluacionService;
        $evaluados = $avance->gruposEvaluados($idsGrupo);
        $calificaciones = $actividad->esEvaluacionNumerica() ? collect() : $avance->calificaciones($idsGrupo);

        $fotoIntranet = app(FotoIntranetService::class);

        $grupos = $gruposActividad
            ->map(function ($g) use ($actividad, $noLeidos, $entregasPorGrupo, $limiteOriginal, $evaluados, $calificaciones, $fotoIntranet) {
                $estadoCalculado = $g->calcularEstadoGrupo($actividad);

                $integrantes = $g->integranteGrupos
                    ->sortBy(fn($m) => $m->estudiante?->usuario?->nombre_apellidos_primero ?? '')
                    ->values()
                    ->map(fn($m) => [
                        'id_asignado_actividad' => $m->id_asignado_actividad,
                        'id_estudiante' => $m->id_estudiante,
                        'nota_individual' => $m->nota_individual !== null ? (float) $m->nota_individual : null,
                        'diferencia_decimas' => (float) ($m->diferencia_decimas ?? 0),
                        // `nombre1` trae a veces los dos nombres.
                        'nombre_pila' => Str::before(trim($m->estudiante?->usuario?->nombre1 ?? ''), ' '),
                        'nombre_completo' => $m->estudiante?->usuario?->nombre_apellidos_primero ?? '',
                        'url_foto' => $m->estudiante?->usuario?->rut
                            ? $fotoIntranet->getImagenPerfilURL($m->estudiante->usuario->rut)
                            : null,
                    ])->values();

                return [
                    'grupo' => $g->id_actividad_asignada_grupo,
                    'nombre_grupo' => $g->nombre_grupo,
                    'nota' => $g->nota,
                    'estado_actividad_asignada' => $estadoCalculado,
                    'nro_dias_adicionales_para_bloqueo_personal' => (int) ($g->nro_dias_adicionales_para_bloqueo_personal ?? 0),
                    'no_leidos' => (int) ($noLeidos[$g->id_actividad_asignada_grupo] ?? 0),
                    'evaluado' => $evaluados->has($g->id_actividad_asignada_grupo),
                    'calificacion' => $calificaciones->get($g->id_actividad_asignada_grupo),
                    'entrega' => (function () use ($g, $entregasPorGrupo, $limiteOriginal) {
                        $filas = $entregasPorGrupo->get($g->id_actividad_asignada_grupo);
                        $ultima = $filas?->last();

                        return $ultima ? [
                            // La entrega vigente: «Calificar» la evalúa directo.
                            'id_agenda' => $ultima->id_agenda,
                            'fecha' => $ultima->fecha_envio,
                            'fuera_de_plazo' => $limiteOriginal !== null
                                && \Carbon\Carbon::parse($ultima->fecha_envio)->gt($limiteOriginal),
                            'cantidad' => $filas->count(),
                        ] : null;
                    })(),
                    'integrantes' => $integrantes,
                ];
            });

        // Ordenar grupos: individual por apellido del estudiante, grupal por ID de grupo
        if (!$actividad->es_grupal) {
            $grupos = $grupos->sortBy(fn($g) => $g['integrantes'][0]['nombre_completo'] ?? '');
        } else {
            $grupos = $grupos->sortBy('grupo');
        }

        // Cómo se rotula cada grupo en pantalla (nombre del estudiante en las
        // individuales; nombre propio o «Grupo N» en las grupales). `grupo` sigue
        // siendo el id para las rutas, pero no se muestra.
        $grupos = $grupos->values()->map(fn ($g, $i) => $g + [
            'etiqueta' => ActividadAsignadaGrupo::etiqueta(
                (bool) $actividad->es_grupal,
                $g['nombre_grupo'],
                $g['integrantes'][0]['nombre_completo'] ?? null,
                $i + 1,
            ),
        ]);

        return $grupos;
    }

    /**
     * La rúbrica más reciente de la actividad: [rubrica, id_rubrica, estado].
     */
    private function rubricaDeActividad(Actividad $actividad): array
    {
        // 1. Autor: GitHub Copilot
        // 2. Fecha: 04/06/2025
        // 3. Se expone también id_rubrica para que el frontend pueda enviarlo al
        //    crear una evaluación sin necesidad de una consulta adicional.

        // Rúbrica: la más reciente asociada directamente a esta actividad
        $rubricaData = null;
        $rubricaId = null;
        $estadoRubrica = null;
        try {
            $rubricaModel = Rubrica::where('id_actividad', $actividad->id_actividad)
                ->orderByDesc('id_rubrica')
                ->first();
            $rubricaData = $rubricaModel?->rubrica;
            $rubricaId = $rubricaModel?->id_rubrica;
            $estadoRubrica = $rubricaModel?->estado_rubrica instanceof \BackedEnum
                ? $rubricaModel->estado_rubrica->value
                : (string) ($rubricaModel?->estado_rubrica ?? '');
        } catch (\Exception $e) {
            Log::warning('No se pudo cargar rúbrica para actividad ' . $actividad->id_actividad . ': ' . $e->getMessage());
        }

        return [$rubricaData, $rubricaId, $estadoRubrica];
    }

    /**
     * Agenda de un grupo como JSON, para abrirla en un modal fuera de la
     * pantalla de Actividades (Inicio del docente, ficha del estudiante): la
     * actividad, el grupo con su estado y nota, la rúbrica y la conversación.
     * Leerla marca los mensajes como vistos, igual que en Actividades.
     */
    public function agendaGrupo(Curso $curso, Actividad $actividad, int $grupo)
    {
        $this->authorize('verSeccion', [$curso, SeccionesCurso::ACTIVIDADES]);
        $this->assertActividadDeCurso($curso, $actividad);

        $actividad->load(['componente', 'unidad']);
        $datosGrupo = $this->gruposDeActividad($actividad)->firstWhere('grupo', $grupo);
        abort_if($datosGrupo === null, 404, 'El grupo no pertenece a la actividad.');

        $user = Auth::user();
        $idDocente = $user->docente?->id_docente;
        [$rubricaData, $rubricaId] = $this->rubricaDeActividad($actividad);
        $curso->loadMissing('asignacionPlan.asignatura');

        return response()->json([
            'curso' => [
                'id_curso' => $curso->id_curso,
                'nombre' => $curso->asignacionPlan?->asignatura?->nombre ?? $curso->nombre,
            ],
            'actividad' => $this->datosActividad(
                $actividad,
                $idDocente !== null && $curso->id_docente_titular === $idDocente,
                $this->capacidadesEnActividad($user, $curso, $actividad),
            ),
            'grupo' => $datosGrupo,
            'rubrica' => $rubricaData,
            'rubrica_id' => $rubricaId,
            'interacciones' => (new LecturaAgendaService)->leerHilo(
                Auth::id(),
                (new ConversacionDocenteService)->hiloCompletoGrupo($grupo),
            ),
        ]);
    }

    /**
     * Crea una rúbrica (esqueleto de evaluación) en el contexto del curso.
     * La rúbrica NO se vincula a una actividad específica; se usa al generar evaluaciones.
     */
    public function storeRubrica(Request $request, Curso $curso)
    {
        $this->authorize('verSeccion', [$curso, SeccionesCurso::ACTIVIDADES]);

        $actividad = Actividad::findOrFail($request->integer('id_actividad'));
        $this->assertActividadDeCurso($curso, $actividad);
        $this->assertPuedeEditarEvaluacion($curso, $actividad);

        if ($actividad->hanComenzadoEvaluaciones()) {
            return redirect()->route('docente.cursos.actividades.evaluacion', [
                'curso' => $curso->id_curso,
                'actividad' => $actividad->id_actividad,
            ])->withErrors([
                'error' => 'No se puede editar la rúbrica porque ya han comenzado las evaluaciones de esta actividad.',
                'rubrica' => 'No se puede editar la rúbrica porque ya han comenzado las evaluaciones de esta actividad.',
            ]);
        }

        $rubricaInput = $request->input('rubrica');
        $puntajeTotal = isset($rubricaInput['detalles_evaluacion']['puntaje_total'])
            ? (float) $rubricaInput['detalles_evaluacion']['puntaje_total']
            : null;

        $rules = [
            'rubrica' => 'required|array',
            'rubrica.niveles' => ['required', 'array', 'min:1', $this->reglaPonderacionCompleta()],
            'rubrica.niveles.*.ponderacion' => 'required|numeric|min:0|max:100',
            'rubrica.detalles_evaluacion' => 'required|array',
            'id_actividad' => 'required|integer',
        ];

        if (!empty($rubricaInput['columnas']) && is_array($rubricaInput['columnas'])) {
            $rules['rubrica.columnas'] = ['array', $this->reglaPuntajesMonotonos()];
        }

        if (!$actividad->esEvaluacionNumerica() && !empty($rubricaInput['detalles_evaluacion']['escala_evaluacion'])) {
            $rules['rubrica.detalles_evaluacion.escala_evaluacion'] = ['array', $this->reglaEscalaFormativaAlcanzable($puntajeTotal)];
        }

        $request->validate($rules);

        $idActividad = $actividad->id_actividad;

        try {
            $existente = Rubrica::where('id_actividad', $idActividad)
                ->orderByDesc('id_rubrica')
                ->first();

            if ($existente) {
                if ($existente->estaBloqueadaParaEdicion()) {
                    return redirect()->route('docente.cursos.actividades.evaluacion', [
                        'curso' => $curso->id_curso,
                        'actividad' => $actividad->id_actividad,
                    ])->withErrors([
                        'error' => 'No se puede editar la rúbrica porque ya han comenzado las evaluaciones de esta actividad.',
                        'rubrica' => 'No se puede editar la rúbrica porque ya han comenzado las evaluaciones de esta actividad.',
                    ]);
                }

                $existente->update(['rubrica' => $request->input('rubrica')]);
            } else {
                Rubrica::create([
                    'rubrica' => $request->input('rubrica'),
                    'estado_rubrica' => EstadoRubrica::POSTULADA,
                    'id_actividad' => $idActividad,
                ]);
            }
        } catch (\Exception $e) {
            Log::error('Error al guardar rúbrica: ' . $e->getMessage());

            return redirect()->route('docente.cursos.actividades.evaluacion', [
                'curso' => $curso->id_curso,
                'actividad' => $actividad->id_actividad,
            ])->withErrors(['error' => 'Error al guardar la rúbrica.']);
        }

        return redirect()->route('docente.cursos.actividades.evaluacion', [
            'curso' => $curso->id_curso,
            'actividad' => $actividad->id_actividad,
        ])->with('success', 'Rúbrica guardada correctamente.');
    }

    /**
     * Regla: los puntajes de las columnas/niveles deben ser monótonos estrictos (crecientes o decrecientes)
     * sin valores duplicados y no negativos.
     */
    private function reglaPuntajesMonotonos(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (!is_array($value) || count($value) < 2) {
                return;
            }

            $puntos = [];
            foreach ($value as $col) {
                if (!is_array($col) || !isset($col['puntos']) || !is_numeric($col['puntos'])) {
                    return;
                }
                $p = (float) $col['puntos'];
                if ($p < 0) {
                    $fail('Los puntajes de los niveles deben ser números mayores o iguales a 0.');

                    return;
                }
                $puntos[] = $p;
            }

            $isAsc = true;
            $isDesc = true;
            for ($i = 1; $i < count($puntos); $i++) {
                if ($puntos[$i] <= $puntos[$i - 1]) {
                    $isAsc = false;
                }
                if ($puntos[$i] >= $puntos[$i - 1]) {
                    $isDesc = false;
                }
            }

            if (!$isAsc && !$isDesc) {
                $fail('Los puntajes de los niveles deben estar ordenados de forma estrictamente creciente o decreciente sin valores repetidos.');
            }
        };
    }

    /**
     * Regla: en evaluaciones formativas, la escala cualitativa no puede exigir puntajes mínimos
     * superiores al puntaje total alcanzable de la rúbrica.
     */
    private function reglaEscalaFormativaAlcanzable(?float $puntajeTotal): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($puntajeTotal): void {
            if (!is_array($value)) {
                return;
            }

            $maxAlcanzable = $puntajeTotal ?? 0.0;
            foreach ($value as $escala) {
                if (!is_array($escala) || !isset($escala['puntaje_minimo'])) {
                    continue;
                }
                $minimo = (float) $escala['puntaje_minimo'];
                if ($minimo < 0) {
                    $fail('Los puntajes mínimos de la escala de evaluación deben ser mayores o iguales a 0.');

                    return;
                }
                if ($minimo > $maxAlcanzable) {
                    $fail("Los puntajes mínimos de la escala de evaluación no pueden superar el puntaje total de la rúbrica ({$maxAlcanzable} pts).");

                    return;
                }
            }
        };
    }

    /**
     * Regla: las ponderaciones de los criterios deben sumar exactamente 100 %.
     *
     * Se valida también en el servidor —el editor ya deshabilita el botón—
     * porque el frontend es una conveniencia para quien usa la pantalla, no una
     * garantía: la ruta acepta cualquier POST autenticado, y una rúbrica cuyas
     * ponderaciones no cierran es un dato inválido que quedaría guardado y
     * saldría a la luz recién al calificar.
     *
     * La suma se redondea a dos decimales antes de comparar. No es cosmética:
     * 33.34 + 33.33 + 33.33 da 100.00000000000001 en coma flotante, y sin
     * redondear se rechazaría justo el reparto que ofrece el propio editor.
     */
    private function reglaPonderacionCompleta(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (!is_array($value)) {
                return;
            }

            $suma = 0.0;
            foreach ($value as $nivel) {
                // Un criterio sin ponderación numérica ya lo rechaza la regla
                // por campo; aquí se ignora para no acumular dos mensajes sobre
                // el mismo problema.
                if (is_array($nivel) && is_numeric($nivel['ponderacion'] ?? null)) {
                    $suma += (float) $nivel['ponderacion'];
                }
            }

            $suma = round($suma, 2);

            if ($suma !== 100.0) {
                $fail("Las ponderaciones de los criterios deben sumar exactamente 100 % (suman {$suma} %).");
            }
        };
    }

    /**
     * Elimina un grupo (ActividadAsignadaGrupo) y todos sus integrantes.
     *
     * Si el grupo ya fue evaluado, se prohíbe la eliminación para no perder notas.
     * Si no ha sido evaluado, se limpian las dependencias en agenda.agenda (mensajes
     * y entregas no evaluadas), marcando archivos para borrado asíncrono, y luego
     * se elimina el grupo e integrantes sin violar la FK restrictiva.
     */
    public function eliminarGrupo(Curso $curso, Actividad $actividad, int $grupo)
    {
        $this->authorize('entrar', $curso);

        $this->assertActividadDeCurso($curso, $actividad);
        $this->assertPuedeEditarEvaluacion($curso, $actividad, Permissions::ACTIVIDADES_GRUPOS_ELIMINAR, Permissions::ACTIVIDADES_EVALUAR);

        $grupoModel = ActividadAsignadaGrupo::where('id_actividad_asignada_grupo', $grupo)
            ->where('id_actividad', $actividad->id_actividad)
            ->firstOrFail();

        if ($grupoModel->yaFueEvaluado()) {
            return redirect()->back()->withErrors([
                'error' => 'No se puede eliminar un grupo que ya tiene evaluación.',
            ]);
        }

        return DB::transaction(function () use ($grupoModel) {
            $idGrupo = $grupoModel->id_actividad_asignada_grupo;

            $agendas = DB::table('agenda.agenda')->where('id_actividad_asignada_grupo', $idGrupo);
            $idsAgenda = (clone $agendas)->pluck('id_agenda');
            $uuidsArchivos = (clone $agendas)->whereNotNull('uuid_archivo_subido')->pluck('uuid_archivo_subido');

            if ($idsAgenda->isNotEmpty()) {
                DB::table('agenda.evaluacion')->whereIn('id_agenda', $idsAgenda)->delete();
                DB::table('agenda.agenda')->whereIn('id_agenda', $idsAgenda)->delete();
            }

            if ($uuidsArchivos->isNotEmpty()) {
                Archivo::whereIn('uuid_archivo', $uuidsArchivos)->update(['pendiente_de_borrado' => true]);
            }

            IntegranteGrupo::where('id_actividad_asignada_grupo', $idGrupo)->delete();
            $grupoModel->delete();

            return redirect()->back()->with('success', 'Grupo eliminado correctamente.');
        });
    }

    /**
     * Quita un estudiante de un grupo (IntegranteGrupo).
     */
    public function quitarEstudianteDeGrupo(Curso $curso, Actividad $actividad, int $grupo, int $estudiante)
    {
        $this->authorize('entrar', $curso);

        $this->assertActividadDeCurso($curso, $actividad);
        $this->assertPuedeEditarEvaluacion($curso, $actividad, Permissions::ACTIVIDADES_GRUPOS_EDITAR, Permissions::ACTIVIDADES_EVALUAR);

        $grupoModel = ActividadAsignadaGrupo::where('id_actividad_asignada_grupo', $grupo)
            ->where('id_actividad', $actividad->id_actividad)
            ->firstOrFail();

        $integrante = IntegranteGrupo::where('id_actividad_asignada_grupo', $grupo)
            ->where('id_estudiante', $estudiante)
            ->firstOrFail();

        $teniaNotaEfectiva = $integrante->nota_individual !== null || $grupoModel->nota !== null;

        DB::transaction(function () use ($curso, $actividad, $integrante, $estudiante, $teniaNotaEfectiva) {
            $integrante->delete();

            if ($teniaNotaEfectiva && $actividad->esEvaluacionNumerica() && (bool) $actividad->visible) {
                NotaCursoModificada::dispatch(
                    idCurso: $curso->id_curso,
                    idActividad: $actividad->id_actividad,
                    idEstudiante: $estudiante,
                    idActor: Auth::id(),
                );
            }
        });

        return redirect()->back()->with('success', 'Estudiante quitado del grupo.');
    }

    /**
     * Calcula la nota individual a partir de la nota grupal y las décimas de ajuste.
     *
     * Regla de negocio: nota_individual = nota_grupal + diferencia_decimas, acotada
     * al rango [1.0, 7.0]. `diferencia_decimas` (numeric(2,1)) guarda el delta decimal
     * real (ej. 0.3 = +tres décimas, -0.2 = -dos décimas). Si la nota grupal aún no
     * existe, la individual queda nula.
     */
    private function calcularNotaIndividual(?float $notaGrupal, ?float $decimas): ?float
    {
        if ($notaGrupal === null) {
            return null;
        }

        $nota = $notaGrupal + (float) ($decimas ?? 0);

        return round(max(1.0, min(7.0, $nota)), 1);
    }

    /**
     * Actualiza las décimas de un integrante y recalcula su nota individual.
     *
     * La nota individual se deriva siempre de la nota grupal vigente más el ajuste
     * de décimas (no se edita a mano), con tope 1.0–7.0.
     */
    public function updateIntegrante(Request $request, Curso $curso, Actividad $actividad, int $grupo, IntegranteGrupo $asignado)
    {
        $this->authorize('entrar', $curso);
        $this->assertActividadDeCurso($curso, $actividad);
        // Las décimas cambian la nota individual: es calificar, no gestionar
        // grupos (antes bastaba `actividades/grupos:editar`).
        $this->assertPuedeEditarEvaluacion($curso, $actividad);

        if ($asignado->id_actividad_asignada_grupo !== $grupo) {
            abort(404, 'Integrante no encontrado en este grupo.');
        }

        $validated = $request->validate([
            'diferencia_decimas' => 'required|numeric|min:-9.9|max:9.9',
        ]);

        $grupoModel = ActividadAsignadaGrupo::where('id_actividad_asignada_grupo', $grupo)
            ->where('id_actividad', $actividad->id_actividad)
            ->firstOrFail();

        $notaAnterior      = $asignado->nota_individual !== null ? (float) $asignado->nota_individual : null;
        $decimasAnteriores = $asignado->diferencia_decimas !== null ? (float) $asignado->diferencia_decimas : null;
        $decimasNuevas     = (float) $validated['diferencia_decimas'];
        $notaIndividual    = $this->calcularNotaIndividual($grupoModel->nota, $decimasNuevas);

        DB::transaction(function () use ($curso, $actividad, $asignado, $notaAnterior, $notaIndividual, $decimasAnteriores, $decimasNuevas) {
            $datos = [
                'diferencia_decimas' => $decimasNuevas,
                'nota_individual'    => $notaIndividual,
            ];
            if ($notaIndividual !== null) {
                $datos['nota_cierre_automatica'] = false;
            }
            $asignado->update($datos);

            $curso->registrarCambioNota(
                actividad: $actividad,
                integrante: $asignado,
                notaAnterior: $notaAnterior,
                notaNueva: $notaIndividual,
                decimasAnteriores: $decimasAnteriores,
                decimasNuevas: $decimasNuevas,
                origen: OrigenHistorialNota::AJUSTE_DECIMAS,
                actor: Auth::user(),
            );

            $huboCambioNota = ($notaAnterior === null) !== ($notaIndividual === null)
                || ($notaAnterior !== null && $notaIndividual !== null && round($notaAnterior, 2) !== round($notaIndividual, 2));

            if ($huboCambioNota && $actividad->esEvaluacionNumerica()) {
                NotaCursoModificada::dispatch(
                    idCurso: $curso->id_curso,
                    idActividad: $actividad->id_actividad,
                    idEstudiante: $asignado->id_estudiante,
                    idActor: Auth::id(),
                );
            }
        });

        // La escala va de 1,0 a 7,0: un +0,1 sobre un 7,0 no cambia nada y antes
        // no se avisaba, así que parecía que el botón no había funcionado.
        $mensaje = 'Nota individual actualizada.';
        if ($grupoModel->nota !== null && $notaIndividual !== null
            && abs(((float) $grupoModel->nota + (float) $validated['diferencia_decimas']) - $notaIndividual) > 0.04) {
            $mensaje = 'Nota individual actualizada: queda en '.number_format($notaIndividual, 1, ',', '')
                .' porque la escala va de 1,0 a 7,0.';
        }

        return redirect()->back()->with('success', $mensaje);
    }

    /**
     * Recalcula la nota individual de todos los integrantes de un grupo a partir
     * de la nota grupal vigente y las décimas ya registradas de cada uno.
     *
     * Sirve para refrescar las notas individuales (snapshot) cuando la nota grupal
     * cambió después de haberlas calculado.
     */
    public function recalcularNotasIndividuales(Curso $curso, Actividad $actividad, int $grupo)
    {
        $this->authorize('entrar', $curso);
        $this->assertActividadDeCurso($curso, $actividad);
        $this->assertPuedeEditarEvaluacion($curso, $actividad);

        $grupoModel = ActividadAsignadaGrupo::where('id_actividad_asignada_grupo', $grupo)
            ->where('id_actividad', $actividad->id_actividad)
            ->firstOrFail();

        DB::transaction(function () use ($curso, $actividad, $grupoModel) {
            $miembros = $grupoModel->miembros;
            $huboCambio = false;

            foreach ($miembros as $miembro) {
                $notaAnterior = $miembro->nota_individual !== null ? (float) $miembro->nota_individual : null;
                $decimas      = $miembro->diferencia_decimas !== null ? (float) $miembro->diferencia_decimas : null;
                $notaNueva    = $this->calcularNotaIndividual($grupoModel->nota, (float) ($miembro->diferencia_decimas ?? 0));

                $datos = ['nota_individual' => $notaNueva];
                if ($notaNueva !== null) {
                    $datos['nota_cierre_automatica'] = false;
                }
                $miembro->update($datos);

                if (($notaAnterior === null) !== ($notaNueva === null)
                    || ($notaAnterior !== null && $notaNueva !== null && round($notaAnterior, 2) !== round($notaNueva, 2))) {
                    $huboCambio = true;
                }

                $curso->registrarCambioNota(
                    actividad: $actividad,
                    integrante: $miembro,
                    notaAnterior: $notaAnterior,
                    notaNueva: $notaNueva,
                    decimasAnteriores: $decimas,
                    decimasNuevas: $decimas,
                    origen: OrigenHistorialNota::RECALCULO_INDIVIDUAL,
                    actor: Auth::user(),
                );
            }

            if ($huboCambio && $actividad->esEvaluacionNumerica()) {
                NotaCursoModificada::dispatch(
                    idCurso: $curso->id_curso,
                    idActividad: $actividad->id_actividad,
                    idEstudiante: $miembros->count() === 1 ? $miembros->first()->id_estudiante : null,
                    idActor: Auth::id(),
                );
            }
        });

        return redirect()->back()->with('success', 'Notas individuales recalculadas desde la nota grupal.');
    }

    // =========================================================================
    // GESTIÓN DE GRUPOS
    // =========================================================================

    /**
     * Actualiza la configuración de un grupo (ej: holgura personal o nombre del grupo)
     */
    public function updateGrupo(Request $request, Curso $curso, Actividad $actividad, int $grupo)
    {
        $this->authorize('entrar', $curso);
        $this->assertActividadDeCurso($curso, $actividad);
        $this->assertPuedeEditarEvaluacion($curso, $actividad, Permissions::ACTIVIDADES_GRUPOS_EDITAR, Permissions::ACTIVIDADES_EVALUAR);

        $validated = $request->validate([
            'nro_dias_adicionales_para_bloqueo_personal' => 'nullable|integer|min:0',
            'nombre_grupo' => 'nullable|string|max:100',
        ]);

        $grupoModel = ActividadAsignadaGrupo::where('id_actividad_asignada_grupo', $grupo)
            ->where('id_actividad', $actividad->id_actividad)
            ->firstOrFail();

        $grupoModel->update($validated);

        return redirect()->back()->with('success', 'Configuración del grupo actualizada correctamente.');
    }

    /**
     * Crea un nuevo grupo para una actividad grupal
     * Solo acepta estudiantes inscritos en el curso
     */
    public function crearGrupo(Request $request, Curso $curso, Actividad $actividad)
    {
        $this->authorize('entrar', $curso);

        // Verificar que la actividad pertenece a este curso
        $this->assertActividadDeCurso($curso, $actividad);
        $this->assertPuedeEditarEvaluacion($curso, $actividad, Permissions::ACTIVIDADES_GRUPOS_CREAR, Permissions::ACTIVIDADES_EVALUAR);

        if (!$actividad->visible) {
            return redirect()->back()->withErrors(['error' => 'No se pueden crear grupos en una actividad oculta.']);
        }

        // Verificar que la actividad es grupal
        if (!$actividad->es_grupal) {
            return redirect()->back()->withErrors(['error' => 'Esta actividad no es grupal.']);
        }

        $validated = $request->validate([
            'nombre_grupo' => 'nullable|string|max:100',
            'estudiantes' => 'required|array|min:1',
            'estudiantes.*' => 'required|integer',
        ]);

        if (count($validated['estudiantes']) !== count(array_unique($validated['estudiantes']))) {
            return redirect()->back()->withErrors([
                'error' => 'No se pueden incluir estudiantes duplicados en el grupo.',
            ]);
        }

        // Verificar que no haya más integrantes que el máximo permitido
        if (count($validated['estudiantes']) > $actividad->max_integrantes) {
            return redirect()->back()->withErrors([
                'error' => "No se pueden agregar más de {$actividad->max_integrantes} estudiantes.",
            ]);
        }

        // Verificar que ningún estudiante pertenezca ya a otro grupo de esta actividad
        $yaAsignados = IntegranteGrupo::whereHas('actividadAsignadaGrupo', function ($q) use ($actividad) {
            $q->where('id_actividad', $actividad->id_actividad);
        })->whereIn('id_estudiante', $validated['estudiantes'])->exists();

        if ($yaAsignados) {
            return redirect()->back()->withErrors([
                'error' => 'Uno o más estudiantes ya pertenecen a otro grupo de esta actividad.',
            ]);
        }

        // Verificar que todos los estudiantes están inscritos en el curso
        $estudiantesInscritos = InscripcionCurso::where('id_curso', $curso->id_curso)
            ->whereIn('id_estudiante', $validated['estudiantes'])
            ->count();

        if ($estudiantesInscritos !== count($validated['estudiantes'])) {
            return redirect()->back()->withErrors([
                'error' => 'Algunos estudiantes no están inscritos en este curso.',
            ]);
        }

        try {
            DB::beginTransaction();

            // Crear grupo
            $grupo = ActividadAsignadaGrupo::create([
                'id_actividad' => $actividad->id_actividad,
                // Se validaba pero no se guardaba: el nombre propio del grupo se perdía al crearlo.
                'nombre_grupo' => filled($validated['nombre_grupo'] ?? null) ? trim($validated['nombre_grupo']) : null,
                'estado_actividad_asignada' => 'PLANIFICADA',
            ]);

            // Agregar integrantes al grupo
            foreach ($validated['estudiantes'] as $id_estudiante) {
                IntegranteGrupo::create([
                    'id_actividad_asignada_grupo' => $grupo->id_actividad_asignada_grupo,
                    'id_estudiante' => $id_estudiante,
                ]);
            }

            DB::commit();

            return redirect()->back()->with('success', 'Grupo creado correctamente.');
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error creating group: ' . $e->getMessage());

            return redirect()->back()->withErrors(['error' => 'Error al crear el grupo.']);
        }
    }

    /**
     * Agrega un estudiante a un grupo existente
     */
    public function agregarEstudianteAGrupo(Request $request, Curso $curso, Actividad $actividad, int $grupo)
    {
        $this->authorize('entrar', $curso);

        // Verificar que la actividad pertenece a este curso
        $this->assertActividadDeCurso($curso, $actividad);
        $this->assertPuedeEditarEvaluacion($curso, $actividad, Permissions::ACTIVIDADES_GRUPOS_EDITAR, Permissions::ACTIVIDADES_EVALUAR);

        // Obtener el grupo
        $actividadGrupo = ActividadAsignadaGrupo::where('id_actividad_asignada_grupo', $grupo)
            ->where('id_actividad', $actividad->id_actividad)
            ->first();

        if (!$actividadGrupo) {
            return redirect()->back()->withErrors(['error' => 'Grupo no encontrado.']);
        }

        $validated = $request->validate([
            'id_estudiante' => 'required|integer',
        ]);

        // Verificar que el estudiante está inscrito en el curso
        $estaInscrito = InscripcionCurso::where('id_curso', $curso->id_curso)
            ->where('id_estudiante', $validated['id_estudiante'])
            ->exists();

        if (!$estaInscrito) {
            return redirect()->back()->withErrors(['error' => 'El estudiante no está inscrito en este curso.']);
        }

        // Verificar que el estudiante no esté ya en algún grupo de esta actividad
        $yaEnActividad = IntegranteGrupo::whereHas('actividadAsignadaGrupo', function ($q) use ($actividad) {
            $q->where('id_actividad', $actividad->id_actividad);
        })->where('id_estudiante', $validated['id_estudiante'])->exists();

        if ($yaEnActividad) {
            return redirect()->back()->withErrors(['error' => 'El estudiante ya pertenece a un grupo en esta actividad.']);
        }

        // Verificar que no se exceda el máximo de integrantes
        $miembrosActuales = IntegranteGrupo::where('id_actividad_asignada_grupo', $grupo)->count();
        if ($miembrosActuales >= $actividad->max_integrantes) {
            return redirect()->back()->withErrors([
                'error' => "El grupo ya tiene el máximo de {$actividad->max_integrantes} integrantes.",
            ]);
        }

        try {
            DB::transaction(function () use ($curso, $actividad, $grupo, $actividadGrupo, $validated) {
                IntegranteGrupo::create([
                    'id_actividad_asignada_grupo' => $grupo,
                    'id_estudiante' => $validated['id_estudiante'],
                ]);

                if ($actividadGrupo->nota !== null && $actividad->esEvaluacionNumerica() && (bool) $actividad->visible) {
                    NotaCursoModificada::dispatch(
                        idCurso: $curso->id_curso,
                        idActividad: $actividad->id_actividad,
                        idEstudiante: (int) $validated['id_estudiante'],
                        idActor: Auth::id(),
                    );
                }
            });

            return redirect()->back()->with('success', 'Estudiante agregado al grupo.');
        } catch (\Exception $e) {
            Log::error('Error adding student to group: ' . $e->getMessage());

            return redirect()->back()->withErrors(['error' => 'No se pudo agregar el estudiante.']);
        }
    }

    /**
     * Obtiene los grupos de una actividad con sus integrantes
     */
    public function gruposPorActividad(Curso $curso, Actividad $actividad)
    {
        $this->authorize('entrar', $curso);

        // Verificar que la actividad pertenece a este curso
        $this->assertActividadDeCurso($curso, $actividad);
        // Antes bastaba ser miembro del curso: el docente de un componente leía
        // las notas de los grupos de cualquier otro.
        $this->assertPermisoEnActividad($curso, $actividad, [
            Permissions::ACTIVIDADES_GRUPOS_VER,
            Permissions::ACTIVIDADES_EVALUAR,
            Permissions::ACTIVIDADES_VER,
        ], 'LECTURA_GRUPOS_SIN_PERMISO');

        /** @var Collection<ActividadAsignadaGrupo> */
        $grupos = ActividadAsignadaGrupo::where('id_actividad', $actividad->id_actividad)
            ->with(['miembros.estudiante.usuario'])
            ->get();

        $gruposFormateados = $grupos->map(function ($grupo) use ($actividad) {
            return [
                'grupo' => $grupo->id_actividad_asignada_grupo,
                'nota' => $grupo->nota,
                'estado_actividad_asignada' => $grupo->calcularEstadoGrupo($actividad),
                'integrantes' => $grupo->getMiembrosConDetalles(),
                'cantidad_integrantes' => $grupo->miembros->count(),
            ];
        });

        return response()->json($gruposFormateados);
    }

    /**
     * Lista los grupos de una actividad origen (del mismo curso) con el detalle
     * de sus integrantes, marcando cuáles siguen inscritos en el curso. Alimenta
     * el paso 2 del modal "Reutilizar grupos": el docente ve cómo quedó cada
     * grupo antes de elegir cuáles copiar, porque no todos se mantienen intactos
     * de una actividad a otra (integrantes que se desinscribieron, grupos que se
     * desintegraron, etc.).
     */
    public function gruposDeActividadOrigen(Curso $curso, Actividad $actividad, Actividad $origen)
    {
        $this->authorize('entrar', $curso);
        $this->assertActividadDeCurso($curso, $actividad);
        $this->assertPuedeEditarEvaluacion($curso, $actividad, Permissions::ACTIVIDADES_GRUPOS_CREAR, Permissions::ACTIVIDADES_EVALUAR);

        if ($origen->componente?->id_curso !== $curso->id_curso) {
            abort(404, 'La actividad origen no pertenece a este curso.');
        }
        $this->assertPermisoEnActividad($curso, $origen, [
            Permissions::ACTIVIDADES_GRUPOS_VER,
            Permissions::ACTIVIDADES_EVALUAR,
            Permissions::ACTIVIDADES_VER,
        ], 'LECTURA_GRUPOS_SIN_PERMISO');

        $idsInscritos = InscripcionCurso::where('id_curso', $curso->id_curso)
            ->pluck('id_estudiante');

        $grupos = ActividadAsignadaGrupo::where('id_actividad', $origen->id_actividad)
            ->with('miembros.estudiante.usuario')
            ->orderBy('id_actividad_asignada_grupo')
            ->get()
            ->map(function ($g, $i) use ($idsInscritos) {
                $integrantes = $g->miembros
                    ->sortBy(fn ($m) => $m->estudiante?->usuario?->nombre_apellidos_primero ?? '')
                    ->values()
                    ->map(fn ($m) => [
                        'id_estudiante' => $m->id_estudiante,
                        'nombre_completo' => $m->estudiante?->usuario?->nombre_apellidos_primero ?? '',
                        'inscrito' => $idsInscritos->contains($m->id_estudiante),
                    ])->values();

                return [
                    'grupo' => $g->id_actividad_asignada_grupo,
                    'etiqueta' => ActividadAsignadaGrupo::etiqueta(true, $g->nombre_grupo, null, $i + 1),
                    'integrantes' => $integrantes,
                    'cantidad_integrantes' => $integrantes->count(),
                    'cantidad_vigentes' => $integrantes->where('inscrito', true)->count(),
                ];
            })
            ->values();

        return response()->json($grupos);
    }

    /**
     * Copia a la actividad actual los grupos que el docente eligió de una
     * actividad origen del mismo curso (paso 2 del modal "Reutilizar grupos").
     *
     * El docente elige los grupos (`grupos`); qué se copia y qué no lo decide
     * {@see CopiaGruposService}.
     */
    public function copiarGruposDeActividad(Request $request, Curso $curso, Actividad $actividad, CopiaGruposService $copia)
    {
        $this->authorize('entrar', $curso);

        // Verificar que la actividad actual pertenece a este curso
        $this->assertActividadDeCurso($curso, $actividad);
        $this->assertPuedeEditarEvaluacion($curso, $actividad, Permissions::ACTIVIDADES_GRUPOS_CREAR, Permissions::ACTIVIDADES_EVALUAR);

        if (!$actividad->visible) {
            return redirect()->back()->withErrors(['error' => 'No se pueden copiar grupos a una actividad oculta.']);
        }

        // Verificar que la actividad es grupal
        if (!$actividad->es_grupal) {
            return redirect()->back()->withErrors(['error' => 'Esta actividad no es grupal.']);
        }

        $validated = $request->validate([
            'id_actividad_origen' => 'required|integer|exists:actividad,id_actividad',
            'grupos' => 'required|array|min:1',
            'grupos.*' => 'required|integer',
        ]);

        $actividadOrigen = Actividad::find($validated['id_actividad_origen']);

        // Verificar que la actividad origen pertenece al mismo curso
        if ($actividadOrigen->componente?->id_curso !== $curso->id_curso) {
            return redirect()->back()->withErrors(['error' => 'La actividad origen no pertenece a este curso.']);
        }

        if (!$actividadOrigen->es_grupal) {
            return redirect()->back()->withErrors(['error' => 'La actividad origen no es grupal.']);
        }

        $this->assertPermisoEnActividad($curso, $actividadOrigen, [
            Permissions::ACTIVIDADES_GRUPOS_VER,
            Permissions::ACTIVIDADES_EVALUAR,
            Permissions::ACTIVIDADES_VER,
        ], 'LECTURA_GRUPOS_SIN_PERMISO');

        try {
            $resultado = $copia->copiar($actividadOrigen, $actividad, $validated['grupos'], $curso->id_curso);
        } catch (\Exception $e) {
            Log::error('Error copying groups: ' . $e->getMessage());

            return redirect()->back()->withErrors(['error' => 'No se pudieron copiar los grupos.']);
        }

        $mensaje = CopiaGruposService::resumen($resultado);

        return $resultado['copiados'] > 0
            ? redirect()->back()->with('success', $mensaje)
            : redirect()->back()->withErrors(['error' => $mensaje]);
    }

    /**
     * Copia grupos de esta actividad a otras del mismo curso, de una vez
     * (Gestión de grupos, «Copiar a otras actividades»). Vale aunque el destino
     * ya tenga entregas: sus grupos no se tocan.
     */
    public function copiarGruposAOtras(Request $request, Curso $curso, Actividad $actividad, CopiaGruposService $copia)
    {
        $this->authorize('entrar', $curso);
        $this->assertActividadDeCurso($curso, $actividad);
        $this->assertPermisoEnActividad($curso, $actividad, [
            Permissions::ACTIVIDADES_GRUPOS_VER,
            Permissions::ACTIVIDADES_EVALUAR,
            Permissions::ACTIVIDADES_VER,
        ], 'LECTURA_GRUPOS_SIN_PERMISO');

        $validated = $request->validate([
            'grupos' => 'required|array|min:1',
            'grupos.*' => 'required|integer',
            'destinos' => 'required|array|min:1',
            'destinos.*' => ['required', 'integer', 'distinct', Rule::notIn([$actividad->id_actividad])],
        ]);

        $destinos = Actividad::whereIn('id_actividad', $validated['destinos'])->with('componente')->orderBy('fecha_limite')->get();
        abort_if($destinos->count() !== count($validated['destinos']), 404, 'Actividad no encontrada en este curso.');

        // Todos los destinos se revisan antes de escribir en alguno.
        foreach ($destinos as $destino) {
            $this->assertActividadDeCurso($curso, $destino);
            $this->assertPuedeEditarEvaluacion($curso, $destino, Permissions::ACTIVIDADES_GRUPOS_CREAR, Permissions::ACTIVIDADES_EVALUAR);
            abort_unless($destino->visible, 422, "«{$destino->nombre}» está oculta y no admite grupos.");
            abort_unless($destino->es_grupal, 422, "«{$destino->nombre}» no es una actividad grupal.");
        }

        try {
            $resultados = DB::transaction(fn () => $destinos->map(fn (Actividad $destino) => [
                'nombre' => $destino->nombre,
                ...$copia->copiar($actividad, $destino, $validated['grupos'], $curso->id_curso),
            ]));
        } catch (\Exception $e) {
            Log::error('Error copying groups: ' . $e->getMessage());

            return redirect()->back()->withErrors(['error' => 'No se pudieron copiar los grupos.']);
        }

        $mensaje = $resultados
            ->map(fn (array $r) => "{$r['nombre']}: " . lcfirst(CopiaGruposService::resumen($r)))
            ->implode(' ');

        return $resultados->sum('copiados') > 0
            ? redirect()->back()->with('success', $mensaje)
            : redirect()->back()->withErrors(['error' => $mensaje]);
    }

    // =========================================================================
    // GESTIÓN DE ENTREGAS/ARCHIVOS
    // =========================================================================

    /**
     * Obtiene todas las entregas de una actividad
     */
    public function entregasPorActividad(Curso $curso, Actividad $actividad)
    {
        $this->authorize('verSeccion', [$curso, SeccionesCurso::ACTIVIDADES]);

        // Verificar que la actividad pertenece a este curso
        $this->assertActividadDeCurso($curso, $actividad);
        $this->assertPuedeEditarEvaluacion($curso, $actividad, Permissions::ACTIVIDADES_DESCARGAR_ENTREGAS, Permissions::ACTIVIDADES_EVALUAR);

        $entregas = $this->listarEntregas(
            Agenda::whereHas('actividadAsignadaGrupo', function ($query) use ($actividad) {
                $query->where('id_actividad', $actividad->id_actividad);
            }),
            $actividad
        );

        return response()->json($entregas);
    }

    /**
     * Obtiene las entregas de un grupo específico
     */
    public function entregasPorGrupo(Curso $curso, Actividad $actividad, int $grupo)
    {
        $this->authorize('verSeccion', [$curso, SeccionesCurso::ACTIVIDADES]);

        // Verificar que la actividad pertenece a este curso
        $this->assertActividadDeCurso($curso, $actividad);
        $this->assertPuedeEditarEvaluacion($curso, $actividad, Permissions::ACTIVIDADES_DESCARGAR_ENTREGAS, Permissions::ACTIVIDADES_EVALUAR);

        // Verificar que el grupo pertenece a la actividad
        $grupoExiste = ActividadAsignadaGrupo::where('id_actividad_asignada_grupo', $grupo)
            ->where('id_actividad', $actividad->id_actividad)
            ->exists();

        if (!$grupoExiste) {
            return response()->json(['error' => 'Grupo no encontrado.'], 404);
        }

        $entregas = $this->listarEntregas(Agenda::where('id_actividad_asignada_grupo', $grupo), $actividad);

        return response()->json($entregas);
    }

    /**
     * Entregas de archivo de la consulta dada, de la más nueva a la más vieja.
     *
     * Se filtra por tipo porque las filas «Evaluación» también llevan
     * `uuid_archivo_subido` (el de la entrega que evalúan) y, sin el filtro,
     * aparecerían como entregas repetidas. Las entregas que el estudiante
     * canceló no se listan: ya no se pueden evaluar.
     */
    private function listarEntregas($query, Actividad $actividad)
    {
        $entregas = $query
            ->entregasVigentes()
            ->with(['usuario', 'archivo'])
            ->orderBy('fecha_envio', 'desc')
            ->get();

        $evaluados = Agenda::uuidsEvaluados($entregas->pluck('id_actividad_asignada_grupo')->unique());

        // La vigente es la última de cada grupo; las anteriores quedaron
        // reemplazadas. «Fuera de plazo» se mide contra la fecha límite original.
        $vigentePorGrupo = $entregas->groupBy('id_actividad_asignada_grupo')->map(fn ($g) => $g->max('id_agenda'));
        $limiteOriginal = $actividad->fecha_limite?->copy()->endOfDay();

        return $entregas->map(fn (Agenda $entrega) => [
            'id_agenda' => $entrega->id_agenda,
            'vigente' => $vigentePorGrupo[$entrega->id_actividad_asignada_grupo] === $entrega->id_agenda,
            'fuera_de_plazo' => $limiteOriginal !== null && \Carbon\Carbon::parse($entrega->fecha_envio)->gt($limiteOriginal),
            'fecha_envio' => $entrega->fecha_envio,
            'mensaje' => $entrega->mensaje,
            'tipo_registro' => $entrega->tipo_mensaje?->value,
            'archivo' => $entrega->uuid_archivo_subido ? [
                'uuid' => $entrega->archivo?->uuid_archivo,
                'nombre_original' => $entrega->archivo?->nombre_original,
                'extension' => $entrega->archivo?->extension,
                'mime_type' => $entrega->archivo?->mime_type,
                'peso_bytes' => $entrega->archivo?->peso_bytes,
                'fecha_creacion' => $entrega->archivo?->fecha_creacion,
                'visualizable' => (bool) $entrega->archivo?->esVisualizableEnNavegador(),
            ] : null,
            'usuario_emisor' => [
                'nombre' => $entrega->usuario?->nombre_completo ?? '',
                'rut' => $entrega->usuario?->rut,
            ],
            'evaluada' => in_array($entrega->uuid_archivo_subido, $evaluados, true),
        ])->values();
    }

    /**
     * Descarga un archivo enviado. Con `?ver=1` lo muestra en el navegador si
     * es un PDF o una imagen (Archivo::respuestaHttp).
     */
    public function descargarEntrega(Request $request, Curso $curso, Actividad $actividad, int $grupo, Agenda $agenda)
    {
        $this->authorize('verSeccion', [$curso, SeccionesCurso::ACTIVIDADES]);
        $this->assertActividadDeCurso($curso, $actividad);
        $this->assertPuedeEditarEvaluacion($curso, $actividad, Permissions::ACTIVIDADES_DESCARGAR_ENTREGAS, Permissions::ACTIVIDADES_EVALUAR);

        // Verificar que la agenda pertenece al grupo y actividad correctos
        if ($agenda->id_actividad_asignada_grupo !== $grupo) {
            abort(404, 'Entrega no encontrada.');
        }

        // Obtener el grupo para verificar que pertenece a la actividad
        $grupoExiste = ActividadAsignadaGrupo::where('id_actividad_asignada_grupo', $grupo)
            ->where('id_actividad', $actividad->id_actividad)
            ->exists();

        if (!$grupoExiste) {
            abort(404, 'Grupo no encontrado en esta actividad.');
        }

        // Verificar que el archivo existe
        if (!$agenda->uuid_archivo_subido || !$agenda->archivo) {
            return response()->json(['error' => 'No hay archivo asociado a esta entrega.'], 404);
        }

        $disk = config('files.storage.disk', 'local_archives');
        $rutaArchivo = Storage::disk($disk)->path($agenda->archivo->ruta_fisica);

        if (!file_exists($rutaArchivo)) {
            Log::warning("Archivo no encontrado en: {$rutaArchivo} (disco {$disk})");

            return response()->json(['error' => 'El archivo no existe en el servidor.'], 404);
        }

        return $agenda->archivo->respuestaHttp($rutaArchivo, $request->boolean('ver'));
    }

    // =========================================================================
    // MENSAJERÍA DOCENTE ↔ ESTUDIANTE
    // =========================================================================

    /**
     * Renderiza la página de mensajería del curso (nivel 1 — vista general).
     * Lista todos los estudiantes inscritos con su último mensaje y cantidad de
     * mensajes pendientes (filtra agenda.agenda por tipos de mensaje).
     */
    public function showMensajesCurso(Curso $curso)
    {
        $this->authorize('verSeccion', [$curso, SeccionesCurso::ACTIVIDADES]);

        // Estudiantes inscritos en el curso (vía inscripcion_componente)
        $estudiantes = DB::table('curso.inscripcion_componente as ic')
            ->join('curso.componente as c', 'c.id_componente', '=', 'ic.id_componente')
            ->join('usuario.estudiante as e', 'e.id_estudiante', '=', 'ic.id_estudiante')
            ->join('usuario.usuario as u', 'u.id_usuario', '=', 'e.id_usuario')
            ->where('c.id_curso', $curso->id_curso)
            ->select(
                'e.id_estudiante',
                'u.id_usuario',
                NombreUsuario::sqlConcat('u', 'nombre'),
                'u.email',
                'u.rut',
                // Postgres exige que lo que ordena un SELECT DISTINCT esté en el
                // SELECT. No altera las filas: depende de id_usuario, que ya está.
                'u.apellido1',
            )
            ->distinct()
            ->orderBy('u.apellido1')
            ->get();

        // Para cada estudiante: contar mensajes enviados (tipo "Mensaje al profesor")
        // en cualquier grupo del curso
        $mensajesCount = DB::table('agenda.agenda as a')
            ->join('agenda.actividad_asignada_grupo as aag', 'aag.id_actividad_asignada_grupo', '=', 'a.id_actividad_asignada_grupo')
            ->join('agenda.actividad as act', 'act.id_actividad', '=', 'aag.id_actividad')
            ->join('curso.componente as c', 'c.id_componente', '=', 'act.id_componente')
            ->join('usuario.usuario as u', 'u.id_usuario', '=', 'a.id_usuario_emisor')
            ->join('usuario.estudiante as e', 'e.id_usuario', '=', 'u.id_usuario')
            ->where('c.id_curso', $curso->id_curso)
            ->where('a.tipo_mensaje', 'Mensaje al profesor')
            ->select('e.id_estudiante', DB::raw('COUNT(*) as total_mensajes'), DB::raw('MAX(a.fecha_envio) as ultima_fecha'))
            ->groupBy('e.id_estudiante')
            ->pluck('total_mensajes', 'id_estudiante');

        $ultimasFechas = DB::table('agenda.agenda as a')
            ->join('agenda.actividad_asignada_grupo as aag', 'aag.id_actividad_asignada_grupo', '=', 'a.id_actividad_asignada_grupo')
            ->join('agenda.actividad as act', 'act.id_actividad', '=', 'aag.id_actividad')
            ->join('curso.componente as c', 'c.id_componente', '=', 'act.id_componente')
            ->join('usuario.usuario as u', 'u.id_usuario', '=', 'a.id_usuario_emisor')
            ->join('usuario.estudiante as e', 'e.id_usuario', '=', 'u.id_usuario')
            ->where('c.id_curso', $curso->id_curso)
            ->whereIn('a.tipo_mensaje', ['Mensaje al profesor', 'Feedback'])
            ->select('e.id_estudiante', DB::raw('MAX(a.fecha_envio) as ultima_fecha'))
            ->groupBy('e.id_estudiante')
            ->pluck('ultima_fecha', 'id_estudiante');

        $fotoIntranet = app(FotoIntranetService::class);
        $estudiantesConMeta = $estudiantes->map(fn($e) => array_merge((array) $e, [
            'total_mensajes' => $mensajesCount[$e->id_estudiante] ?? 0,
            'ultima_fecha' => $ultimasFechas[$e->id_estudiante] ?? null,
            'url_foto' => !empty($e->rut) ? $fotoIntranet->getImagenPerfilURL($e->rut) : null,
        ]));

        return Inertia::render('docente/MensajesCurso', [
            'curso' => array_merge($curso->toArray(), ['etiqueta' => $curso->etiqueta()]),
            'estudiantes' => $estudiantesConMeta->values(),
            'mensajesEstudiante' => Inertia::lazy(function () use ($curso) {
                $idEstudiante = request('estudiante_id');
                if (!$idEstudiante) {
                    return [];
                }

                $service = new ConversacionDocenteService;
                $gruposIds = $service->gruposDeEstudianteEnCurso($curso->id_curso, (int) $idEstudiante);

                $conversacion = $service->conversacionEstudiante($gruposIds);
                // Mezcla varias actividades: se registra la lectura (T07),
                // pero el «Visto por» se muestra sólo en el hilo de cada una.
                (new LecturaAgendaService)->registrar(Auth::id(), $conversacion->pluck('id_agenda'));

                return $this->conPermisosPorActividad($curso, $conversacion);
            }),
        ]);
    }

    /**
     * Marca cada mensaje con lo que el usuario puede hacer en su actividad:
     * responder (lo que exige enviarFeedback) y abrir la hoja (showEvaluacion).
     * Se evalúa una vez por actividad, no por mensaje.
     *
     * @param \Illuminate\Support\Collection<int, object> $conversacion
     * @return \Illuminate\Support\Collection<int, object>
     */
    private function conPermisosPorActividad(Curso $curso, \Illuminate\Support\Collection $conversacion): \Illuminate\Support\Collection
    {
        /** @var Usuario $user */
        $user = Auth::user();

        $puede = Actividad::with('componente')
            ->whereIn('id_actividad', $conversacion->pluck('id_actividad')->unique())
            ->get()
            ->mapWithKeys(fn (Actividad $a) => [$a->id_actividad => [
                'puede_responder' => $this->puedeEnActividad($user, $curso, $a, [
                    Permissions::ACTIVIDADES_DAR_FEEDBACK,
                    Permissions::ACTIVIDADES_EVALUAR,
                ]),
                'puede_abrir' => $this->puedeEnActividad($user, $curso, $a, $this->permisosHojaActividad()),
            ]]);

        return $conversacion->map(function ($m) use ($puede) {
            $m->puede_responder = $puede[$m->id_actividad]['puede_responder'] ?? false;
            $m->puede_abrir = $puede[$m->id_actividad]['puede_abrir'] ?? false;

            return $m;
        });
    }

    /**
     * Devuelve la conversación de un estudiante en el contexto de un curso:
     * registros de tipo "Mensaje al profesor" y "Feedback" de todos los grupos
     * en los que el estudiante participa dentro del curso.
     */
    public function mensajesEstudiante(Curso $curso, int $idEstudiante)
    {
        $this->authorize('verSeccion', [$curso, SeccionesCurso::ACTIVIDADES]);

        // Verificar que el estudiante esté inscrito en el curso
        $inscrito = InscripcionCurso::where('id_curso', $curso->id_curso)
            ->where('id_estudiante', $idEstudiante)
            ->exists();

        if (!$inscrito) {
            abort(404, 'Estudiante no encontrado en este curso.');
        }

        $service = new ConversacionDocenteService;
        $gruposIds = $service->gruposDeEstudianteEnCurso($curso->id_curso, $idEstudiante);

        $conversacion = $service->conversacionEstudiante($gruposIds);
        (new LecturaAgendaService)->registrar(Auth::id(), $conversacion->pluck('id_agenda'));

        return response()->json($this->conPermisosPorActividad($curso, $conversacion));
    }

    // 1. Autor: Juan Y.
    // 2. Fecha: 04/06/2025
    // 3. Se agrega método storeEvaluacion: crea atómicamente el mensaje de tipo
    //    "Evaluación" en agenda.agenda y el registro en agenda.evaluacion, luego
    //    actualiza la nota del grupo. También cierra la rúbrica si estaba
    //    en estado POSTULADA (primera evaluación).

    /**
     * Crea una evaluación para un grupo de una actividad.
     *
     * Flujo (en transacción):
     * 1. Valida permisos y que el grupo pertenece al curso/actividad.
     * 2. Verifica que no exista ya una evaluación para el id_agenda_entrega indicado.
     * 3. Inserta un registro en agenda.agenda con tipo "Evaluación".
     * 4. Inserta un registro en agenda.evaluacion vinculado al agenda anterior.
     * 5. Actualiza la nota del grupo. El grupo NO se cierra: se deja ACTIVA para
     *    poder implementar apelación/reevaluación más adelante.
     * 6. Si la rúbrica estaba POSTULADA, la cierra.
     *
     * POST docente/cursos/{curso}/actividades/{actividad}/grupos/{grupo}/evaluacion
     */
    public function storeEvaluacion(Request $request, Curso $curso, Actividad $actividad, int $grupo)
    {
        $this->authorize('verSeccion', [$curso, SeccionesCurso::ACTIVIDADES]);

        $this->assertActividadDeCurso($curso, $actividad);
        $this->assertPuedeEditarEvaluacion($curso, $actividad);

        $grupoModel = ActividadAsignadaGrupo::where('id_actividad_asignada_grupo', $grupo)
            ->where('id_actividad', $actividad->id_actividad)
            ->firstOrFail();

        // El resultado que se espera depende del tipo de actividad, y el tipo lo
        // sabe el servidor: SUMATIVA y EXAMEN cierran con nota de 1,0 a 7,0
        // (en EXAMEN la rúbrica es opcional) y FORMATIVA con apreciación cualitativa.
        $esSumativa = $actividad->esEvaluacionNumerica();
        $esExamen = $actividad->esExamen();

        $validated = $request->validate([
            'id_agenda_entrega' => 'nullable|integer|exists:agenda,id_agenda',
            'id_rubrica' => ($esSumativa && !$esExamen)
                ? 'required|integer|exists:rubrica,id_rubrica'
                : 'nullable|integer|exists:rubrica,id_rubrica',
            'resultado' => 'nullable|array',
            'resultado_rubrica' => 'nullable|array',
            'puntaje_obtenido' => 'nullable|numeric|min:0|max:999',
            // `prohibited` acepta el campo ausente o nulo y rechaza sólo un
            // valor real, que es justo lo que se quiere: el frontend manda
            // `nota: null` para las formativas.
            'evaluacion_obtenida' => $esSumativa
                ? 'nullable|string|max:500'
                : 'required|string|in:Bueno,Regular,Malo',
            'mensaje' => $esSumativa
                ? 'nullable|string|max:4000'
                : 'required|string|max:4000',
            'nota' => $esSumativa
                ? 'required|numeric|min:1|max:7'
                : 'prohibited',
        ], [
            'nota.required' => 'Una actividad sumativa se cierra con una nota de 1,0 a 7,0.',
            'nota.prohibited' => 'Una actividad formativa no lleva nota numérica; se cierra con su escala cualitativa.',
            'evaluacion_obtenida.required' => 'Indica qué opina del trabajo (Bueno, Regular o Malo).',
            'evaluacion_obtenida.in' => 'La evaluación cualitativa debe ser Bueno, Regular o Malo.',
            'mensaje.required' => 'El mensaje de evaluación formativa es obligatorio.',
        ]);

        // La entrega evaluada tiene que ser una entrega de archivo vigente (no
        // cancelada por el estudiante) de este mismo grupo. Su archivo se copia en la fila «Evaluación»: agenda.agenda no
        // tiene columna de referencia, y así la agenda puede decir qué se evaluó
        // y la entrega deja de figurar como pendiente (Agenda::uuidsEvaluados).
        $uuidArchivoEvaluado = null;
        if (!empty($validated['id_agenda_entrega'])) {
            $entrega = DB::table('agenda.agenda')
                ->where('id_agenda', $validated['id_agenda_entrega'])
                ->where('id_actividad_asignada_grupo', $grupo)
                ->where(fn ($q) => Agenda::soloEntregasVigentes($q, 'agenda.agenda'))
                ->first(['uuid_archivo_subido']);

            if (!$entrega) {
                return redirect()->back()->withErrors(['id_agenda_entrega' => 'La entrega no pertenece a este grupo o fue cancelada por el estudiante.']);
            }

            $uuidArchivoEvaluado = $entrega->uuid_archivo_subido;
        }

        // Verificar que la rúbrica pertenece a esta actividad si fue enviada
        if (!empty($validated['id_rubrica'])) {
            $rubricaValida = Rubrica::where('id_rubrica', $validated['id_rubrica'])
                ->where('id_actividad', $actividad->id_actividad)
                ->exists();

            if (!$rubricaValida) {
                return redirect()->back()->withErrors(['id_rubrica' => 'La rúbrica seleccionada no pertenece a esta actividad.']);
            }
        }

        try {
            return DB::transaction(function () use ($curso, $actividad, $validated, $grupo, $grupoModel, $uuidArchivoEvaluado, $esSumativa) {

                // 1. Insertar mensaje de evaluación en agenda
                // 1. Autor: Juan Y.
                // 2. Fecha: 02/06/2026
                // 3. agenda.agenda usa tipo_mensaje ENUM directamente; no existe tipo_registro_agenda.
                $idAgendaEvaluacion = DB::table('agenda.agenda')->insertGetId([
                    'mensaje' => $validated['mensaje'] ?? '',
                    'id_usuario_emisor' => Auth::id(),
                    'id_actividad_asignada_grupo' => $grupo,
                    'tipo_mensaje' => TipoMensaje::EVALUACIÓN->value,
                    'fecha_envio' => now(),
                    'uuid_archivo_subido' => $uuidArchivoEvaluado,
                ], 'id_agenda');

                // 2. Crear registro en evaluacion vinculado al mensaje anterior
                Evaluacion::create([
                    'puntaje_obtenido' => $validated['puntaje_obtenido'] ?? null,
                    'resultado' => $validated['resultado_rubrica'] ?? $validated['resultado'] ?? null,
                    'evaluacion_obtenida' => isset($validated['nota']) ? (string) $validated['nota'] : ($validated['evaluacion_obtenida'] ?? null),
                    'fecha_evaluacion' => now(),
                    'id_rubrica' => $validated['id_rubrica'] ?? null,
                    'id_usuario_evaluador' => Auth::id(),
                    'id_agenda' => $idAgendaEvaluacion,
                ]);

                // 3. Actualizar nota. El grupo se mantiene ACTIVA (no se cierra al
                //    evaluar) para dejar espacio a apelación/reevaluación a futuro.
                $notaGrupoAnterior = $grupoModel->nota !== null ? (float) $grupoModel->nota : null;
                $notaGrupoNueva    = isset($validated['nota']) ? (float) $validated['nota'] : null;

                $grupoModel->update([
                    'nota' => $validated['nota'] ?? null,
                ]);

                // 3b. Sembrar/refrescar la nota individual de cada integrante a partir
                //     de la nota grupal recién registrada si es evaluación numérica (SUMATIVA o EXAMEN).
                if ($esSumativa && isset($validated['nota'])) {
                    $miembros = IntegranteGrupo::where('id_actividad_asignada_grupo', $grupo)->get();
                    $huboCambioNota = ($notaGrupoAnterior === null) !== ($notaGrupoNueva === null)
                        || ($notaGrupoAnterior !== null && $notaGrupoNueva !== null && round($notaGrupoAnterior, 2) !== round($notaGrupoNueva, 2));

                    foreach ($miembros as $miembro) {
                        $notaAnterior = $miembro->nota_individual !== null ? (float) $miembro->nota_individual : null;
                        $decimas      = $miembro->diferencia_decimas !== null ? (float) $miembro->diferencia_decimas : null;
                        $notaNueva    = $this->calcularNotaIndividual($validated['nota'], (float) ($miembro->diferencia_decimas ?? 0));

                        $miembro->update([
                            'nota_individual'        => $notaNueva,
                            'nota_cierre_automatica' => false,
                        ]);

                        $historial = $curso->registrarCambioNota(
                            actividad: $actividad,
                            integrante: $miembro,
                            notaAnterior: $notaAnterior,
                            notaNueva: $notaNueva,
                            decimasAnteriores: $decimas,
                            decimasNuevas: $decimas,
                            origen: OrigenHistorialNota::EVALUACION_DOCENTE,
                            actor: Auth::user(),
                        );

                        if ($historial !== null) {
                            $huboCambioNota = true;
                        }
                    }

                    if ($huboCambioNota) {
                        NotaCursoModificada::dispatch(
                            idCurso: $curso->id_curso,
                            idActividad: $actividad->id_actividad,
                            idEstudiante: $miembros->count() === 1 ? $miembros->first()->id_estudiante : null,
                            idActor: Auth::id(),
                        );
                    }
                }

                // 4. Cerrar la rúbrica si estaba POSTULADA (primera evaluación que la usa)
                if (!empty($validated['id_rubrica'])) {
                    DB::table('agenda.rubrica')
                        ->where('id_rubrica', $validated['id_rubrica'])
                        ->where('estado_rubrica', 'POSTULADA')
                        ->update(['estado_rubrica' => 'CERRADA']);
                }

                // 1. Autor: GitHub Copilot
                // 2. Fecha: 02/06/2026
                // 3. Devuelve redirect()->back() para compatibilidad con Inertia.js.
                return redirect()->back()
                    ->with('success', 'Evaluación registrada correctamente.')
                    ->with('agenda_grupo_id', $grupo);
            });
        } catch (\Exception $e) {
            Log::error('[storeEvaluacion] Error al registrar evaluación: ' . $e->getMessage(), [
                'grupo' => $grupoModel->id_actividad_asignada_grupo,
                'trace' => $e->getTraceAsString(),
            ]);

            return redirect()->back()->with('error', 'No se pudo registrar la evaluación. Por favor, inténtalo nuevamente.');
        }
    }

    /**
     * Docente envía un feedback a un grupo (respuesta al mensaje del alumno).
     */
    public function enviarFeedback(Request $request, Curso $curso, int $grupo)
    {
        $this->authorize('verSeccion', [$curso, SeccionesCurso::ACTIVIDADES]);

        $validated = $request->validate([
            'mensaje' => 'required|string|max:2000',
        ]);

        // Verificar que el grupo pertenece al curso
        $grupoModel = ActividadAsignadaGrupo::where('id_actividad_asignada_grupo', $grupo)
            ->whereHas('actividad.componente', fn($q) => $q->where('id_curso', $curso->id_curso))
            ->first();

        if (!$grupoModel) {
            abort(404, 'Grupo no encontrado en este curso.');
        }

        // …y que el docente pueda escribir feedback/evaluar sobre el componente de esa actividad.
        $this->assertPuedeEditarEvaluacion($curso, $grupoModel->actividad, Permissions::ACTIVIDADES_DAR_FEEDBACK, Permissions::ACTIVIDADES_EVALUAR);

        // 1. Autor: Juan Y.
        // 2. Fecha: 02/06/2026
        // 3. agenda.agenda usa columna ENUM tipo_mensaje directamente.
        //    Devuelve redirect()->back() para compatibilidad con Inertia.js.
        DB::table('agenda.agenda')->insert([
            'mensaje' => $validated['mensaje'],
            'id_usuario_emisor' => Auth::id(),
            'id_actividad_asignada_grupo' => $grupo,
            'tipo_mensaje' => TipoMensaje::FEEDBACK->value,
            'fecha_envio' => now(),
        ]);

        return redirect()->back()
            ->with('success', 'Feedback enviado correctamente.')
            ->with('agenda_grupo_id', $grupo);
    }

    /**
     * Hilo completo de un grupo como JSON, sin recalcular la pantalla. Lo pide la
     * agenda del docente cada pocos segundos mientras está abierta; leerlo marca
     * como vistos los mensajes nuevos.
     */
    public function mensajesGrupo(Curso $curso, Actividad $actividad, int $grupo)
    {
        $this->authorize('verSeccion', [$curso, SeccionesCurso::ACTIVIDADES]);

        // Verificar que la actividad pertenece al curso
        $this->assertActividadDeCurso($curso, $actividad);

        // Verificar que el grupo pertenece a la actividad
        $grupoExiste = ActividadAsignadaGrupo::where('id_actividad_asignada_grupo', $grupo)
            ->where('id_actividad', $actividad->id_actividad)
            ->exists();

        if (!$grupoExiste) {
            return response()->json(['error' => 'Grupo no encontrado.'], 404);
        }

        // Hilo completo del grupo (mensajes, feedback, entregas y evaluaciones).
        return response()->json((new LecturaAgendaService)->leerHilo(
            Auth::id(),
            (new ConversacionDocenteService)->hiloCompletoGrupo($grupo),
        ));
    }
}
