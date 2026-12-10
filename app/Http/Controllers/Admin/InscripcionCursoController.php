<?php

namespace App\Http\Controllers\Admin;

use App\Events\Curso\EstructuraEvaluativaModificada;
use App\Http\Controllers\Concerns\LimitsPageSize;
use App\Http\Controllers\Controller;
use App\Http\Requests\StoreInscripcionCursoRequest;
use App\Http\Requests\UpdateInscripcionCursoRequest;
use App\Http\Resources\InscripcionCursoResource;
use App\Models\Curso\Curso;
use App\Models\Curso\InscripcionCurso;
use App\Models\Usuario\Estudiante;
use App\Services\InscripcionCursoService;
use App\Support\Csv;
use App\Support\Permissions;
use App\Services\IntranetService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Illuminate\Support\Facades\Auth;
/**
 * Controlador para la gestión de inscripciones de estudiantes en cursos.
 * 
 * Utiliza:
 * - InscripcionCursoService para lógica de negocio
 * - InscripcionCursoPolicy para autorización
 * - InscripcionCursoResource para serialización de datos
 * 
 * Funcionalidades:
 * - Listar inscripciones con filtros y búsqueda
 * - Crear nuevas inscripciones (admin y docentes)
 * - Actualizar estado de inscripción
 * - Eliminar inscripciones (solo admin)
 * 
 * Control de Acceso:
 * - Administradores: Acceso completo
 * - Docentes: Pueden gestionar inscripciones de sus cursos
 * - Estudiantes: Solo lectura de sus propias inscripciones
 */
class InscripcionCursoController extends Controller
{
    use LimitsPageSize;

    private InscripcionCursoService $inscripcionService;

    public function __construct(InscripcionCursoService $inscripcionService)
    {
        $this->inscripcionService = $inscripcionService;
    }

