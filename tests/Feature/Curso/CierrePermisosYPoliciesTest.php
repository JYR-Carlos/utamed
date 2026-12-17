<?php

use App\Enums\DB\TipoActividad;
use App\Models\Administrativo\AsignacionPlan;
use App\Models\Administrativo\Asignatura;
use App\Models\Administrativo\Carrera;
use App\Models\Administrativo\Departamento;
use App\Models\Administrativo\Facultad;
use App\Models\Administrativo\Plan;
use App\Models\Agenda\Actividad;
use App\Models\Curso\Acta;
use App\Models\Curso\Componente;
use App\Models\Curso\Curso;
use App\Models\Curso\DocenteComponente;
use App\Models\Curso\InscripcionComponente;
use App\Models\Curso\InscripcionCurso;
use App\Models\Curso\Programa;
use App\Models\Curso\TipoComponente;
use App\Models\Curso\Unidad;
use App\Models\Usuario\Docente;
use App\Models\Usuario\Estudiante;
use App\Models\Usuario\Permiso;
use App\Models\Usuario\Rol;
use App\Models\Usuario\Usuario;
use App\Models\Usuario\UsuarioPermisoEspecial;
use App\Models\Usuario\UsuarioRolAsignacion;
use App\Services\Authorization\GlobalContextService;
use App\Services\Authorization\PermissionCache;
use App\Services\Authorization\PermissionValidator;
use App\Services\CursoService;
use App\Services\IntranetService;
use App\Services\ProgramaService;
use App\Services\UserCoursesService;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Gate;

uses(DatabaseTransactions::class);

function cppUsuario(string $rut, string $username): Usuario
{
    $usuario = Usuario::firstOrCreate(
        ['rut' => $rut],
        [
            'username'    => $username,
            'passhash'    => bcrypt('password'),
            'nombre1'     => 'Cpp',
            'apellido1'   => $username,
            'esta_activo' => true,
        ]
    );
    $usuario->forceFill(['fecha_cambio_passhash' => now()])->save();

    return $usuario;
}

function cppDarPermiso(Usuario $user, Permissions $permiso, int $idContexto, bool $puedeDelegar = false): UsuarioPermisoEspecial
{
    $p = Permiso::firstOrCreate(
        ['slug' => $permiso->value],
        ['nombre' => $permiso->name, 'descripcion' => $permiso->value]
    );

    $upe = UsuarioPermisoEspecial::updateOrCreate(
        [
            'id_usuario'  => $user->id_usuario,
            'id_permiso'  => $p->id_permiso,
            'id_contexto' => $idContexto,
        ],
        [
            'esta_permitido'           => true,
            'puede_delegar'            => $puedeDelegar,
            'esta_activo'              => true,
            'fue_borrado'              => false,
            'fecha_inicio_planificada' => now()->subMinute(),
            'fecha_fin_planificada'    => now()->addYears(100),
            'fecha_fin_real'           => null,
            'creado_por'               => $user->id_usuario,
        ]
    );

    app(PermissionCache::class)->olvidarUsuario((int) $user->id_usuario);

    return $upe;
}

function cppAsignarRol(Usuario $user, string $nombreRol, int $idContexto, Usuario $actor): UsuarioRolAsignacion
{
    $rol = Rol::firstOrCreate(['nombre' => $nombreRol], ['creado_por' => $actor->id_usuario]);

    $ura = UsuarioRolAsignacion::updateOrCreate(
        [
            'id_usuario'  => $user->id_usuario,
            'id_rol'      => $rol->id_rol,
            'id_contexto' => $idContexto,
        ],
        [
            'asignado_por'             => $actor->id_usuario,
            'fecha_inicio_planificada' => now()->subMinute(),
            'fecha_fin_planificada'    => now()->addYears(100),
            'fecha_fin_real'           => null,
            'esta_activo'              => true,
            'fue_eliminado'            => false,
            'creado_por'               => $actor->id_usuario,
        ]
    );

    app(PermissionCache::class)->olvidarUsuario((int) $user->id_usuario);

    return $ura;
}

