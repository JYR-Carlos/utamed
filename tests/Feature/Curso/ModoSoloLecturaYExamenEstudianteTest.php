<?php

use App\Enums\DB\EstadoRubrica;
use App\Enums\DB\TipoActividad;
use App\Exceptions\CursoCerradoException;
use App\Models\Administrativo\AsignacionPlan;
use App\Models\Administrativo\Asignatura;
use App\Models\Administrativo\Carrera;
use App\Models\Administrativo\Departamento;
use App\Models\Administrativo\Facultad;
use App\Models\Administrativo\Plan;
use App\Models\Curso\Componente;
use App\Models\Curso\Curso;
use App\Models\Curso\DocenteComponente;
use App\Models\Curso\InscripcionCurso;
use App\Models\Curso\Programa;
use App\Models\Curso\TipoComponente;
use App\Models\Usuario\Docente;
use App\Models\Usuario\Estudiante;
use App\Models\Agenda\Rubrica;
use App\Models\Usuario\Permiso;
use App\Models\Usuario\Rol;
use App\Models\Usuario\Usuario;
use App\Models\Usuario\UsuarioPermisoEspecial;
use App\Models\Usuario\UsuarioRolAsignacion;
use App\Services\Agenda\GrupoIndividualService;
use App\Services\Authorization\GlobalContextService;
use App\Services\Authorization\PermissionCache;
use App\Services\Curso\ExamenActividadService;
use App\Services\CursoService;
use App\Services\IntranetService;
use App\Services\MensajeriaService;
use App\Services\Student\RendimientoCursoEstudiante;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

uses(DatabaseTransactions::class);

function slCrearUsuario(string $rut, string $username): Usuario
{
    $usuario = Usuario::firstOrCreate(
        ['rut' => $rut],
        [
            'username'    => $username,
            'passhash'    => bcrypt('password'),
            'nombre1'     => 'SoloLectura',
            'apellido1'   => $username,
            'esta_activo' => true,
        ]
    );
    $usuario->forceFill(['fecha_cambio_passhash' => now()])->save();

    return $usuario;
}

function slAsignarRol(Usuario $usuario, string $nombreRol, Usuario $actor, ?int $idContexto = 1): void
{
    $rol = Rol::firstOrCreate(['nombre' => $nombreRol], ['creado_por' => $actor->id_usuario]);
    UsuarioRolAsignacion::firstOrCreate(
        ['id_usuario' => $usuario->id_usuario, 'id_rol' => $rol->id_rol, 'id_contexto' => $idContexto],
        [
            'asignado_por'             => $actor->id_usuario,
            'fecha_inicio_planificada' => now()->subMinute(),
            'fecha_fin_planificada'    => now()->addYears(100),
            'esta_activo'              => true,
            'fue_eliminado'            => false,
            'creado_por'               => $actor->id_usuario,
        ]
    );
}

function slDarPermiso(Usuario $user, Permissions $permiso, int $idContexto): void
{
    $p = Permiso::firstOrCreate(
        ['slug' => $permiso->value],
        ['nombre' => $permiso->name, 'descripcion' => $permiso->value]
    );

    UsuarioPermisoEspecial::updateOrCreate(
        [
            'id_usuario'  => $user->id_usuario,
            'id_permiso'  => $p->id_permiso,
            'id_contexto' => $idContexto,
        ],
        [
            'esta_permitido'           => true,
            'puede_delegar'            => false,
            'esta_activo'              => true,
            'fue_borrado'              => false,
            'fecha_inicio_planificada' => now()->subMinute(),
            'fecha_fin_planificada'    => now()->addYears(100),
            'fecha_fin_real'           => null,
            'creado_por'               => $user->id_usuario,
        ]
    );

    app(PermissionCache::class)->olvidarUsuario((int) $user->id_usuario);
}