    /**
     * Muestra un listado paginado de inscripciones con búsqueda y filtros.
     */
    public function index(Request $request)
    {
        $user = Auth::user();

        // Autorizar vista
        $this->authorize('viewAny', InscripcionCurso::class);

        $filters = $request->only(['search', 'id_curso', 'estado_inscripcion', 'carrera', 'page', 'sort_key', 'sort_dir']);
        $idDocente = $user->docente?->id_docente;

        // Para admin/InscripcionesCursos, la nómina por curso se consulta vía AJAX (fetchRoster).
        // Se evitan consultas pesadas e innecesarias a la tabla masiva de inscripciones.
        $inscripciones = [
            'data' => [],
            'current_page' => 1,
            'last_page' => 1,
            'per_page' => 15,
            'total' => 0,
        ];

        $carreras = [];

        if ($idDocente) {
            $cursos = $this->inscripcionService->getCursosByDocente($idDocente);
        } elseif ($request->filled('id_curso')) {
            // Modo Roster: solo necesitamos el curso activo seleccionado
            $estadosActivos = ['INSCRITO', 'SUSPENDIDO', 'APROBADO', 'REPROBADO'];

            $selected = Curso::select([
                'id_curso',
                'cod_curso',
                'nombre',
                'letra_grupo',
                'agno_real',
                'semestre_real',
                'id_asignacion_plan',
            ])
            ->with([
                'asignacionPlan.asignatura:id_asignatura,nombre',
                'asignacionPlan.plan.carrera:id_carrera,nombre',
            ])
            ->withCount([
                'inscripcionCursos as inscritos_count' => fn($q) => $q->whereIn('estado_inscripcion', $estadosActivos),
            ])
            ->where('es_plantilla', false)
            ->find($request->id_curso);

            $cursos = $selected ? [[
                'id_curso' => $selected->id_curso,
                'cod_curso' => $selected->cod_curso,
                'nombre' => $selected->nombre,
                'letra_grupo' => $selected->letra_grupo,
                'asignatura_nombre' => $selected->asignacionPlan?->asignatura?->nombre,
                'carrera_nombre' => $selected->asignacionPlan?->plan?->carrera?->nombre,
                'agno_real' => $selected->agno_real,
                'semestre_real' => $selected->semestre_real,
                'inscritos_count' => $selected->inscritos_count,
            ]] : [];
        } else {
            // Modo Selector: cursos paginados con búsqueda y filtro de carrera en BD
            $estadosActivos = ['INSCRITO', 'SUSPENDIDO', 'APROBADO', 'REPROBADO'];

            $query = Curso::select([
                'id_curso',
                'cod_curso',
                'nombre',
                'letra_grupo',
                'agno_real',
                'semestre_real',
                'fecha_inicio',
                'id_asignacion_plan',
            ])
            ->with([
                'asignacionPlan.asignatura:id_asignatura,nombre',
                'asignacionPlan.plan.carrera:id_carrera,nombre',
            ])
            ->withCount([
                'inscripcionCursos as inscritos_count' => fn($q) => $q->whereIn('estado_inscripcion', $estadosActivos),
            ])
            ->whereNull('fecha_eliminacion')
            ->where('es_plantilla', false);

            if ($request->filled('search')) {
                $search = $request->search;
                $query->where(function ($q) use ($search) {
                    $q->where('nombre', 'ilike', "%{$search}%")
                      ->orWhere('cod_curso', 'ilike', "%{$search}%")
                      ->orWhereHas('asignacionPlan.asignatura', fn($sq) => $sq->where('nombre', 'ilike', "%{$search}%"))
                      ->orWhereHas('asignacionPlan.plan.carrera', fn($sq) => $sq->where('nombre', 'ilike', "%{$search}%"));
                });
            }

            if ($request->filled('carrera')) {
                $carrera = $request->carrera;
                $query->whereHas('asignacionPlan.plan.carrera', fn($q) => $q->where('nombre', $carrera));
            }

            // Ordenamiento con soporte para atributos compuestos
            $sortKey = $request->input('sort_key', 'cod_curso');
            $sortDir = strtolower((string) $request->input('sort_dir', 'asc')) === 'desc' ? 'desc' : 'asc';

            if ($sortKey === 'curso') {
                $query->orderBy('nombre', $sortDir)
                    ->orderBy('letra_grupo', $sortDir)
                    ->orderBy('cod_curso', $sortDir);
            } elseif ($sortKey === 'carrera_nombre') {
                $sub = \App\Models\Administrativo\Carrera::select('nombre')
                    ->join('plan', 'carrera.id_carrera', '=', 'plan.id_carrera')
                    ->join('asignacion_plan', 'plan.id_plan', '=', 'asignacion_plan.id_plan')
                    ->whereColumn('asignacion_plan.id_asignacion_plan', 'curso.id_asignacion_plan')
                    ->limit(1);
                $query->orderBy($sub, $sortDir);
            } elseif ($sortKey === 'periodo') {
                $query->orderByRaw("COALESCE(curso.agno_real, EXTRACT(YEAR FROM curso.fecha_inicio)::integer, 0) {$sortDir}")
                    ->orderByRaw("COALESCE(curso.semestre_real, 0) {$sortDir}");
            } elseif ($sortKey === 'inscritos_count') {
                $query->orderBy('inscritos_count', $sortDir);
            } else {
                $query->orderBy('cod_curso', $sortDir);
            }

            $cursos = $query->paginate($this->perPage($request))
                ->withQueryString();

            $cursos->through(fn($c) => [
                'id_curso' => $c->id_curso,
                'cod_curso' => $c->cod_curso,
                'nombre' => $c->nombre,
                'letra_grupo' => $c->letra_grupo,
                'asignatura_nombre' => $c->asignacionPlan?->asignatura?->nombre,
                'carrera_nombre' => $c->asignacionPlan?->plan?->carrera?->nombre,
                'agno_real' => $c->agno_real,
                'semestre_real' => $c->semestre_real,
                'inscritos_count' => $c->inscritos_count,
            ]);

            $carreras = \App\Models\Administrativo\Carrera::orderBy('nombre')->pluck('nombre');
        }

        // Renderizar según rol
        if ($user->docente) {
            return Inertia::render('docente/Inscripciones', [
                'inscripciones' => $this->inscripcionService->getFiltered($filters, $idDocente, $this->perPage($request)),
                'cursos' => $cursos,
                'filters' => $filters
            ]);
        }

        return Inertia::render('admin/InscripcionesCursos', [
            'inscripciones' => $inscripciones,
            'cursos' => $cursos,
            'carreras' => $carreras,
            'filters' => $filters
        ]);
    }

