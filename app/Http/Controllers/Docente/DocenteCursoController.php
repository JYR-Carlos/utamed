<?php

namespace App\Http\Controllers\Docente;

use App\Services\Agenda\AvanceEvaluacionService;
use App\Enums\Curso\EstadoActa;
use App\Http\Controllers\Controller;
use App\Models\Curso\Acta;
use App\Models\Curso\Bibliografia;
use App\Models\Curso\Curso;
use App\Models\Curso\DocenteComponente;
use App\Models\Curso\Programa;
use App\Models\Curso\Unidad;
use App\Models\Usuario\Usuario;
use App\Models\Usuario\Rol;
use App\Models\Usuario\Permiso;
use App\Models\Usuario\UsuarioRolAsignacion;
use App\Models\Usuario\UsuarioPermisoEspecial;
use App\Services\Authorization\GlobalContextService;
use App\Services\Authorization\PermissionValidator;
use App\Services\FotoIntranetService;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Inertia\Inertia;
use \Illuminate\Support\Facades\Auth;

/**
 * Controlador para gestión de cursos desde perspectiva del docente.
 * 
 * Tablas implicadas:
 * - curso.curso: Cursos ofertados en periodos académicos
 * - curso.seccion: Secciones asignadas al docente responsable
 * - usuario.docente: Perfil docente del usuario autenticado
 * - usuario.usuario_rol_asignación: Roles asignados en contexto del curso
 * - usuario.usuario_permiso_especial: Permisos especiales en contexto del curso
 * - usuario.contexto: Contextos (cursos) donde se aplican roles y permisos
 * 
 * Permite al docente ver sus cursos asignados, gestionar equipos de cátedra,
 * asignar roles y permisos a otros docentes/ayudantes en sus cursos.
 */
class DocenteCursoController extends Controller
{
    use \App\Http\Controllers\Concerns\AutorizaEvaluacion;
    use \App\Traits\ParsesSyllabus;

    /**
     * Muestra listado de cursos asociados al docente autenticado.
     * 
     * Obtiene todos los cursos donde el docente es responsable de alguna sección,
     * con información de asignatura, plan y carrera.
     * 
     * @return \Illuminate\Http\RedirectResponse|\Inertia\Response  Redirección si no es docente, o vista con cursos
     */
    public function index()
    {
        /** @var Usuario $user */
        $user = Auth::user();
        if (!$user->docente) {
            return redirect()->route('dashboard')->with('error', 'No tienes un perfil docente asociado.');
        }

        // Pre-cargar permisos agrupados por contexto (evita N+1 queries en el map)
        $allPermsGrouped = $user->getAllPermissionsGroupedByContext();

        // Obtener cursos donde el docente participa (titular o asignado por componente)
        $cursos = Curso::where(function ($q) use ($user) {
                $q->where('id_docente_titular', $user->docente->id_docente)
                    ->orWhereHas('componentes.docenteComponentes', function ($dq) use ($user) {
                        $dq->where('id_docente', $user->docente->id_docente);
                    });
            })
            ->with(['asignacionPlan.asignatura', 'asignacionPlan.plan.carrera', 'inscripcionCursos'])
            ->orderBy('fecha_inicio', 'desc')
            ->get()
            ->map(function ($curso) use ($user, $allPermsGrouped) {
                // Verificar si existe algún programa para este curso
                $tienePrograma = \App\Models\Curso\Programa::where('id_curso', $curso->id_curso)
                    ->where('es_actual', true)
                    ->exists();

                // Determinar el semestre: usar semestre_real si existe, sino usar 1 como default
                $semestre = $curso->semestre_real ?? 1;

                // Calcular total de estudiantes inscritos en el curso
                $totalEstudiantes = $curso->inscripcionCursos->count();

                // Permisos granulares del docente en el contexto de este curso
                $esTitular = $curso->id_docente_titular === $user->docente->id_docente;
                $userPermissions = $esTitular
                    ? [] // El titular no necesita permisos explícitos — tiene acceso completo
                    : collect($user->getAllPermissions($curso->id_contexto))
                        ->map(fn($perm) => [
                            'id_permiso'    => $perm['id_permiso'],
                            'slug'          => $perm['slug'] instanceof \BackedEnum ? $perm['slug']->value : (string) $perm['slug'],
                            'esta_permitido' => (bool) $perm['esta_permitido'],
                        ])
                        ->values()
                        ->all();

                return [
                    'id_curso' => $curso->id_curso,
                    'nombre' => $curso->nombre,
                    'cod_curso' => $curso->cod_curso,
                    'letra_grupo' => $curso->letra_grupo,
                    'asignatura_nombre' => $curso->asignacionPlan?->asignatura?->nombre ?? 'N/A',
                    'cod_asignatura' => $curso->asignacionPlan?->asignatura?->cod_asignatura ?? 'N/A',
                    'plan_nombre' => $curso->asignacionPlan?->plan?->nombre ?? 'N/A',
                    'carrera_nombre' => $curso->asignacionPlan?->plan?->carrera?->nombre ?? 'N/A',
                    'fecha_inicio' => $curso->fecha_inicio,
                    'fecha_fin' => $curso->fecha_fin,
                    'tiene_programa' => $tienePrograma,
                    'es_plantilla' => $curso->es_plantilla,
                    'semestre_real' => $semestre,
                    // Con el año, Mis cursos agrupa por período (2026-2) y no
                    // mezcla los primeros semestres de años distintos.
                    'agno_real' => $curso->agno_real,
                    'total_estudiantes' => $totalEstudiantes,
                    'es_titular_curso' => $esTitular,
                    'esta_cerrado' => $curso->estaCerrado(),
                    'fecha_cierre' => $curso->fecha_cierre?->toIso8601String(),
                    'userPermissions' => $userPermissions,
                ];
            });

        // Agrupar cursos por semestre
        $cursosPorSemestre = $cursos->groupBy('semestre_real');

        // RBAC Data for modals - Docentes can only delegate specific roles and permissions they possess
        $availableRoles = Rol::whereIn('nombre', ['ayudante', 'estudiante'])->orderBy('nombre')->get();

        $delegablePerms = $this->getDelegablePermissions($user);
        // Only show 'Docencia' and 'Ayudantía' modules for Docentes (Business Rule)
        // Filter by slug prefix instead of module
        $availablePermissions = $delegablePerms->filter(function (\App\Models\Usuario\Permiso $p) {
            return str_starts_with($p->slug, 'cursos') || str_starts_with($p->slug, 'actividad:') || str_starts_with($p->slug, 'curso:');
        })->groupBy(fn() => 'Docencia');

        return Inertia::render('docente/Cursos', [
            'cursosSemestre1' => $cursosPorSemestre->get(1, collect())->values()->toArray(),
            'cursosSemestre2' => $cursosPorSemestre->get(2, collect())->values()->toArray(),
            'availableRoles' => $availableRoles,
            'availablePermissions' => $availablePermissions
        ]);
    }