beforeEach(function () {
    $intranetMock = Mockery::mock(IntranetService::class);
    $intranetMock->shouldReceive('resolverComponentesDesdeParametros')->andReturn(collect());
    app()->instance(IntranetService::class, $intranetMock);

    $facultad = Facultad::firstOrCreate(['nombre' => 'SL Test Facultad'], ['id_contexto' => 1]);
    $departamento = Departamento::firstOrCreate(
        ['nombre' => 'SL Test Departamento'],
        ['id_facultad' => $facultad->id_facultad, 'id_contexto' => 1]
    );
    $this->carrera = Carrera::firstOrCreate(
        ['nombre' => 'SL Test Carrera'],
        ['id_departamento' => $departamento->id_departamento, 'id_contexto' => 1]
    );
    $this->plan = Plan::firstOrCreate(
        ['id_carrera' => $this->carrera->id_carrera, 'agno_plan' => 2026, 'version_plan' => 1],
        ['id_contexto' => 1]
    );
    $this->asignatura = Asignatura::firstOrCreate(
        ['cod_asignatura' => 'SLM-506'],
        [
            'nombre'            => 'Solo Lectura Y Examen',
            'creditos_sct'      => 4,
            'horas_catedra'     => 3,
            'horas_taller'      => 2,
            'horas_laboratorio' => 0,
            'horas_dirigidas'   => 0,
            'horas_autonomas'   => 0,
        ]
    );
    $this->asignacionPlan = AsignacionPlan::firstOrCreate(
        ['id_plan' => $this->plan->id_plan, 'id_asignatura' => $this->asignatura->id_asignatura],
        ['tipo_ramo' => 1, 'agno_planificado' => 1, 'semestre_planificado' => 1]
    );

    $this->tipoCatedra = TipoComponente::firstOrCreate(['tipo' => 'Cátedra']);

    $this->globalCtx = app(GlobalContextService::class)->getContextId();

    $this->adminUser = slCrearUsuario('19050600-1', 'sl_admin_docente');
    slDarPermiso($this->adminUser, Permissions::GLOBAL_WILDCARD, $this->globalCtx);
    slAsignarRol($this->adminUser, 'SuperAdmin', $this->adminUser, $this->globalCtx);
    slAsignarRol($this->adminUser, 'Docente', $this->adminUser, $this->globalCtx);

    $this->docente = Docente::firstOrCreate(
        ['id_usuario' => $this->adminUser->id_usuario],
        ['grado' => 'Doctor', 'titulo' => 'Docente Test', 'cargo' => 'Titular']
    );

    $this->ayudanteUser = slCrearUsuario('18050601-2', 'sl_ayudante');
    slAsignarRol($this->ayudanteUser, 'Ayudante', $this->adminUser, $this->globalCtx);

    $this->estUser = slCrearUsuario('21050602-3', 'sl_estudiante');
    slAsignarRol($this->estUser, 'Estudiante', $this->adminUser, $this->globalCtx);
    $this->estudiante = Estudiante::firstOrCreate(
        ['id_usuario' => $this->estUser->id_usuario],
        ['id_carrera' => $this->carrera->id_carrera, 'agno_ingreso' => 2025]
    );
});

function slCrearCurso($test): Curso
{
    $curso = app(CursoService::class)->create([
        'id_asignatura'                => $test->asignatura->id_asignatura,
        'id_plan'                      => $test->plan->id_plan,
        'agno_real'                    => 2026,
        'semestre_real'                => 1,
        'fecha_inicio'                 => '2026-03-02',
        'id_docente_sugerido'          => $test->docente->id_docente,
        'id_tipo_componente_principal' => $test->tipoCatedra->id_tipo_componente,
        'tipos_componente_ids'         => [],
    ]);

    $comp = $curso->componentes()->firstOrFail();

    DocenteComponente::firstOrCreate([
        'id_componente' => $comp->id_componente,
        'id_docente'    => $test->docente->id_docente,
    ], [
        'es_titular' => true,
    ]);

    InscripcionCurso::firstOrCreate([
        'id_curso'      => $curso->id_curso,
        'id_estudiante' => $test->estudiante->id_estudiante,
    ], [
        'cod_inscripcion_uta' => 'SL-INS-506-' . $curso->id_curso,
        'num_intento'         => 1,
        'fecha_inscripcion'   => now()->toDateString(),
        'estado_inscripcion'  => 'INSCRITO',
    ]);

    return $curso;
}