    /**
     * Muestra el formulario para crear una nueva inscripción.
     */
    public function create(Request $request)
    {
        $user = Auth::user();
        $idCursoSelected = $request->query('id_curso');

        // Autorizar creación (acotada al curso cuando llega id_curso en query)
        if (is_numeric($idCursoSelected)) {
            $this->authorize('createForCurso', [InscripcionCurso::class, (int) $idCursoSelected]);
        } else {
            $this->authorize('create', InscripcionCurso::class);
        }

        $idDocente = $user->docente?->id_docente;

        // Obtener cursos disponibles
        $cursos = $idDocente
            ? $this->inscripcionService->getCursosByDocente($idDocente)
            : Curso::orderBy('cod_curso')->get();

        // Obtener estudiantes disponibles
        $estudiantes = Estudiante::with('usuario:id_usuario,nombre1,apellido1,username')
            ->orderBy('id_estudiante')
            ->get();

        // Obtener estudiantes ya inscritos para cada curso (si se selecciona uno)
        $estudiantesInscritosId = [];
        if ($idCursoSelected) {
            $estudiantesInscritosId = InscripcionCurso::where('id_curso', $idCursoSelected)
                ->pluck('id_estudiante')
                ->toArray();
        }

        if ($user->docente) {
            return Inertia::render('docente/CreateInscripcion', [
                'cursos' => $cursos,
                'estudiantes' => $estudiantes,
                'estudiantesInscritosId' => $estudiantesInscritosId,
                'idCursoSeleccionado' => $idCursoSelected
            ]);
        }

        return Inertia::render('admin/CreateInscripcionCurso', [
            'cursos' => $cursos,
            'estudiantes' => $estudiantes,
            'estudiantesInscritosId' => $estudiantesInscritosId,
            'idCursoSeleccionado' => $idCursoSelected
        ]);
    }