beforeEach(function () {
    $intranetMock = Mockery::mock(IntranetService::class);
    $intranetMock->shouldReceive('resolverComponentesDesdeParametros')->andReturn(collect());
    app()->instance(IntranetService::class, $intranetMock);

    $this->globalCtx = app(GlobalContextService::class)->getContextId();

    $facultad = Facultad::firstOrCreate(['nombre' => 'CPP Test Facultad'], ['id_contexto' => $this->globalCtx]);
    $departamento = Departamento::firstOrCreate(
        ['nombre' => 'CPP Test Departamento'],
        ['id_facultad' => $facultad->id_facultad, 'id_contexto' => $this->globalCtx]
    );
    $this->carrera = Carrera::firstOrCreate(
        ['nombre' => 'CPP Test Carrera'],
        ['id_departamento' => $departamento->id_departamento, 'id_contexto' => $this->globalCtx]
    );
    $this->plan = Plan::firstOrCreate(
        ['id_carrera' => $this->carrera->id_carrera, 'agno_plan' => 2026, 'version_plan' => 1],
        ['id_contexto' => $this->globalCtx]
    );
    $this->asignatura = Asignatura::firstOrCreate(
        ['cod_asignatura' => 'CPP-508'],
        [
            'nombre'            => 'Cierre Permisos Policies',
            'creditos_sct'      => 4,
            'horas_catedra'     => 3,
            'horas_taller'      => 2,
            'horas_laboratorio' => 0,
            'horas_dirigidas'   => 0,
            'horas_autonomas'   => 0,
        ]
    );
    AsignacionPlan::firstOrCreate(
        ['id_plan' => $this->plan->id_plan, 'id_asignatura' => $this->asignatura->id_asignatura],
        ['tipo_ramo' => 1, 'agno_planificado' => 1, 'semestre_planificado' => 1]
    );

    $this->tipoCatedra = TipoComponente::firstOrCreate(['tipo' => 'Cátedra']);
    $this->tipoTaller = TipoComponente::firstOrCreate(['tipo' => 'Taller']);

    $this->adminUser = cppUsuario('19555001-1', 'cpp_admin');
    cppDarPermiso($this->adminUser, Permissions::GLOBAL_WILDCARD, $this->globalCtx, true);

    $this->titularUser = cppUsuario('18555002-2', 'cpp_titular');
    $this->titularDoc = Docente::firstOrCreate(
        ['id_usuario' => $this->titularUser->id_usuario],
        ['grado' => 'Magister', 'titulo' => 'Profesor', 'cargo' => 'Titular']
    );

    $this->colegiadoUser = cppUsuario('18555003-3', 'cpp_colegiado');
    $this->colegiadoDoc = Docente::firstOrCreate(
        ['id_usuario' => $this->colegiadoUser->id_usuario],
        ['grado' => 'Magister', 'titulo' => 'Profesor', 'cargo' => 'Colegiado']
    );

    $this->ayudanteUser = cppUsuario('18555004-4', 'cpp_ayudante');
    $this->ayudanteExUser = cppUsuario('18555005-5', 'cpp_ayudante_ex');

    $this->estUser = cppUsuario('21555006-6', 'cpp_est');
    $this->estudiante = Estudiante::firstOrCreate(
        ['id_usuario' => $this->estUser->id_usuario],
        ['id_carrera' => $this->carrera->id_carrera, 'agno_ingreso' => 2025]
    );
});