it('expone esta_cerrado y fecha_cierre en vistas Docente, Admin, Ayudante y Estudiante cuando el curso está cerrado', function () {
    $curso = slCrearCurso($this);
    $comp = $curso->componentes()->firstOrFail();

    // Asignar ayudante al curso (con permiso de lectura/ctx en componente o contexto global)
    $docAyudante = Docente::firstOrCreate(
        ['id_usuario' => $this->ayudanteUser->id_usuario],
        ['grado' => 'Bachiller', 'titulo' => 'Ayudante', 'cargo' => 'Ayudante']
    );
    DocenteComponente::firstOrCreate([
        'id_componente' => $comp->id_componente,
        'id_docente'    => $docAyudante->id_docente,
    ], [
        'es_titular' => false,
    ]);
    slAsignarRol($this->ayudanteUser, 'Ayudante', $this->adminUser, $curso->id_contexto);

    // Programa para probar rutas de programa/syllabus
    $programa = Programa::create([
        'id_curso'         => $curso->id_curso,
        'version_programa' => 1,
        'estado'           => 'BASICO_COMPLETO',
        'creado_por'       => $this->adminUser->id_usuario,
        'es_actual'        => true,
        'data_syllabus'    => [
            'tipo_syllabus'      => 'BASICO',
            'metadata'           => ['asignatura' => []],
            'ponderacion'        => 0,
            'unidades'           => [],
            'secciones'          => [],
        ],
    ]);

    $examen = app(ExamenActividadService::class)->obtenerExamenDeCurso($curso);
    $examen->update(['visible' => true]);
    $grupo = app(GrupoIndividualService::class)->asegurarGrupo($examen, $this->estudiante->id_estudiante);

    // Cerrar el curso por firma externa
    $curso->cerrarPorFirmaExterna($this->adminUser, 'Firma oficial Oracle test');
    $curso->refresh();

    // 1. Docente Inertia + JSON endpoints
    $this->actingAs($this->adminUser)
        ->get(route('docente.cursos.show', ['curso' => $curso->id_curso]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('curso.esta_cerrado', true)
            ->where('curso.fecha_cierre', fn ($v) => is_string($v) && $v !== '')
        );

    $this->actingAs($this->adminUser)
        ->get(route('docente.cursos.actividades.index', ['curso' => $curso->id_curso]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('curso.esta_cerrado', true));

    $this->actingAs($this->adminUser)
        ->get(route('docente.cursos.gestion', ['curso' => $curso->id_curso]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('curso.esta_cerrado', true));

    $this->actingAs($this->adminUser)
        ->get(route('docente.cursos.gestion.grupos', ['curso' => $curso->id_curso]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('curso.esta_cerrado', true)
            ->where('actividades', fn ($acts) => collect($acts)->every(fn ($a) => $a['editable'] === false))
        );

    $this->actingAs($this->adminUser)
        ->get(route('docente.cursos.mensajes.index', ['curso' => $curso->id_curso]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('curso.esta_cerrado', true));

    $this->actingAs($this->adminUser)
        ->get(route('docente.cursos.biblioteca', ['curso' => $curso->id_curso]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('curso.esta_cerrado', true));

    $this->actingAs($this->adminUser)
        ->get(route('docente.cursos.docentes', ['curso' => $curso->id_curso]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('curso.esta_cerrado', true));

    $this->actingAs($this->adminUser)
        ->get(route('docente.cursos.delegacion-permisos.index', ['curso' => $curso->id_curso]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('curso.esta_cerrado', true));

    $this->actingAs($this->adminUser)
        ->get(route('docente.cursos.programa.show', ['curso' => $curso->id_curso]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('curso.esta_cerrado', true)
            ->where('canEdit', false)
        );

    $this->actingAs($this->adminUser)
        ->get(route('docente.cursos.programa.edit', ['curso' => $curso->id_curso]))
        ->assertRedirect(route('docente.cursos.programa.show', ['curso' => $curso->id_curso]))
        ->assertSessionHas('error');

    $this->actingAs($this->adminUser)
        ->get(route('docente.calificaciones.centro', ['curso_id' => $curso->id_curso]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('cursos', fn ($cursos) => collect($cursos)->contains(fn ($c) => $c['id_curso'] === $curso->id_curso && $c['esta_cerrado'] === true))
        );

    $this->actingAs($this->adminUser)
        ->get(route('docente.asistencia.centro', ['curso_id' => $curso->id_curso]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('cursos', fn ($cursos) => collect($cursos)->contains(fn ($c) => $c['id_curso'] === $curso->id_curso && $c['esta_cerrado'] === true))
        );

    $this->actingAs($this->adminUser)
        ->getJson(route('docente.cursos.componentes.asistencia.index', [
            'curso'      => $curso->id_curso,
            'componente' => $comp->id_componente,
        ]))
        ->assertOk()
        ->assertJsonPath('curso_esta_cerrado', true);

    $this->actingAs($this->adminUser)
        ->getJson(route('docente.cursos.actividades.grupos.agenda', [
            'curso'     => $curso->id_curso,
            'actividad' => $examen->id_actividad,
            'grupo'     => $grupo->id_actividad_asignada_grupo,
        ]))
        ->assertOk()
        ->assertJsonPath('curso.esta_cerrado', true);

    $this->actingAs($this->adminUser)
        ->get(route('docente.cursos.actividades.evaluacion', [
            'curso'     => $curso->id_curso,
            'actividad' => $examen->id_actividad,
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('puede_editar_rubrica', false));

    // 2. Admin
    $this->actingAs($this->adminUser)
        ->get(route('admin.cursos.index', ['status' => 'inactive', 'search' => $curso->cod_curso]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('cursos.data', fn ($items) => collect($items)->contains(fn ($c) => $c['id_curso'] === $curso->id_curso && $c['esta_cerrado'] === true))
        );

    $this->actingAs($this->adminUser)
        ->get(route('admin.inscripciones_cursos.index', ['id_curso' => $curso->id_curso]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('cursos.0.esta_cerrado', true)
        );

    $this->actingAs($this->adminUser)
        ->get(route('admin.syllabus.index', ['search' => $curso->cod_curso]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('cursos', fn ($items) => collect($items)->contains(fn ($c) => $c['id_curso'] === $curso->id_curso && $c['esta_cerrado'] === true))
        );

    $this->actingAs($this->adminUser)
        ->get(route('admin.cursos.programa.revisar', ['curso' => $curso->id_curso]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('curso.esta_cerrado', true));

    // 3. Ayudante
    $this->actingAs($this->ayudanteUser)
        ->get(route('ayudante.cursos.show', ['curso' => $curso->id_curso]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('curso.esta_cerrado', true));

    $this->actingAs($this->ayudanteUser)
        ->get(route('ayudante.cursos.mensajeria.index', ['curso' => $curso->id_curso]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('curso.esta_cerrado', true));

    // 4. Estudiante
    $this->actingAs($this->estUser)
        ->get(route('estudiante.cursos.show', ['curso' => $curso->id_curso]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('curso.esta_cerrado', true)
            ->where('curso.fecha_cierre', fn ($v) => is_string($v) && $v !== '')
        );

    $this->actingAs($this->estUser)
        ->get(route('estudiante.cursos.actividades.show', [
            'curso'     => $curso->id_curso,
            'actividad' => $examen->id_actividad,
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('esta_cerrado', true));

    $this->actingAs($this->estUser)
        ->get(route('estudiante.dashboard'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('cursos', fn ($cursos) => collect($cursos)->contains(fn ($c) => $c['id_curso'] === $curso->id_curso && $c['esta_cerrado'] === true))
        );
});

it('expone EXAMEN al estudiante solo cuando es visible, soporta rúbrica 200 y no falla al subir entrega sin fecha límite', function () {
    Storage::fake('local');

    $curso = slCrearCurso($this);
    $examen = app(ExamenActividadService::class)->obtenerExamenDeCurso($curso);

    // 1. EXAMEN oculto: excluido de lista y retorna 403 en ficha de actividad
    $this->actingAs($this->estUser)
        ->get(route('estudiante.cursos.show', ['curso' => $curso->id_curso]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('actividades', fn ($acts) => !collect($acts)->contains(fn ($a) => $a['id_actividad'] === $examen->id_actividad))
        );

    $this->actingAs($this->estUser)
        ->get(route('estudiante.cursos.actividades.show', [
            'curso'     => $curso->id_curso,
            'actividad' => $examen->id_actividad,
        ]))
        ->assertForbidden();

    // 2. EXAMEN visible, calificado numéricamente (sin rúbrica): visible y no contamina PP
    $examen->update(['visible' => true]);
    $grupo = app(GrupoIndividualService::class)->asegurarGrupo($examen, $this->estudiante->id_estudiante);
    app(\App\Models\Agenda\IntegranteGrupo::class);
    $integrante = \App\Models\Agenda\IntegranteGrupo::where('id_actividad_asignada_grupo', $grupo->id_actividad_asignada_grupo)
        ->where('id_estudiante', $this->estudiante->id_estudiante)
        ->firstOrFail();

    $grupo->update(['nota' => 5.4, 'fecha_evaluacion' => now()]);
    $integrante->update(['nota_individual' => 5.4]);

    $this->actingAs($this->estUser)
        ->get(route('estudiante.cursos.show', ['curso' => $curso->id_curso]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('actividades', function ($acts) use ($examen) {
                $item = collect($acts)->firstWhere('id_actividad', $examen->id_actividad);

                return $item !== null
                    && $item['es_examen'] === true
                    && $item['es_sumativa'] === true
                    && $item['ya_evaluada'] === true;
            })
        );

    $rendimiento = app(RendimientoCursoEstudiante::class)->calcular($curso, $this->estudiante);
    expect($rendimiento['nota_presentacion'] ?? null)->toBeNull();

    $this->actingAs($this->estUser)
        ->get(route('estudiante.cursos.actividades.show', [
            'curso'     => $curso->id_curso,
            'actividad' => $examen->id_actividad,
        ]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('es_examen', true)
            ->where('es_sumativa', true)
            ->where('ultima_nota', fn ($n) => (float) $n === 5.4)
            ->where('esta_cerrado', false)
        );

    // 3. EXAMEN con rúbrica retorna 200 en GET .../rubrica (en vez de 404)
    Rubrica::create([
        'id_actividad'   => $examen->id_actividad,
        'rubrica'        => ['columnas' => [], 'niveles' => [], 'detalles_evaluacion' => ['puntaje_total' => 20]],
        'estado_rubrica' => EstadoRubrica::POSTULADA->value,
    ]);

    $this->actingAs($this->estUser)
        ->getJson(route('estudiante.cursos.actividades.rubrica', [
            'curso'     => $curso->id_curso,
            'actividad' => $examen->id_actividad,
        ]))
        ->assertOk()
        ->assertJsonStructure(['rubrica', 'exigencia']);

    // 4. EXAMEN abierto con fecha_limite = null no falla en storeEntrega con Call to copy() on null
    $examen->update(['fecha_limite' => null, 'tipo_entrega' => 'actividad']);
    $grupo->update(['nota' => null, 'fecha_evaluacion' => null]);
    $integrante->update(['nota_individual' => null]);

    $pdf = UploadedFile::fake()->create('examen-respuesta.pdf', 50, 'application/pdf');
    $response = $this->actingAs($this->estUser)
        ->post(route('estudiante.actividades.agenda.storeEntrega', [
            'actividadAsignadaGrupo' => $grupo->id_actividad_asignada_grupo,
        ]), [
            'archivo' => $pdf,
            'mensaje' => 'Entrega prueba examen sin fecha límite',
        ]);

    expect($response->getStatusCode())->toBeLessThan(500);
});

it('bloquea MensajeriaService::enviarIndividual directamente cuando el curso está cerrado', function () {
    $curso = slCrearCurso($this);
    $comp = $curso->componentes()->firstOrFail();

    $curso->cerrarPorFirmaExterna($this->adminUser);

    expect(fn () => app(MensajeriaService::class)->enviarIndividual(
        $comp->id_componente,
        $this->adminUser->id_usuario,
        $this->estUser->id_usuario,
        'Mensaje bloqueado'
    ))->toThrow(CursoCerradoException::class);
});