    /**
     * Almacena una nueva inscripción de estudiante en un curso.
     */
    public function store(StoreInscripcionCursoRequest $request)
    {
        $user = Auth::user();
        $validated = $request->validated();

        // Autorizar para este curso específico
        $this->authorize('createForCurso', [InscripcionCurso::class, $validated['id_curso']]);

        try {
            $this->inscripcionService->create($validated);

            EstructuraEvaluativaModificada::dispatch(
                idCurso: (int) $validated['id_curso'],
                motivo: 'INSCRIPCION_CREADA',
                idActor: Auth::id(),
            );

            return redirect()->route('admin.inscripciones_cursos.index')
                ->with('success', 'Inscripción creada exitosamente.');
        } catch (\Exception $e) {
            Log::error('Error creating inscripcion: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'data' => $validated
            ]);
            return back()->withErrors(['error' => 'Error al crear la inscripción: ' . $e->getMessage()])->withInput();
        }
    }

    /**
     * Muestra los detalles de una inscripción específica.
     */
    public function show(InscripcionCurso $inscripcionCurso)
    {
        // Autorizar vista
        $this->authorize('view', $inscripcionCurso);

        $inscripcionCurso->load([
            'curso',
            'estudiante.usuario',
            'estudiante.carrera'
        ]);

        return response()->json([
            'inscripcion' => new InscripcionCursoResource($inscripcionCurso)
        ]);
    }

    /**
     * Muestra el formulario para editar una inscripción.
     */
    public function edit(InscripcionCurso $inscripcionCurso)
    {
        // Autorizar actualización
        $this->authorize('update', $inscripcionCurso);

        $inscripcionCurso->load([
            'curso',
            'estudiante.usuario'
        ]);

        return Inertia::render('admin/EditInscripcionCurso', [
            'inscripcion' => $inscripcionCurso,
            'curso' => $inscripcionCurso->curso
        ]);
    }

    /**
     * Actualiza una inscripción existente.
     */
    public function update(UpdateInscripcionCursoRequest $request, InscripcionCurso $inscripcionCurso)
    {
        // Autorizar actualización
        $this->authorize('update', $inscripcionCurso);

        $validated = $request->validated();

        try {
            $estadoAnterior = $inscripcionCurso->estado_inscripcion;
            $actualizada = $this->inscripcionService->update($inscripcionCurso, $validated);

            if ($estadoAnterior !== $actualizada->estado_inscripcion) {
                EstructuraEvaluativaModificada::dispatch(
                    idCurso: (int) $actualizada->id_curso,
                    motivo: 'INSCRIPCION_ACTUALIZADA',
                    idActor: Auth::id(),
                );
            }

            return redirect()->route('admin.inscripciones_cursos.index')
                ->with('success', 'Inscripción actualizada exitosamente.');
        } catch (\Exception $e) {
            Log::error('Error updating inscripcion: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'data' => $validated
            ]);
            return back()->withErrors(['error' => 'Error al actualizar la inscripción: ' . $e->getMessage()])->withInput();
        }
    }

    /**
     * Elimina una inscripción (solo para admins).
     */
    public function destroy(InscripcionCurso $inscripcionCurso)
    {
        // Autorizar eliminación (solo admins)
        $this->authorize('delete', $inscripcionCurso);

        try {
            $idCurso = (int) $inscripcionCurso->id_curso;
            $eliminada = $this->inscripcionService->delete($inscripcionCurso);

            if ($eliminada !== false) {
                EstructuraEvaluativaModificada::dispatch(
                    idCurso: $idCurso,
                    motivo: 'INSCRIPCION_ELIMINADA',
                    idActor: Auth::id(),
                );
            }

            return redirect()->route('admin.inscripciones_cursos.index')
                ->with('success', 'Inscripción eliminada exitosamente.');
        } catch (\Exception $e) {
            Log::error('Error deleting inscripcion: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
                'id_curso' => $inscripcionCurso->id_curso,
                'id_estudiante' => $inscripcionCurso->id_estudiante
            ]);
            return back()->withErrors(['error' => 'Error al eliminar la inscripción: ' . $e->getMessage()]);
        }
    }

    /**
     * Actualiza solo el estado de una inscripción (máquina de estados).
     * Endpoint: PATCH /admin/inscripciones_cursos/{inscripcionCurso}/estado
     */
    public function updateEstado(Request $request, InscripcionCurso $inscripcionCurso)
    {
        $this->authorize('update', $inscripcionCurso);

        $validated = $request->validate([
            'estado_inscripcion' => ['required', Rule::in(['INSCRITO', 'RETIRADO', 'ANULADO', 'SUSPENDIDO'])],
        ]);

        $estadoAnterior = $inscripcionCurso->estado_inscripcion;

        $inscripcionCurso->update(['estado_inscripcion' => $validated['estado_inscripcion']]);

        if ($estadoAnterior !== $validated['estado_inscripcion']) {
            EstructuraEvaluativaModificada::dispatch(
                idCurso: (int) $inscripcionCurso->id_curso,
                motivo: 'INSCRIPCION_ESTADO_MODIFICADO',
                idActor: Auth::id(),
            );
        }

        $inscripcionCurso->load('estudiante.usuario', 'curso');

        return response()->json([
            'inscripcion' => new InscripcionCursoResource($inscripcionCurso),
        ]);
    }

    /**
     * Inscribe múltiples estudiantes en un curso de una sola vez.
     * Endpoint: POST /admin/inscripciones_cursos/bulk
     */
    public function storeBulk(Request $request)
    {
        $validated = $request->validate([
            'id_curso'         => ['required', 'integer', Rule::exists(\App\Models\Curso\Curso::class, 'id_curso')],
            'id_estudiantes'   => ['required', 'array', 'min:1'],
            'id_estudiantes.*' => ['integer', Rule::exists(\App\Models\Usuario\Estudiante::class, 'id_estudiante')],
        ]);

        $this->authorize('createForCurso', [InscripcionCurso::class, (int) $validated['id_curso']]);

        $created = [];
        $skipped = [];
        $errors = [];

        // Estados que bloquean re-inscripción (ya están activos)
        $estadosActivos = ['INSCRITO', 'SUSPENDIDO', 'APROBADO', 'REPROBADO'];

        foreach ($validated['id_estudiantes'] as $idEstudiante) {
            // Verificar inscripción activa existente
            $inscripcionExistente = InscripcionCurso::where('id_curso', $validated['id_curso'])
                ->where('id_estudiante', $idEstudiante)
                ->first();

            if ($inscripcionExistente && in_array($inscripcionExistente->estado_inscripcion, $estadosActivos)) {
                $skipped[] = [
                    'id_estudiante' => $idEstudiante,
                    'razon' => 'Ya inscrito',
                    'estado' => $inscripcionExistente->estado_inscripcion,
                ];
                continue;
            }

            try {
                if ($inscripcionExistente) {
                    // Re-inscripción: estudiante estaba ANULADO o RETIRADO
                    $inscripcion = $this->inscripcionService->reEnroll($inscripcionExistente);
                } else {
                    $inscripcion = $this->inscripcionService->create([
                        'id_curso'      => $validated['id_curso'],
                        'id_estudiante' => $idEstudiante,
                    ]);
                    $inscripcion->load('estudiante.usuario', 'curso');
                }
                $created[] = new InscripcionCursoResource($inscripcion);
            } catch (\Exception $e) {
                Log::error('storeBulk error for estudiante ' . $idEstudiante, [
                    'message'       => $e->getMessage(),
                    'exception'     => class_basename($e),
                    'file'          => $e->getFile(),
                    'line'          => $e->getLine(),
                    'trace'         => $e->getTraceAsString(),
                    'id_curso'      => $validated['id_curso'],
                    'inscripcion_existente_estado' => $inscripcionExistente?->estado_inscripcion,
                ]);
                $errors[] = [
                    'id_estudiante' => $idEstudiante,
                    'razon' => 'Error al crear/actualizar inscripción',
                    'error_detail' => $e->getMessage(),
                ];
                $skipped[] = [
                    'id_estudiante' => $idEstudiante,
                    'razon' => 'Error',
                    'error' => class_basename($e),
                ];
            }
        }

        if (count($created) > 0) {
            EstructuraEvaluativaModificada::dispatch(
                idCurso: (int) $validated['id_curso'],
                motivo: 'INSCRIPCION_MASIVA',
                idActor: Auth::id(),
            );
        }

        return response()->json([
            'created' => $created,
            'skipped' => $skipped,
            'errors' => $errors,
        ]);
    }

    /**
     * Obtiene estudiantes disponibles para un curso (endpoint AJAX).
     * Retorna solo estudiantes no inscritos. Auto-crea perfiles faltantes.
     */
    public function getEstudiantesDisponibles(Request $request)
    {
        $user = $request->user();
        abort_unless($user && $user->can('viewAny', InscripcionCurso::class), 403, 'No autorizado para consultar estudiantes disponibles.');

        $idCurso = $request->query('id_curso');

        if (!$idCurso) {
            return response()->json(['error' => 'id_curso requerido'], 400);
        }

        try {
            $estudiantes = $this->inscripcionService->getEstudiantesDisponibles($idCurso);
            return response()->json(['estudiantes' => $estudiantes]);
        } catch (\Exception $e) {
            Log::error('Error getting available students: ' . $e->getMessage());
            return response()->json(['error' => 'Error al obtener estudiantes disponibles'], 500);
        }
    }

    /**
     * Obtiene inscripciones de un curso específico (endpoint AJAX).
     */
    public function getByCurso(Request $request)
    {
        $user = $request->user();
        abort_unless($user && $user->can('viewAny', InscripcionCurso::class), 403, 'No autorizado para consultar inscripciones del curso.');

        $idCurso = $request->query('id_curso');

        if (!$idCurso) {
            return response()->json(['error' => 'id_curso requerido'], 400);
        }

        try {
            $inscripciones = $this->inscripcionService->getInscripcionesByCurso($idCurso);
            return response()->json([
                'inscripciones' => InscripcionCursoResource::collection($inscripciones)
            ]);
        } catch (\Exception $e) {
            Log::error('Error getting inscripciones by curso: ' . $e->getMessage());
            return response()->json(['error' => 'Error al obtener inscripciones'], 500);
        }
    }

    /**
     * Exporta inscripciones a CSV.
     */
    public function exportCsv(Request $request)
    {
        $user = Auth::user();

        // Autorizar exportación
        $this->authorize('export', InscripcionCurso::class);

        $idCurso = $request->query('id_curso');
        $filters = ['id_curso' => $idCurso];
        $idDocente = $user->docente?->id_docente;

        try {
            // Recorrido perezoso: `getFiltered(..., 999999)` materializaba hasta un
            // millón de modelos con sus relaciones antes de emitir nada.
            $inscripciones = $this->inscripcionService->streamFiltered($filters, $idDocente);

            $filename = 'inscripciones_' . ($idCurso ?? 'todas') . '_' . now()->format('Y-m-d_H-i-s') . '.csv';

            $headers = [
                'Content-Type' => 'text/csv',
                'Content-Disposition' => "attachment; filename=\"$filename\"",
            ];

            $callback = function () use ($inscripciones) {
                $file = fopen('php://output', 'w');

                // Header
                fputcsv($file, [
                    'ID Curso',
                    'Código Curso',
                    'Nombre Curso',
                    'ID Estudiante',
                    'Estudiante',
                    'Usuario',
                    'Código Inscripción',
                    'Fecha Inscripción',
                    'Estado',
                    'Intentos',
                    'Promedio Parcial'
                ]);

                // Data
                //
                // Cada celda pasa por Csv::fila(): `fputcsv()` escapa comillas y
                // separadores, pero no neutraliza fórmulas, y estos valores vienen
                // de la importación masiva de usuarios, que acepta nombres desde un
                // .xlsx sin sanear. Un nombre como `=cmd|'/c calc'!A1` se ejecutaba
                // al abrir el archivo en la máquina del administrador.
                foreach ($inscripciones as $inscripcion) {
                    $estudiante = $inscripcion->estudiante;
                    fputcsv($file, Csv::fila([
                        $inscripcion->id_curso,
                        $inscripcion->curso->cod_curso ?? '',
                        $inscripcion->curso->nombre ?? '',
                        $inscripcion->id_estudiante,
                        // Nullsafe: registros huérfanos (estudiante/usuario en null) ya no
                        // truncan el stream a mitad de descarga con un fatal error.
                        trim(($estudiante?->usuario?->nombre1 ?? '') . ' ' . ($estudiante?->usuario?->apellido1 ?? '')),
                        $estudiante?->usuario?->username ?? '',
                        $inscripcion->cod_inscripcion_uta ?? '',
                        $inscripcion->fecha_inscripcion ?? '',
                        $inscripcion->estado_inscripcion ?? '',
                        $inscripcion->num_intento ?? '1',
                        $inscripcion->promedio_parcial ?? ''
                    ]));
                }

                fclose($file);
            };

            return response()->stream($callback, 200, $headers);
        } catch (\Exception $e) {
            Log::error('Error exporting inscripciones: ' . $e->getMessage());
            return back()->withErrors(['error' => 'Error al exportar inscripciones']);
        }
    }

    /**
     * Sincroniza e inscribe automáticamente a los alumnos de la Intranet al curso especificado.
     */
    public function inscripcionAutomatica(Request $request, int $idCurso, IntranetService $intranetService)
    {
        $curso = Curso::findOrFail($idCurso);

        $user = $request->user();
        abort_unless(
            $user && (
                $user->can(Permissions::CURSOS_INSCRIPCIONES_INSCRIBIR_ALUMNOS, $curso)
                || $user->can('create', [InscripcionCurso::class, $curso])
                || $user->can('create', InscripcionCurso::class)
            ),
            403,
            'No autorizado para realizar sincronización e inscripción automática en este curso.'
        );

        try {
            $resultado = $intranetService->inscribirAutomaticamente($curso);

            if ($resultado->inscritos_exitosamente > 0 || count($resultado->inscripciones_creadas) > 0) {
                EstructuraEvaluativaModificada::dispatch(
                    idCurso: $curso->id_curso,
                    motivo: 'INSCRIPCION_AUTOMATICA_INTRANET',
                    idActor: Auth::id(),
                );
            }

            $mensaje = "Inscripción automática completada. Se procesaron {$resultado->total_procesados} alumnos ({$resultado->inscritos_exitosamente} inscritos exitosamente, {$resultado->alumnos_creados} nuevos creados).";

            // Antes esta ruta sólo devolvía el resumen numérico: las advertencias
            // (componentes de Intranet sin equivalente en UTAMED, etc.) quedaban
            // en el JSON pero nunca llegaban al flash que realmente lee esta
            // pantalla. Cero skip silencioso también aplica al mensaje flash.
            if ($resultado->advertencias !== []) {
                $mensaje .= ' Advertencias: ' . implode(' | ', $resultado->advertencias);
            }

            if ($request->header('X-Inertia')) {
                return redirect()->back()->with('success', $mensaje);
            }

            return response()->json([
                'success' => true,
                'message' => $mensaje,
                'data'    => $resultado->toArray(),
            ]);
        } catch (\Exception $e) {
            Log::error("Error en inscripción automática para curso #{$idCurso}: " . $e->getMessage());

            $mensajeError = "No se pudo realizar la inscripción automática desde la Intranet: " . $e->getMessage();

            if ($request->header('X-Inertia')) {
                return redirect()->back()->with('error', $mensajeError);
            }

            return response()->json([
                'success' => false,
                'message' => $mensajeError,
            ], 422);
        }
    }

    /**
     * Sincroniza el roster completo contra la Intranet: inscribe a quien apareció
     * y retira a quien botó el ramo.
     *
     * Va aparte de `inscripcionAutomatica` y no como una bandera suya porque no
     * son la misma acción para quien la ejecuta: una sólo agrega y la otra
     * también da de baja. Fusionarlas dejaría un botón cuyo efecto depende de un
     * parámetro que no se ve en la pantalla.
     *
     * Pide el mismo permiso que la inscripción automática: quien puede armar el
     * roster desde la Intranet es quien puede corregirlo contra ella.
     */
    public function sincronizarInscripciones(Request $request, int $idCurso, IntranetService $intranetService)
    {
        $curso = Curso::findOrFail($idCurso);

        $user = $request->user();
        abort_unless(
            $user && (
                $user->can(Permissions::CURSOS_INSCRIPCIONES_INSCRIBIR_ALUMNOS, $curso)
                || $user->can('create', [InscripcionCurso::class, $curso])
                || $user->can('create', InscripcionCurso::class)
            ),
            403,
            'No autorizado para sincronizar inscripciones en este curso.'
        );

        try {
            $resultado = $intranetService->sincronizarInscripciones($curso);
            $inscripcion = $resultado->inscripcion;

            if ($inscripcion->inscritos_exitosamente > 0 || count($resultado->reactivados) > 0 || count($resultado->retirados) > 0) {
                EstructuraEvaluativaModificada::dispatch(
                    idCurso: $curso->id_curso,
                    motivo: 'INSCRIPCION_SINCRONIZADA_INTRANET',
                    idActor: Auth::id(),
                );
            }

            $mensaje = sprintf(
                'Sincronización completada: %d alumno(s) inscrito(s), %d reactivado(s), %d retirado(s).',
                $inscripcion->inscritos_exitosamente,
                count($resultado->reactivados),
                count($resultado->retirados)
            );

            // Las advertencias son parte del resultado, no ruido: si no se retiró
            // a nadie por lectura incompleta, un "sincronización completada" a
            // secas haría creer que el roster ya está al día.
            $avisos = array_merge($inscripcion->advertencias, $resultado->advertencias);
            if ($avisos !== []) {
                $mensaje .= ' Advertencias: ' . implode(' | ', $avisos);
            }

            if ($request->header('X-Inertia')) {
                // 'error' y no 'warning' cuando el retiro no se aplicó: el
                // middleware de Inertia sólo comparte flash.success y
                // flash.error, y una tercera clave se perdería en silencio,
                // que es justo lo que no puede pasar con este aviso.
                return redirect()->back()->with(
                    $resultado->retiro_aplicado ? 'success' : 'error',
                    $mensaje
                );
            }

            return response()->json([
                'success' => true,
                'message' => $mensaje,
                'data'    => $resultado->toArray(),
            ]);
        } catch (\Exception $e) {
            Log::error("Error al sincronizar inscripciones del curso #{$idCurso}: " . $e->getMessage(), [
                'exception' => get_class($e),
                'file'      => $e->getFile() . ':' . $e->getLine(),
            ]);

            $mensajeError = 'No se pudo sincronizar el roster con la Intranet: ' . $e->getMessage();

            if ($request->header('X-Inertia')) {
                return redirect()->back()->with('error', $mensajeError);
            }

            return response()->json([
                'success' => false,
                'message' => $mensajeError,
            ], 422);
        }
    }

}