it('revoca URA y UPE del curso y descendientes al cerrar y conserva lectura historica en Policies y portales', function () {
    $curso = app(CursoService::class)->create([
        'id_asignatura'                => $this->asignatura->id_asignatura,
        'id_plan'                      => $this->plan->id_plan,
        'agno_real'                    => 2026,
        'semestre_real'                => 1,
        'fecha_inicio'                 => '2026-03-02',
        'fecha_fin'                    => '2026-07-10',
        'id_docente_sugerido'          => $this->titularDoc->id_docente,
        'id_tipo_componente_principal' => $this->tipoCatedra->id_tipo_componente,
        'tipos_componente_ids'         => [$this->tipoTaller->id_tipo_componente],
        'es_plantilla'                 => false,
        'porcentaje_asistencia_minima' => 70.0,
    ]);

    $catedra = $curso->componentes()->where('id_tipo_componente', $this->tipoCatedra->id_tipo_componente)->firstOrFail();
    $taller = $curso->componentes()->where('id_tipo_componente', $this->tipoTaller->id_tipo_componente)->firstOrFail();

    DocenteComponente::create([
        'id_componente' => $taller->id_componente,
        'id_docente'    => $this->colegiadoDoc->id_docente,
        'es_titular'    => false,
    ]);

    $unidad = Unidad::create(['id_curso' => $curso->id_curso, 'num_unidad' => 1, 'nombre' => 'U1']);
    $actividad = Actividad::create([
        'nombre'         => 'Evaluación Cátedra',
        'fecha_limite'   => now()->addDays(5),
        'visible'        => true,
        'ponderacion'    => 100,
        'exigencia'      => 60,
        'tipo_actividad' => TipoActividad::SUMATIVA->value,
        'tipo_entrega'   => 'online',
        'es_grupal'      => false,
        'es_plantilla'   => false,
        'id_componente'  => $catedra->id_componente,
        'id_unidad'      => $unidad->id_unidad,
    ]);
    $actTaller = Actividad::create([
        'nombre'         => 'Evaluación Taller',
        'fecha_limite'   => now()->addDays(5),
        'visible'        => true,
        'ponderacion'    => 100,
        'exigencia'      => 60,
        'tipo_actividad' => TipoActividad::SUMATIVA->value,
        'tipo_entrega'   => 'online',
        'es_grupal'      => false,
        'es_plantilla'   => false,
        'id_componente'  => $taller->id_componente,
        'id_unidad'      => $unidad->id_unidad,
    ]);
    $actividad->refresh();
    $actTaller->refresh();

    $programa = ProgramaService::generateProgramaWithSyllabus($curso, $this->titularUser);

    $inscripcion = InscripcionCurso::create([
        'id_curso'            => $curso->id_curso,
        'id_estudiante'       => $this->estudiante->id_estudiante,
        'cod_inscripcion_uta' => 'CPP-INS-1',
        'num_intento'         => 1,
        'fecha_inscripcion'   => now()->toDateString(),
        'estado_inscripcion'  => 'INSCRITO',
    ]);
    InscripcionComponente::create([
        'id_componente' => $catedra->id_componente,
        'id_estudiante' => $this->estudiante->id_estudiante,
    ]);

    // Permisos y roles en curso, componente y actividad
    cppDarPermiso($this->titularUser, Permissions::CURSOS_EDITAR, $curso->id_contexto, true);
    cppDarPermiso($this->titularUser, Permissions::ACTIVIDADES_EVALUAR, $actividad->id_contexto);
    cppDarPermiso($this->colegiadoUser, Permissions::ACTIVIDADES_VER, $taller->id_contexto);
    cppDarPermiso($this->colegiadoUser, Permissions::ACTIVIDADES_EVALUAR, $taller->id_contexto);
    cppDarPermiso($this->colegiadoUser, Permissions::COMPONENTES_ASISTENCIA_VER, $taller->id_contexto);
    cppAsignarRol($this->ayudanteUser, 'Ayudante', $curso->id_contexto, $this->titularUser);
    cppDarPermiso($this->ayudanteUser, Permissions::CURSOS_PROGRAMAS_VER_TODOS, $curso->id_contexto);

    // Ayudante removido manualmente antes del cierre NO debe conservar lectura
    $uraRemovida = cppAsignarRol($this->ayudanteExUser, 'Ayudante', $curso->id_contexto, $this->titularUser);
    $uraRemovida->update(['esta_activo' => false, 'fue_eliminado' => true, 'fecha_fin_real' => now()->subDay()]);

    $validator = app(PermissionValidator::class);
    expect($validator->validate($this->titularUser, Permissions::CURSOS_EDITAR, $curso))->toBeTrue()
        ->and($validator->validate($this->titularUser, Permissions::ACTIVIDADES_EVALUAR, $actividad))->toBeTrue()
        ->and($validator->validate($this->colegiadoUser, Permissions::ACTIVIDADES_EVALUAR, $taller))->toBeTrue();

    // Cerrar el curso oficialmente
    $curso->cerrarPorFirmaExterna($this->adminUser, 'Cierre oficial test');
    $curso->refresh();

    // 1) URA y UPE en curso, componentes y actividades quedan revocadas sin marcar borrado manual
    $contextosCursoYDesc = [$curso->id_contexto, $catedra->id_contexto, $taller->id_contexto, $actividad->id_contexto, $actTaller->id_contexto];
    $urasActivas = UsuarioRolAsignacion::whereIn('id_contexto', $contextosCursoYDesc)
        ->where(fn ($q) => $q->where('esta_activo', true)->orWhereNull('fecha_fin_real'))
        ->count();
    $upesActivas = UsuarioPermisoEspecial::whereIn('id_contexto', $contextosCursoYDesc)
        ->where(fn ($q) => $q->where('esta_activo', true)->orWhereNull('fecha_fin_real'))
        ->count();

    expect($urasActivas)->toBe(0)
        ->and($upesActivas)->toBe(0)
        ->and($validator->validate($this->titularUser, Permissions::CURSOS_EDITAR, $curso))->toBeFalse()
        ->and($validator->validate($this->titularUser, Permissions::ACTIVIDADES_EVALUAR, $actividad))->toBeFalse()
        ->and($validator->validate($this->colegiadoUser, Permissions::ACTIVIDADES_EVALUAR, $taller))->toBeFalse()
        ->and($validator->validate($this->ayudanteUser, Permissions::CURSOS_PROGRAMAS_VER_TODOS, $curso))->toBeFalse();

    // 2) Titular conserva lectura histórica en Policies, pero ninguna mutación
    expect($this->titularUser->can('view', $curso))->toBeTrue()
        ->and($this->titularUser->can('viewPrograma', $curso))->toBeTrue()
        ->and($this->titularUser->can('viewTeam', $curso))->toBeTrue()
        ->and($this->titularUser->can('verArchivosBiblioteca', $curso))->toBeTrue()
        ->and(Gate::forUser($this->titularUser)->allows('view', [Acta::class, $curso]))->toBeTrue()
        ->and(Gate::forUser($this->titularUser)->allows('verificarEstadoExterno', [Acta::class, $curso]))->toBeTrue()
        ->and($this->titularUser->can('view', $actividad))->toBeTrue()
        ->and($this->titularUser->can('verEntregas', $actividad))->toBeTrue()
        ->and($this->titularUser->can('verAsistencia', $catedra))->toBeTrue()
        ->and($this->titularUser->can('view', $inscripcion))->toBeTrue()
        ->and($this->titularUser->can('view', $programa))->toBeTrue()
        ->and($this->titularUser->can('view', $unidad))->toBeTrue()
        ->and(Gate::forUser($this->titularUser)->allows('delegarPermisos', [$curso]))->toBeFalse()
        ->and($this->titularUser->can('update', $curso))->toBeFalse()
        ->and($this->titularUser->can('evaluar', $actividad))->toBeFalse()
        ->and($this->titularUser->can('create', [Actividad::class, $curso]))->toBeFalse()
        ->and($this->titularUser->can('registrarAsistencia', $catedra))->toBeFalse();

    // 3) Docente de componente conserva lectura solo sobre su componente (sin viewTeam)
    expect($this->colegiadoUser->can('viewPrograma', $curso))->toBeTrue()
        ->and($this->colegiadoUser->can('viewTeam', $curso))->toBeFalse()
        ->and($this->colegiadoUser->can('view', $actTaller))->toBeTrue()
        ->and($this->colegiadoUser->can('view', $actividad))->toBeFalse()
        ->and($this->colegiadoUser->can('verAsistencia', $taller))->toBeTrue()
        ->and($this->colegiadoUser->can('verAsistencia', $catedra))->toBeFalse()
        ->and($this->colegiadoUser->can('evaluar', $actTaller))->toBeFalse();

    // 4) Estudiante conserva lectura histórica
    expect($this->estUser->can('view', $curso))->toBeTrue()
        ->and($this->estUser->can('verArchivosBiblioteca', $curso))->toBeTrue()
        ->and($this->estUser->can('view', $inscripcion))->toBeTrue();

    // 5) Ayudante conserva acceso solo lectura (sin mutación), mientras el removido manualmente queda bloqueado
    $cursosAyudante = app(UserCoursesService::class)->getAyudanteCourses($this->ayudanteUser);
    $cursosAyudanteEx = app(UserCoursesService::class)->getAyudanteCourses($this->ayudanteExUser);

    expect(collect($cursosAyudante)->pluck('id_curso'))->toContain($curso->id_curso)
        ->and($cursosAyudanteEx)->toBeEmpty()
        ->and($this->ayudanteUser->can('view', $curso))->toBeTrue()
        ->and($this->ayudanteUser->can('viewPrograma', $curso))->toBeTrue()
        ->and($this->ayudanteExUser->can('view', $curso))->toBeFalse();

    // 6) Portales HTTP: Docente y Ayudante siguen accediendo a vistas GET en solo lectura tras revocación
    $this->actingAs($this->titularUser)
        ->get(route('docente.cursos.actividades.evaluacion', [$curso->id_curso, $actividad->id_actividad]))
        ->assertOk();

    $this->actingAs($this->titularUser)
        ->get(route('docente.cursos.componentes.asistencia.index', [$curso->id_curso, $catedra->id_componente]))
        ->assertOk();

    $this->actingAs($this->ayudanteUser)
        ->get(route('ayudante.cursos.show', $curso->id_curso))
        ->assertOk();

    $this->actingAs($this->ayudanteUser)
        ->get(route('ayudante.cursos.programa.show', $curso->id_curso))
        ->assertOk();

    $this->actingAs($this->ayudanteUser)
        ->get(route('ayudante.cursos.programa.edit', $curso->id_curso))
        ->assertRedirect(route('ayudante.cursos.programa.show', $curso->id_curso));

    $this->actingAs($this->ayudanteExUser)
        ->get(route('ayudante.cursos.show', $curso->id_curso))
        ->assertRedirect('/dashboard');
});