    /**
     * Muestra información detallada de un curso específico.
     * 
     * @param Curso $curso
     * @return \Inertia\Response
     */
    public function show(Curso $curso)
    {
        // Verificar que el docente tenga acceso al curso usando la Policy
        $this->authorize('viewPrograma', $curso);

        /** @var Usuario $user */
        $user = Auth::user();
        $idDocente = $user->docente->id_docente;

        // Cargar relaciones necesarias
        $curso->load([
            'asignacionPlan.asignatura',
            'asignacionPlan.plan.carrera',
            'inscripcionCursos',
        ]);

        // Calcular estadísticas
        $totalEstudiantes = $curso->inscripcionCursos->count();
        // Verificar si existe algún programa para este curso
        $tienePrograma = \App\Models\Curso\Programa::where('id_curso', $curso->id_curso)
            ->where('es_actual', true)
            ->exists();

        // --- Perspectiva de "mi grupo" ---
        $esTitularCurso = $curso->id_docente_titular === $idDocente;

        // Componentes donde el docente está asignado
        $misComponentes = $curso->componentes()
            ->whereHas('docenteComponentes', fn ($q) => $q->where('id_docente', $idDocente))
            ->with([
                'tipoComponente',
                'docenteComponentes' => fn ($q) => $q->orderBy('id_docente_componente'),
                'docenteComponentes.docente.usuario',
            ])
            ->get();
        $misComponentes = \App\Models\Curso\TipoComponente::ordenarCTL($misComponentes);

        $fotoIntranet = app(FotoIntranetService::class);

        // Estudiantes inscritos en esos componentes
        $misEstudiantes = \App\Models\Curso\InscripcionComponente::whereIn(
                'id_componente',
                $misComponentes->pluck('id_componente')
            )
            ->with(['estudiante.usuario', 'componente.tipoComponente'])
            ->get()
            ->map(fn ($ic) => [
                'id_inscripcion_componente' => $ic->id_inscripcion_componente,
                'id_componente'             => $ic->id_componente,
                'tipo_componente'           => $ic->componente->tipoComponente->tipo ?? 'N/A',
                'nota_componente'           => $ic->nota_componente,
                'estudiante' => [
                    'id_estudiante' => $ic->estudiante->id_estudiante,
                    'id_usuario'    => $ic->estudiante->id_usuario,
                    'nombre'        => $ic->estudiante->usuario?->nombre_apellidos_primero ?? '',
                    'username'      => $ic->estudiante->usuario->username ?? '',
                    'rut'           => $ic->estudiante->usuario->rut ?? null,
                    'email'         => $ic->estudiante->usuario->email ?? null,
                    'url_foto'      => $ic->estudiante->usuario?->rut
                        ? $fotoIntranet->getImagenPerfilURL($ic->estudiante->usuario->rut)
                        : null,
                    // Contacto personal (T10): sólo lo ve el equipo docente,
                    // en modo lectura, desde la ficha del estudiante.
                    'contacto'      => $ic->estudiante->contacto(),
                ],
            ])
            ->sortBy('estudiante.nombre')
            ->values();

        // Asistencia agregada por inscripción-componente. Una fila de
        // `curso.asistencia` = un estudiante en una sesión implícita
        // (dia + hora_inicio + hora_fin), así que basta contar filas para
        // saber cuántas sesiones tuvo y en cuántas estuvo presente.
        $inscripcionIds = $misEstudiantes->pluck('id_inscripcion_componente')->all();

        $asistenciaPorInscripcion = empty($inscripcionIds)
            ? collect()
            : DB::table('curso.asistencia')
                ->whereIn('id_inscripcion_componente', $inscripcionIds)
                ->groupBy('id_inscripcion_componente')
                ->selectRaw('id_inscripcion_componente,
                             COUNT(*) AS total,
                             COUNT(*) FILTER (WHERE esta_presente) AS presentes')
                ->get()
                ->keyBy('id_inscripcion_componente');

        $pendientes = $this->pendientesPorEstudiante($misComponentes->pluck('id_componente'));

        $misEstudiantes = $misEstudiantes->map(function ($e) use ($asistenciaPorInscripcion, $pendientes) {
            $fila = $asistenciaPorInscripcion->get($e['id_inscripcion_componente']);
            $e['asistencia'] = [
                'presentes' => (int) ($fila->presentes ?? 0),
                'total'     => (int) ($fila->total ?? 0),
            ];
            $e['pendientes'] = $pendientes[$e['id_componente']][$e['estudiante']['id_estudiante']]
                ?? ['por_revisar' => 0, 'no_entrego' => 0];

            return $e;
        });

        // Nº de sesiones registradas por componente (conteo directo sobre curso.clase).
        $sesionesPorComponente = $misComponentes->isEmpty()
            ? collect()
            : DB::table('curso.clase')
                ->whereIn('id_componente', $misComponentes->pluck('id_componente'))
                ->groupBy('id_componente')
                ->selectRaw('id_componente, COUNT(*) AS sesiones')
                ->pluck('sesiones', 'id_componente');

        $misComponentesData = $misComponentes->map(fn ($c) => [
            'id_componente'   => $c->id_componente,
            'tipo_componente' => $c->tipoComponente->tipo ?? 'N/A',
            'es_titular'      => (bool) ($c->docenteComponentes->firstWhere('id_docente', $idDocente)?->es_titular ?? false),
            'total_docentes'  => $c->docenteComponentes->count(),
            'total_estudiantes' => $misEstudiantes->where('id_componente', $c->id_componente)->count(),
            'total_sesiones'  => (int) ($sesionesPorComponente[$c->id_componente] ?? 0),
            // Mínimo de asistencia (0–100): la ficha marca a quien queda bajo él.
            'porcentaje_asistencia_obligatoria' => $c->porcentaje_asistencia_obligatoria !== null
                ? (float) $c->porcentaje_asistencia_obligatoria
                : null,
        ]);

        // --- Datos adicionales para el titular ---
        $todosComponentesData = collect();

        if ($esTitularCurso) {
            // Todos los componentes del curso con sus docentes
            $todosComponentes = $curso->componentes()
                ->with([
                    'tipoComponente',
                    'docenteComponentes' => fn ($q) => $q->orderBy('es_titular', 'desc'),
                    'docenteComponentes.docente.usuario',
                    'inscripcionComponentes',
                ])
                ->get();
            $todosComponentes = \App\Models\Curso\TipoComponente::ordenarCTL($todosComponentes);

            $todosComponentesData = $todosComponentes->map(fn ($c) => [
                'id_componente'     => $c->id_componente,
                'tipo_componente'   => $c->tipoComponente->tipo ?? 'N/A',
                'total_estudiantes' => $c->inscripcionComponentes->count(),
                'docentes' => $c->docenteComponentes->map(fn ($dc) => [
                    'id_docente_componente' => $dc->id_docente_componente,
                    'id_docente'            => $dc->id_docente,
                    'id_usuario'            => $dc->docente?->usuario?->id_usuario,
                    'nombre'                => trim(
                        ($dc->docente?->usuario?->nombre1 ?? '') . ' ' .
                        ($dc->docente?->usuario?->nombre2 ?? '') . ' ' .
                        ($dc->docente?->usuario?->apellido1 ?? '') . ' ' .
                        ($dc->docente?->usuario?->apellido2 ?? '')
                    ),
                    'es_titular' => $dc->es_titular,
                ])->values(),
            ]);

        }

        // Permisos efectivos del docente en el contexto del curso y por cada componente asignado
        $permissionValidator = app(\App\Services\Authorization\PermissionValidator::class);
        $userPermissions = $permissionValidator->resolveEffectiveSlugsFor($user, $curso);
        $userPermissionsByComponent = $permissionValidator->resolveEffectiveSlugsForResources(
            $user,
            $misComponentes->keyBy('id_componente')
        );

        $delegableCheckContextos = array_values(array_filter(array_merge(
            [$curso->id_contexto],
            $misComponentes->pluck('id_contexto')->all()
        )));
        $puedeDelegarPermisos = !$curso->estaCerrado() && (
            $user->can('manageTeam', $curso)
            || !empty(array_filter(app(PermissionValidator::class)->resolveDelegableSlugsByContexts(
                $user,
                $delegableCheckContextos,
                [
                    Permissions::ACTIVIDADES_VER,
                    Permissions::ACTIVIDADES_EVALUAR,
                    Permissions::COMPONENTES_EDITAR,
                    Permissions::COMPONENTES_ASISTENCIA_VER,
                ]
            )))
        );
        return Inertia::render('docente/CursoDetalle', [
            'curso' => [
                'id_curso' => $curso->id_curso,
                'nombre' => $curso->nombre,
                'etiqueta' => $curso->etiqueta(),
                'cod_curso' => $curso->cod_curso,
                'letra_grupo' => $curso->letra_grupo,
                'fecha_inicio' => $curso->fecha_inicio,
                'fecha_fin' => $curso->fecha_fin,
                'agno_real' => $curso->agno_real,
                'semestre_real' => $curso->semestre_real,
                'estado_interno' => $curso->estado_interno,
                'esta_cerrado' => $curso->estaCerrado(),
                'fecha_cierre' => $curso->fecha_cierre?->toIso8601String(),
                'es_plantilla' => $curso->es_plantilla,
                'tiene_programa' => $tienePrograma,
                'es_titular_curso' => $esTitularCurso,
                'puede_delegar' => $puedeDelegarPermisos,
                'id_docente_titular' => $curso->id_docente_titular,
                // Permite marcar «tú» en el mapa de componentes sin volver a
                // consultar quién es el docente autenticado.
                'id_docente_actual' => $idDocente,
                'userPermissions' => $userPermissions,
                'userPermissionsByComponent' => $userPermissionsByComponent,
                'asignatura' => [
                    'nombre' => $curso->asignacionPlan?->asignatura?->nombre ?? 'N/A',
                    'cod_asignatura' => $curso->asignacionPlan?->asignatura?->cod_asignatura ?? 'N/A',
                    'descripcion' => $curso->asignacionPlan?->asignatura?->descripcion ?? '',
                ],
                'plan' => [
                    'nombre' => $curso->asignacionPlan?->plan?->nombre ?? 'N/A',
                    'carrera' => $curso->asignacionPlan?->plan?->carrera?->nombre ?? 'N/A',
                ],
                'secciones' => [],
                'total_estudiantes' => $totalEstudiantes,
                // «Mensajería · N sin leer» en la cabecera: mismo criterio que el
                // dashboard (difusiones y sus propias conversaciones de curso.mensaje).
                'mensajes_sin_leer' => array_sum(app(\App\Services\MensajeriaService::class)->noLeidosPorComponente(
                    $misComponentes->pluck('id_componente')->map(fn ($id) => (int) $id)->all(),
                    $user->id_usuario,
                )),
            ],
            'mis_componentes' => $misComponentesData->values(),
            'mis_estudiantes' => $misEstudiantes->values(),
            'todos_componentes' => $todosComponentesData->values(),
        ]);
    }

    /**
     * Muestra la página de gestión de docentes del curso (solo titular).
     *
     * Incluye la lista de componentes con sus docentes asignados y la
     * matriz de permisos sobre el syllabus/programa de cada colegiado.
     */
    public function docentes(Curso $curso)
    {
        $this->authorize('viewTeam', $curso);

        /** @var Usuario $user */
        $user = Auth::user();
        $idDocente = $user->docente->id_docente;

        $curso->load([
            'asignacionPlan.asignatura',
            'asignacionPlan.plan.carrera',
        ]);

        // Todos los componentes con docentes
        $todosComponentes = $curso->componentes()
            ->with([
                'tipoComponente',
                'docenteComponentes' => fn ($q) => $q->orderBy('es_titular', 'desc'),
                'docenteComponentes.docente.usuario',
                'inscripcionComponentes',
            ])
            ->get();
        $todosComponentes = \App\Models\Curso\TipoComponente::ordenarCTL($todosComponentes);

        $todosComponentesData = $todosComponentes->map(fn ($c) => [
            'id_componente'     => $c->id_componente,
            'tipo_componente'   => $c->tipoComponente->tipo ?? 'N/A',
            'total_estudiantes' => $c->inscripcionComponentes->count(),
            'docentes' => $c->docenteComponentes->map(fn ($dc) => [
                'id_docente_componente' => $dc->id_docente_componente,
                'id_docente'            => $dc->id_docente,
                'id_usuario'            => $dc->docente?->usuario?->id_usuario,
                'nombre'                => trim(
                    ($dc->docente?->usuario?->nombre1 ?? '') . ' ' .
                    ($dc->docente?->usuario?->nombre2 ?? '') . ' ' .
                    ($dc->docente?->usuario?->apellido1 ?? '') . ' ' .
                    ($dc->docente?->usuario?->apellido2 ?? '')
                ),
                'es_titular' => $dc->es_titular,
            ])->values(),
        ]);

        // Colegiados (excluyendo al titular del curso)
        $colegiadosData = DocenteComponente::whereHas('componente', fn ($q) => $q->where('id_curso', $curso->id_curso))
            ->with('docente.usuario')
            ->get()
            ->map(fn ($dc) => [
                'id_docente'  => $dc->id_docente,
                'id_usuario'  => $dc->docente?->usuario?->id_usuario,
                'nombre'      => trim(
                    ($dc->docente?->usuario?->nombre1 ?? '') . ' ' .
                    ($dc->docente?->usuario?->nombre2 ?? '') . ' ' .
                    ($dc->docente?->usuario?->apellido1 ?? '') . ' ' .
                    ($dc->docente?->usuario?->apellido2 ?? '')
                ),
                'username'    => $dc->docente?->usuario?->username ?? '',
                'es_titular'  => $dc->es_titular,
            ])
            ->filter(fn ($d) => $d['id_docente'] !== $idDocente)
            ->unique('id_docente')
            ->values()
            ->map(function ($col) use ($curso) {
                if ($curso->id_contexto) {
                    $special = \App\Models\Usuario\UsuarioPermisoEspecial::where('id_contexto', $curso->id_contexto)
                        ->where('id_usuario', $col['id_usuario'])
                        ->where('esta_activo', true)
                        ->where('fue_borrado', false)
                        ->get();
                    $col['special_permissions'] = $special->map(fn($perm) => [
                        'id_permiso' => $perm->id_permiso,
                        'esta_permitido' => $perm->esta_permitido,
                        'puede_delegar' => $perm->puede_delegar
                    ])->values();
                } else {
                    $col['special_permissions'] = [];
                }
                return $col;
            });

        // Matriz de permisos del syllabus por cada colegiado
        $syllabusPermsMatrix = $this->buildSyllabusPermissionsMatrix($curso, $colegiadosData);

        $delegablePerms = $this->getDelegablePermissions($user, $curso->id_contexto);
        $available_permissions = $delegablePerms->filter(function (\App\Models\Usuario\Permiso $p) {
            return str_starts_with($p->slug, 'cursos') || str_starts_with($p->slug, 'actividad:') || str_starts_with($p->slug, 'curso:');
        })->groupBy(fn() => 'Docencia');

        return Inertia::render('docente/DocentesCurso', [
            'curso' => [
                'id_curso'     => $curso->id_curso,
                'nombre'       => $curso->nombre,
                'cod_curso'    => $curso->cod_curso,
                'asignatura'   => $curso->asignacionPlan?->asignatura?->nombre ?? 'N/A',
                'etiqueta'     => $curso->etiqueta(),
                'esta_cerrado' => $curso->estaCerrado(),
                'fecha_cierre' => $curso->fecha_cierre?->toIso8601String(),
            ],
            'todos_componentes' => $todosComponentesData->values(),
            'colegiados'        => $colegiadosData->values(),
            'syllabus_matrix'   => $syllabusPermsMatrix,
            'available_permissions' => $available_permissions,
        ]);
    }

    /**
     * Pestaña «Biblioteca» del curso: usa la tabla `bibliografia` como fuente
     * de verdad para el programa vigente, con fallback a `data_syllabus` para
     * programas legacy sin registros en tabla.
     */
    public function biblioteca(Curso $curso)
    {
        $this->authorize('viewPrograma', $curso);

        $programa = Programa::where('id_curso', $curso->id_curso)
            ->where('es_actual', true)
            ->first();

        $bibliografias = [];
        $secciones = [];

        if ($programa) {
            $filas = Bibliografia::where('id_programa', $programa->id_programa)
                ->with(['unidad', 'archivo'])
                ->orderBy('fecha_creacion')
                ->get();

            if ($filas->isNotEmpty()) {
                $bibliografias = $filas->map(function (Bibliografia $b) {
                    $href = null;
                    $hrefDescarga = null;
                    if ($b->uuid_archivo && !$b->es_bibliografia_uta) {
                        $href = "/api/bibliografias/{$b->uuid_bibliografia}/archivo";
                        $hrefDescarga = "/api/bibliografias/{$b->uuid_bibliografia}/descarga";
                    } elseif ($b->url) {
                        $href = $b->url;
                    }

                    return [
                        'uuid_bibliografia' => $b->uuid_bibliografia,
                        'titulo' => $b->titulo,
                        'autor' => $b->autor,
                        'cita' => $b->cita,
                        'editorial' => $b->editorial,
                        'anio' => $b->agno,
                        'es_bibliografia_uta' => (bool) $b->es_bibliografia_uta,
                        'url' => $b->url,
                        'uuid_archivo' => $b->uuid_archivo,
                        'id_unidad' => $b->id_unidad,
                        'num_unidad' => $b->unidad?->num_unidad,
                        'nombre_unidad' => $b->unidad?->nombre,
                        'href' => $href,
                        'href_descarga' => $hrefDescarga,
                        'nombre_archivo' => $b->archivo?->nombre_original,
                    ];
                })->values()->all();
            } else {
                // Fallback para programas legacy (sección VIII en texto/recursos)
                $raw = is_array($programa->data_syllabus)
                    ? $programa->data_syllabus
                    : json_decode((string) $programa->data_syllabus, true);
                $secciones = collect($this->parseSecciones($raw ?? []))
                    ->whereIn('numeral_romano', ['VI', 'VIII'])
                    ->values()
                    ->all();
            }
        }

        $unidadesCurso = Unidad::where('id_curso', $curso->id_curso)
            ->orderBy('num_unidad')
            ->get(['id_unidad', 'num_unidad', 'nombre'])
            ->map(fn (Unidad $u) => [
                'id_unidad' => $u->id_unidad,
                'numero' => $u->num_unidad,
                'titulo' => $u->nombre,
            ])
            ->values()
            ->all();

        $puedeEditar = $programa !== null && (Auth::user()?->can('editarBibliografia', $curso) ?? false);

        return Inertia::render('docente/Biblioteca', [
            'curso' => [
                'id_curso'     => $curso->id_curso,
                'nombre'       => $curso->nombre,
                'etiqueta'     => $curso->etiqueta(),
                'esta_cerrado' => $curso->estaCerrado(),
                'fecha_cierre' => $curso->fecha_cierre?->toIso8601String(),
            ],
            'hayPrograma' => (bool) $programa,
            'idPrograma' => $programa?->id_programa,
            'puedeEditar' => $puedeEditar,
            'bibliografias' => $bibliografias,
            'unidadesCurso' => $unidadesCurso,
            'secciones' => $secciones,
        ]);
    }

    /**
     * Agrega una nueva bibliografía desde la pestaña «Biblioteca», escribiendo
     * de forma sincronizada en la tabla `bibliografia` y en `programa.data_syllabus` (sección VIII).
     *
     * La Biblioteca es material vivo (decisión del 25-11-2026): se le suman
     * recursos aunque el programa esté aprobado, y el alumno los ve de
     * inmediato. Por eso no pasa por `Programa::asegurarEditable()`, que sigue
     * sellando el resto del syllabus aprobado (SEC-01).
     */
    public function storeBibliografia(Request $request, Curso $curso)
    {
        $this->authorize('editarBibliografia', $curso);

        $programa = Programa::where('id_curso', $curso->id_curso)
            ->where('es_actual', true)
            ->first();

        if (!$programa) {
            return redirect()->back()->withErrors([
                'bibliografia' => 'El curso no tiene un programa vigente para asociar bibliografía.',
            ]);
        }

        $validated = $request->validate([
            'titulo' => 'required|string|max:500',
            'autor' => 'nullable|string|max:500',
            'cita' => 'nullable|string|max:10000',
            'editorial' => 'nullable|string|max:500',
            'anio' => 'required|integer|min:1900|max:2100',
            'es_bibliografia_uta' => 'required|boolean',
            'url' => 'nullable|url|max:500',
            'uuid_archivo' => ['nullable', 'uuid', \Illuminate\Validation\Rule::exists(\App\Models\Operaciones\Archivo::class, 'uuid_archivo')],
            'id_unidad' => 'nullable|integer|min:1',
        ]);

        if (!$validated['es_bibliografia_uta'] && empty($validated['url']) && empty($validated['uuid_archivo'])) {
            return redirect()->back()->withErrors([
                'url' => 'Debe proveer una URL externa o subir un archivo físico.',
            ]);
        }

        DB::transaction(function () use ($curso, $programa, $validated) {
            $numUnidad = !empty($validated['id_unidad']) ? (int) $validated['id_unidad'] : null;
            $resolvedIdUnidad = null;
            if ($numUnidad !== null) {
                $resolvedIdUnidad = Unidad::where('id_curso', $curso->id_curso)
                    ->where('num_unidad', $numUnidad)
                    ->value('id_unidad');
            }

            $esUta = (bool) $validated['es_bibliografia_uta'];
            $url = $esUta ? null : ($validated['url'] ?? null);
            $uuidArchivo = $esUta ? null : ($validated['uuid_archivo'] ?? null);
            $autor = !empty($validated['autor']) ? $validated['autor'] : 'S/A';

            $nueva = Bibliografia::create([
                'id_programa' => $programa->id_programa,
                'id_unidad' => $resolvedIdUnidad,
                'titulo' => $validated['titulo'],
                'autor' => $autor,
                'cita' => $validated['cita'] ?? null,
                'editorial' => $validated['editorial'] ?? null,
                'agno' => (int) $validated['anio'],
                'es_bibliografia_uta' => $esUta,
                'url' => $url,
                'uuid_archivo' => $uuidArchivo,
                'agregado_por' => Auth::id(),
            ]);

            $raw = is_array($programa->data_syllabus)
                ? $programa->data_syllabus
                : (json_decode((string) $programa->data_syllabus, true) ?? []);

            // Sólo sincronizar dentro de data_syllabus cuando usa el esquema
            // asociativo moderno (claves romanas) o está vacío; si es formato
            // legacy indexado (`array_is_list`), evitar corromper `secciones`.
            $seccionesActuales = $raw['secciones'] ?? null;
            $esLegacyIndexado = is_array($seccionesActuales)
                && !empty($seccionesActuales)
                && array_is_list($seccionesActuales)
                && isset($seccionesActuales[0]['numeral_romano']);

            if (!$esLegacyIndexado) {
                $existentes = $raw['secciones']['VIII']['contenido']['bibliografias'] ?? [];
                $existentes[] = [
                    'id_bibliografia' => $nueva->uuid_bibliografia,
                    'titulo' => $nueva->titulo,
                    'autor' => $nueva->autor,
                    'cita' => $nueva->cita,
                    'editorial' => $nueva->editorial,
                    'anio' => (int) $nueva->agno,
                    'es_bibliografia_uta' => $esUta,
                    'url' => $nueva->url,
                    'uuid_archivo' => $nueva->uuid_archivo,
                    'id_unidad' => $resolvedIdUnidad !== null ? $numUnidad : null,
                ];

                $raw['secciones']['VIII']['contenido']['bibliografias'] = $existentes;
                $programa->data_syllabus = $raw;
                $programa->save();
            }
        });

        return redirect()->back()->with('success', 'Bibliografía agregada correctamente.');
    }

    /**
     * Pestaña «Gestión» del curso: los accesos al equipo docente, la
     * delegación de permisos, los grupos de trabajo y el syllabus. Lo que
     * sólo puede hacer el titular no se dibuja para los demás.
     */
    public function gestion(Curso $curso)
    {
        $this->authorize('viewPrograma', $curso);

        $usuario = Auth::user();
        $idDocente = $usuario?->docente?->id_docente;
        $programa = \App\Models\Curso\Programa::where('id_curso', $curso->id_curso)
            ->where('es_actual', true)
            ->first();

        $puedeVerActa = $usuario !== null && Gate::forUser($usuario)->allows('view', [Acta::class, $curso]);
        $acta = $puedeVerActa ? $curso->acta()->first() : null;

        return Inertia::render('docente/Gestion', [
            'curso' => [
                'id_curso'         => $curso->id_curso,
                'nombre'           => $curso->nombre,
                'etiqueta'         => $curso->etiqueta(),
                'es_titular_curso' => $idDocente !== null && $curso->id_docente_titular === $idDocente,
                'esta_cerrado'     => $curso->estaCerrado(),
                'fecha_cierre'     => $curso->fecha_cierre?->toIso8601String(),
            ],
            'programa' => $programa ? array_merge(
                ['estado' => $programa->estado],
                \App\Services\SyllabusViewerPresenter::ultimoRechazo($programa),
            ) : null,
            'acta' => $puedeVerActa ? [
                'estado_acta'    => $acta?->estado_acta ?? $curso->estado_acta ?? EstadoActa::NO_ENVIADO->value,
                'version_actual' => (int) ($acta?->version_actual ?? 0),
                'esta_cerrado'   => $curso->estaCerrado(),
            ] : null,
        ]);
    }

    /**
     * Evaluación de un estudiante en las actividades publicadas de su
     * componente, para la pestaña «Evaluación» de su ficha (revisión
     * «Mi UTAmed»): por actividad, el tipo, la nota (individual si la hay) o
     * la calificación de la formativa, el estado de la entrega con las mismas
     * palabras que Actividades y el grupo, para abrir su agenda.
     */
    public function evaluacionEstudiante(Curso $curso, int $componente, int $estudiante)
    {
        $this->authorize('viewPrograma', $curso);

        // Mismo alcance que la pestaña Estudiantes: sólo los componentes que dicta.
        $idDocente = Auth::user()->docente?->id_docente;
        $inscrito = $idDocente && \App\Models\Curso\InscripcionComponente::where('id_componente', $componente)
            ->where('id_estudiante', $estudiante)
            ->whereHas('componente', fn ($q) => $q->where('id_curso', $curso->id_curso)
                ->whereHas('docenteComponentes', fn ($d) => $d->where('id_docente', $idDocente)))
            ->exists();
        abort_unless($inscrito, 404, 'El estudiante no está inscrito en un componente que dictes.');

        $filas = DB::table('agenda.integrante_grupo as ig')
            ->join('agenda.actividad_asignada_grupo as aag', 'aag.id_actividad_asignada_grupo', '=', 'ig.id_actividad_asignada_grupo')
            ->join('agenda.actividad as a', 'a.id_actividad', '=', 'aag.id_actividad')
            ->where('a.id_componente', $componente)
            ->where('a.visible', true)
            ->where('ig.id_estudiante', $estudiante)
            ->orderBy('a.fecha_limite')
            ->orderBy('a.id_actividad')
            ->get([
                'a.id_actividad', 'a.nombre', 'a.tipo_actividad', 'a.tipo_entrega', 'a.es_grupal', 'a.fecha_limite',
                'aag.id_actividad_asignada_grupo as grupo', 'aag.nota', 'ig.nota_individual',
            ]);

        $idsGrupo = $filas->pluck('grupo');
        $conEntrega = $idsGrupo->isEmpty() ? collect() : \App\Models\Agenda\Agenda::entregasVigentes()
            ->whereIn('id_actividad_asignada_grupo', $idsGrupo)
            ->distinct()
            ->pluck('id_actividad_asignada_grupo')
            ->flip();
        $avance = new AvanceEvaluacionService;
        $evaluados = $avance->gruposEvaluados($idsGrupo);
        $calificacion = $avance->calificaciones($idsGrupo);

        return response()->json($filas->map(function ($f) use ($conEntrega, $evaluados, $calificacion) {
            $esSumativa = in_array($f->tipo_actividad, [
                \App\Enums\DB\TipoActividad::SUMATIVA->value,
                \App\Enums\DB\TipoActividad::EXAMEN->value,
            ], true);
            $nota = $f->nota_individual ?? $f->nota;
            $listo = $esSumativa ? $nota !== null : $evaluados->has($f->grupo);
            $estado = $listo ? 'ok' : ($conEntrega->has($f->grupo) || $f->tipo_entrega === 'presencial' ? 'pend' : 'no');

            return [
                'id_actividad' => $f->id_actividad,
                'nombre' => $f->nombre,
                'es_sumativa' => $esSumativa,
                'grupo' => $f->grupo,
                'nota' => $nota !== null ? (float) $nota : null,
                'calificacion' => $esSumativa ? null : $calificacion->get($f->grupo),
                'estado' => $estado,
            ];
        })->values());
    }

    /**
     * Gestión de grupos — /docente/cursos/{curso}/gestion/grupos (revisión
     * «Mi UTAmed»). Primero se elige la actividad grupal; luego se arman y
     * modifican sus grupos con los endpoints de siempre de
     * DocenteActivityController (crear, agregar, quitar, renombrar, eliminar,
     * reutilizar los de otra actividad y copiarlos a otras). Un grupo pertenece
     * a una actividad: la base no tiene grupos de curso.
     */
    public function gestionGrupos(Request $request, Curso $curso)
    {
        $this->authorize('viewPrograma', $curso);

        $actividades = \App\Models\Agenda\Actividad::whereHas('componente', fn ($q) => $q->where('id_curso', $curso->id_curso))
            ->where('es_grupal', true)
            ->withCount('actividadAsignadaGrupos')
            ->with('componente')
            ->orderBy('fecha_limite')
            ->get(['id_actividad', 'id_componente', 'nombre', 'fecha_limite', 'max_integrantes']);

        $elegida = $actividades->firstWhere('id_actividad', $request->integer('actividad')) ?? $actividades->first();

        $fotoIntranet = app(FotoIntranetService::class);
        $grupos = collect();
        if ($elegida) {
            $grupos = \App\Models\Agenda\ActividadAsignadaGrupo::where('id_actividad', $elegida->id_actividad)
                ->with('integranteGrupos.estudiante.usuario')
                ->orderBy('id_actividad_asignada_grupo')
                ->get()
                ->values()
                ->map(fn ($g, $i) => [
                    'grupo' => $g->id_actividad_asignada_grupo,
                    'nombre_grupo' => $g->nombre_grupo,
                    'etiqueta' => \App\Models\Agenda\ActividadAsignadaGrupo::etiqueta(true, $g->nombre_grupo, null, $i + 1),
                    'integrantes' => $g->integranteGrupos
                        ->map(fn ($m) => [
                            'id_estudiante' => $m->id_estudiante,
                            'nombre_completo' => $m->estudiante?->usuario?->nombre_apellidos_primero ?? '',
                            'url_foto' => $m->estudiante?->usuario?->rut
                                ? $fotoIntranet->getImagenPerfilURL($m->estudiante->usuario->rut)
                                : null,
                        ])
                        ->sortBy('nombre_completo')
                        ->values(),
                ]);
        }

        $estudiantes = \App\Models\Curso\InscripcionCurso::where('id_curso', $curso->id_curso)
            ->with('estudiante.usuario')
            ->get()
            ->map(fn ($i) => [
                'id_estudiante' => $i->id_estudiante,
                'nombre_completo' => $i->estudiante?->usuario?->nombre_apellidos_primero ?? '',
                'url_foto' => $i->estudiante?->usuario?->rut
                    ? $fotoIntranet->getImagenPerfilURL($i->estudiante->usuario->rut)
                    : null,
            ])
            ->sortBy('nombre_completo')
            ->values();

        return Inertia::render('docente/GestionGrupos', [
            'curso' => [
                'id_curso'     => $curso->id_curso,
                'nombre'       => $curso->nombre,
                'etiqueta'     => $curso->etiqueta(),
                'esta_cerrado' => $curso->estaCerrado(),
                'fecha_cierre' => $curso->fecha_cierre?->toIso8601String(),
            ],
            'actividades' => $actividades->map(fn ($a) => [
                'id_actividad' => $a->id_actividad,
                'nombre' => $a->nombre,
                'fecha_limite' => $a->fecha_limite?->format('Y-m-d'),
                'max_integrantes' => $a->max_integrantes,
                'cantidad_grupos' => $a->actividad_asignada_grupos_count,
                'editable' => !$curso->estaCerrado() && $this->puedeEditarEvaluacion($request->user(), $curso, $a),
            ])->values(),
            'actividad' => $elegida?->id_actividad,
            'grupos' => $grupos,
            'estudiantes' => $estudiantes,
        ]);
    }

    /**
     * Columna «Pendiente» de la pestaña Estudiantes: por componente y
     * estudiante, cuántas actividades visibles esperan evaluación del docente
     * (entregó y la sumativa no tiene nota o la formativa no está
     * evaluada; mismo criterio que AvanceEvaluacionService) y en
     * cuántas ya cerradas no entregó.
     *
     * @param  \Illuminate\Support\Collection<int,int>  $idsComponente
     * @return array<int, array<int, array{por_revisar:int, no_entrego:int}>>
     */
    private function pendientesPorEstudiante($idsComponente): array
    {
        if ($idsComponente->isEmpty()) {
            return [];
        }

        $filas = DB::table('agenda.integrante_grupo as ig')
            ->join('agenda.actividad_asignada_grupo as aag', 'aag.id_actividad_asignada_grupo', '=', 'ig.id_actividad_asignada_grupo')
            ->join('agenda.actividad as act', 'act.id_actividad', '=', 'aag.id_actividad')
            ->whereIn('act.id_componente', $idsComponente)
            ->where('act.visible', true)
            ->get(['ig.id_estudiante', 'act.id_componente', 'act.id_actividad', 'act.tipo_actividad', 'act.fecha_limite', 'aag.id_actividad_asignada_grupo', 'aag.nota']);

        if ($filas->isEmpty()) {
            return [];
        }

        $idsGrupo = $filas->pluck('id_actividad_asignada_grupo')->unique()->values();
        $conEntrega = DB::table('agenda.agenda as a')
            ->whereIn('a.id_actividad_asignada_grupo', $idsGrupo)
            ->where(fn ($q) => \App\Models\Agenda\Agenda::soloEntregasVigentes($q, 'a'))
            ->distinct()
            ->pluck('a.id_actividad_asignada_grupo')
            ->flip();
        $evaluados = app(AvanceEvaluacionService::class)->gruposEvaluados($idsGrupo);
        $hoy = now()->toDateString();

        $resultado = [];
        foreach ($filas as $f) {
            $celda = &$resultado[$f->id_componente][$f->id_estudiante];
            $celda ??= ['por_revisar' => 0, 'no_entrego' => 0];
            if ($conEntrega->has($f->id_actividad_asignada_grupo)) {
                $evaluada = in_array($f->tipo_actividad, ['SUMATIVA', 'EXAMEN'], true)
                    ? $f->nota !== null
                    : $evaluados->has($f->id_actividad_asignada_grupo);
                if (! $evaluada) {
                    $celda['por_revisar']++;
                }
            } elseif ($f->fecha_limite !== null && substr((string) $f->fecha_limite, 0, 10) < $hoy) {
                $celda['no_entrego']++;
            }
            unset($celda);
        }

        return $resultado;
    }

    /**
     * Construye la matriz de permisos del syllabus para cada colegiado:
     * { permisos: [{slug, nombre}], docentes: [{id_usuario, perms: {slug: bool}}] }
     */
    private function buildSyllabusPermissionsMatrix(Curso $curso, $colegiados): array
    {
        // Permisos relevantes del syllabus
        $syllabusSlugs = Permiso::where('slug', 'like', 'cursos/programas%')
            ->orderBy('slug')
            ->get();

        $permisosList = $syllabusSlugs->map(fn ($p) => [
            'id_permiso' => $p->id_permiso,
            'slug'       => $p->slug,
            'nombre'     => $p->nombre,
        ])->values();

        if (!$curso->id_contexto || $colegiados->isEmpty()) {
            return ['permisos' => $permisosList, 'docentes' => []];
        }

        $idContexto = $curso->id_contexto;
        $permisoIds = $syllabusSlugs->pluck('id_permiso')->toArray();

        // Consultar permisos especiales activos de cada colegiado en el contexto del curso
        $docentesPerms = [];
        foreach ($colegiados as $col) {
            $activePerms = UsuarioPermisoEspecial::where('id_usuario', $col['id_usuario'])
                ->where('id_contexto', $idContexto)
                ->whereIn('id_permiso', $permisoIds)
                ->where('esta_activo', true)
                ->where('fue_borrado', false)
                ->get()
                ->keyBy('id_permiso');

            $permsMap = [];
            foreach ($syllabusSlugs as $p) {
                $upe = $activePerms->get($p->id_permiso);
                $permsMap[$p->slug] = $upe ? (bool) $upe->esta_permitido : false;
            }

            $docentesPerms[] = [
                'id_usuario' => $col['id_usuario'],
                'nombre'     => $col['nombre'],
                'perms'      => $permsMap,
            ];
        }

        return [
            'permisos' => $permisosList,
            'docentes' => $docentesPerms,
        ];
    }


    /**
     * Get permissions the user is allowed to delegate to others.
     */
    private function getDelegablePermissions(Usuario $user, ?int $idContexto = null)
    {
        $effectiveContextIds = $this->getDelegablePermissionContextIds($idContexto);

        // 1. Get delegable permissions from Roles
        try {
            // Get all roles for this user (regardless of context)
            // Teachers should be able to delegate permissions they possess globally
            $roleAssignments = $user->rolesAsignados()
                ->where('usuario.usuario_rol_asignacion.esta_activo', true)
                ->where('usuario.usuario_rol_asignacion.fue_eliminado', false)
                ->get();

            $rolePerms = collect();
            foreach ($roleAssignments as $role) {
                /** @var \App\Models\Usuario\Rol $role */
                // $role is already a Rol model (from belongsToMany)
                if ($role) {
                    // Get permisos for this role with delegation rights
                    $perms = $role->permisos()
                        ->wherePivot('puede_delegar_permiso', true)
                        ->get();

                    // Filter by slug - include 'cursos' prefix for course/activity management
                    foreach ($perms as $perm) {
                        if (str_starts_with($perm->slug, 'cursos') || str_starts_with($perm->slug, 'actividad:') || str_starts_with($perm->slug, 'curso:')) {
                            $rolePerms->push($perm);
                        }
                    }
                }
            }
            $rolePerms = $rolePerms->unique('id_permiso');
        } catch (\Exception $e) {
            Log::error('Error getting role permissions: ' . $e->getMessage());
            $rolePerms = collect();
        }

        // 2. Get delegable permissions from Special Permissions
        try {
            $specialQuery = UsuarioPermisoEspecial::where('id_usuario', $user->id_usuario)
                ->where('esta_activo', true)
                ->where('fue_borrado', false)
                ->where(function ($query) {
                    $query->where('esta_permitido', true)
                        ->orWhereNull('esta_permitido');
                })
                ->where('puede_delegar', true);

            if ($effectiveContextIds !== null) {
                $specialQuery->whereIn('id_contexto', $effectiveContextIds);
            }

            $assignments = $specialQuery->get();
            $specialPerms = collect();

            foreach ($assignments as $assignment) {
                $perm = $assignment->permiso;
                if ($perm && (str_starts_with($perm->slug, 'actividad:') || str_starts_with($perm->slug, 'curso:'))) {
                    $specialPerms->push($perm);
                }
            }
        } catch (\Exception $e) {
            Log::error('Error getting special permissions: ' . $e->getMessage());
            $specialPerms = collect();
        }

        $allDelegable = $rolePerms->concat($specialPerms)->unique('id_permiso');

        // 3. Subtract explicit DENIES the user has in this context
        $deniedPermIds = UsuarioPermisoEspecial::where('id_usuario', $user->id_usuario)
            ->where('esta_activo', true)
            ->where('fue_borrado', false)
            ->where('esta_permitido', false);

        if ($effectiveContextIds !== null) {
            $deniedPermIds->whereIn('id_contexto', $effectiveContextIds);
        }

        $deniedPermIds = $deniedPermIds->pluck('id_permiso')->toArray();

        return $allDelegable->reject(function ($perm) use ($deniedPermIds) {
            return in_array($perm->id_permiso, $deniedPermIds);
        })->values();
    }

    private function getDelegablePermissionContextIds(?int $idContexto): ?array
    {
        if (!$idContexto) {
            return null;
        }

        try {
            $globalContextId = app(GlobalContextService::class)->getContextId();
            return array_values(array_unique([$idContexto, $globalContextId]));
        } catch (\Throwable $e) {
            Log::warning('No se pudo resolver contexto global para permisos delegables', [
                'id_contexto' => $idContexto,
                'error' => $e->getMessage(),
            ]);

            return [$idContexto];
        }
    }

    /**
     * Get permission data for a team member in a course context.
     */
    public function getMemberPermissions(Curso $curso, Usuario $usuario)
    {
        // Security: Ensure the teacher owns the course
        $this->authorize('viewTeam', $curso);

        if (!$curso->id_contexto) {
            return response()->json(['roles' => [], 'special_permissions' => []]);
        }

        // ✅ Validar que usuario es miembro del equipo o docente colegiado del curso
        $isMember = UsuarioRolAsignacion::where('id_contexto', $curso->id_contexto)
            ->where('id_usuario', $usuario->id_usuario)
            ->where('esta_activo', true)
            ->where('fue_eliminado', false)
            ->exists();

        $isColegiadoDocente = DocenteComponente::whereHas('componente', fn ($q) => $q->where('id_curso', $curso->id_curso))
            ->whereHas('docente', fn ($q) => $q->where('id_usuario', $usuario->id_usuario))
            ->exists();

        if (!$isMember && !$isColegiadoDocente) {
            return response()->json(['error' => 'Usuario no es miembro del equipo de este curso'], 404);
        }

        $idContexto = $curso->id_contexto;

        $roles = $usuario->rolesAsignados()
            ->where('usuario.usuario_rol_asignacion.id_contexto', $idContexto)
            ->where('usuario.usuario_rol_asignacion.esta_activo', true)
            ->where('usuario.usuario_rol_asignacion.fue_eliminado', false)
            ->get()
            ->pluck('id_rol');

        $special = $usuario->permisosEspeciales()
            ->where('usuario.usuario_permiso_especial.id_contexto', $idContexto)
            ->where('usuario.usuario_permiso_especial.esta_activo', true)
            ->where('usuario.usuario_permiso_especial.fue_borrado', false)
            ->get();

        // Fetch delegable perms for the AUTHENTICATED teacher in THIS context (Issue 2)
        /** @var Usuario $teacher */
        $teacher = Auth::user();
        $delegablePerms = $this->getDelegablePermissions($teacher, $idContexto);

        // Filter by relevant modules for Docente view
        $available_permissions = $delegablePerms->filter(function (\App\Models\Usuario\Permiso $p) {
            return str_starts_with($p->slug, 'cursos') || str_starts_with($p->slug, 'actividad:') || str_starts_with($p->slug, 'curso:');
        })->groupBy(fn() => 'Docencia');

        // ✅ Return available roles for teacher (only ayudante and estudiante)
        $available_roles = Rol::whereIn('nombre', ['ayudante', 'estudiante'])
            ->orderBy('nombre')
            ->get()
            ->map(fn($rol) => [
                'id_rol' => $rol->id_rol,
                'nombre' => $rol->nombre
            ])
            ->values();

        // Transform special permissions to include only necessary fields
        $specialPermissionsFormatted = $special->map(function ($perm) {
            return [
                'id_permiso' => $perm->id_permiso,
                'esta_permitido' => $perm->esta_permitido,
                'puede_delegar' => $perm->puede_delegar
            ];
        })->values();

        return response()->json([
            'roles' => $roles,
            'special_permissions' => $specialPermissionsFormatted,
            'available_permissions' => $available_permissions,
            'available_roles' => $available_roles
        ]);
    }

    /**
     * Sync permissions for a team member in a course context.
     */
    public function syncMemberPermissions(Request $request, Curso $curso, Usuario $usuario)
    {
        $this->authorize('manageTeam', $curso);

        $validated = $request->validate([
            'roles' => 'array',
            'special_permissions' => 'array'
        ]);

        if (!$curso->id_contexto) {
            return back()->with('error', 'El curso no tiene un contexto configurado.');
        }

        $idContexto = $curso->id_contexto;
        $adminId = Auth::id();
        /** @var Usuario $user */
        $user = Auth::user();

        // Security: A user cannot modify their own permissions (Issue 3)
        if ($usuario->id_usuario === $user->id_usuario) {
            return back()->with('error', 'No puedes modificar tus propios permisos.');
        }

        // Validar que el usuario target es miembro del equipo o docente colegiado del curso
        $isMember = UsuarioRolAsignacion::where('id_contexto', $idContexto)
            ->where('id_usuario', $usuario->id_usuario)
            ->where('esta_activo', true)
            ->where('fue_eliminado', false)
            ->exists();

        $isColegiadoDocente = DocenteComponente::whereHas('componente', fn ($q) => $q->where('id_curso', $curso->id_curso))
            ->whereHas('docente', fn ($q) => $q->where('id_usuario', $usuario->id_usuario))
            ->exists();

        if (!$isMember && !$isColegiadoDocente) {
            return back()->with('error', 'Usuario no es miembro del equipo de este curso.');
        }

        // Get delegable permissions FOR THIS CONTEXT to validate (Issue 2)
        $delegablePermIds = $this->getDelegablePermissions($user, $idContexto)->pluck('id_permiso')->toArray();

        DB::beginTransaction();
        try {
            // 1. Sync Roles - Docentes can only manage specific team roles
            $allowedRoleNames = ['ayudante', 'estudiante'];
            $allowedRoleIds = Rol::whereIn('nombre', $allowedRoleNames)->pluck('id_rol')->toArray();

            // Deactivate ONLY allowed roles first to avoid wiping things teachers shouldn't touch
            UsuarioRolAsignacion::where('id_usuario', $usuario->id_usuario)
                ->where('id_contexto', $idContexto)
                ->whereIn('id_rol', $allowedRoleIds)
                ->where('esta_activo', true)
                ->update(['esta_activo' => false, 'fue_eliminado' => true, 'fecha_fin_real' => now()]);

            if (!empty($validated['roles'])) {
                foreach ($validated['roles'] as $rolId) {
                    // Only sync if it's an allowed role for this context management
                    if (in_array($rolId, $allowedRoleIds)) {
                        $rol = Rol::findOrFail($rolId);
                        $usuario->giveRole($rol)
                            ->on($curso)  // Curso implementa HasOwnedContext
                            ->for(365)
                            ->save();
                    }
                }
            }

            // 2. Sync Special Permissions
            // Docentes can now delegate the permissions they possess to team members
            UsuarioPermisoEspecial::where('id_usuario', $usuario->id_usuario)
                ->where('id_contexto', $idContexto)
                ->whereIn('id_permiso', $delegablePermIds)
                ->where('esta_activo', true)
                ->update(['esta_activo' => false, 'fue_borrado' => true, 'fecha_fin_real' => now()]);

            if (!empty($validated['special_permissions'])) {
                foreach ($validated['special_permissions'] as $permId => $status) {
                    // Extra security check: ensure teacher is delegating only their own permissions
                    if (!in_array($permId, $delegablePermIds)) {
                        continue;
                    }

                    $isObject = is_array($status);
                    $allowed = $isObject ? ($status['allowed'] ?? null) : $status;
                    // Docentes can now delegate permissions they possess to their team members
                    $canDelegate = false;

                    if ($allowed !== null || $canDelegate) {
                        $permisoModel = \App\Models\Usuario\Permiso::findOrFail($permId);
                        $permisoEnum = \App\Support\Permissions::from($permisoModel->slug);
                        $durationDays = $status['duration_days'] ?? 365;
                        
                        $builder = $usuario->givePermission($permisoEnum)
                            ->on($curso)  // Curso implementa HasOwnedContext
                            ->for($durationDays);
                        
                        if ($canDelegate) {
                            $builder->canDelegate();
                        }
                        
                        if ($allowed === false) {
                            $builder->revoke();
                        }
                        
                        $builder->save();
                    }
                }
            }

            DB::commit();
            return back()->with('success', 'Permisos del ayudante actualizados.');
        } catch (\Exception $e) {
            DB::rollBack();
            // B-10: no exponer el mensaje crudo de la excepción al usuario.
            Log::error('[DocenteCurso] Error al sincronizar permisos de miembro', [
                'id_curso'   => $curso->id_curso,
                'id_usuario' => $usuario->id_usuario,
                'error'      => $e->getMessage(),
                'trace'      => $e->getTraceAsString(),
            ]);
            return back()->with('error', 'No se pudieron actualizar los permisos. Por favor, inténtalo nuevamente.');
        }
    }

}
