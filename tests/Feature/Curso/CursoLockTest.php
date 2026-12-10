<?php

use App\Enums\Curso\EstadoActa;
use App\Enums\Curso\EstadoCurso;
use App\Enums\DB\TipoActividad;
use App\Enums\DB\TipoMensajeCurso;
use App\Exceptions\CursoCerradoException;
use App\Models\Administrativo\AsignacionPlan;
use App\Models\Administrativo\Asignatura;
use App\Models\Administrativo\Carrera;
use App\Models\Administrativo\Departamento;
use App\Models\Administrativo\Facultad;
use App\Models\Administrativo\Plan;
use App\Models\Agenda\Actividad;
use App\Models\Agenda\IntegranteGrupo;
use App\Models\Curso\ActaEventoLog;
use App\Models\Curso\Curso;
use App\Models\Curso\InscripcionCurso;
use App\Models\Curso\Mensaje;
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
use App\Services\Agenda\CopiaActividadesService;
use App\Services\Agenda\GrupoIndividualService;
use App\Services\Authorization\GlobalContextService;
use App\Services\Authorization\PermissionCache;
use App\Services\Curso\ExamenActividadService;
use App\Services\CursoService;
use App\Services\IntranetService;
use App\Services\ProgramaService;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;

uses(DatabaseTransactions::class);

function lockUsuario(string $rut, string $username): Usuario
{
    $usuario = Usuario::firstOrCreate(
        ['rut' => $rut],
        [
            'username'    => $username,
            'passhash'    => bcrypt('password'),
            'nombre1'     => 'Lock',
            'apellido1'   => $username,
            'esta_activo' => true,
        ]
    );
    $usuario->forceFill(['fecha_cambio_passhash' => now()])->save();

    return $usuario;
}

function lockCrearCurso($test): Curso
{
    return app(CursoService::class)->create([
        'id_asignatura'                => $test->asignatura->id_asignatura,
        'id_plan'                      => $test->plan->id_plan,
        'agno_real'                    => 2026,
        'semestre_real'                => 1,
        'fecha_inicio'                 => '2026-03-02',
        'id_docente_sugerido'          => $test->docente->id_docente,
        'id_tipo_componente_principal' => $test->tipoCatedra->id_tipo_componente,
        'tipos_componente_ids'         => [],
    ]);
}

beforeEach(function () {
    $intranetMock = Mockery::mock(IntranetService::class);
    $intranetMock->shouldReceive('resolverComponentesDesdeParametros')->andReturn(collect());
    app()->instance(IntranetService::class, $intranetMock);

    $facultad = Facultad::firstOrCreate(['nombre' => 'LOCK Test Facultad'], ['id_contexto' => 1]);
    $departamento = Departamento::firstOrCreate(
        ['nombre' => 'LOCK Test Departamento'],
        ['id_facultad' => $facultad->id_facultad, 'id_contexto' => 1]
    );
    $this->carrera = Carrera::firstOrCreate(
        ['nombre' => 'LOCK Test Carrera'],
        ['id_departamento' => $departamento->id_departamento, 'id_contexto' => 1]
    );
    $this->plan = Plan::firstOrCreate(
        ['id_carrera' => $this->carrera->id_carrera, 'agno_plan' => 2026, 'version_plan' => 1],
        ['id_contexto' => 1]
    );
    $this->asignatura = Asignatura::firstOrCreate(
        ['cod_asignatura' => 'LCK-301'],
        [
            'nombre'            => 'Asignatura Lock Test',
            'creditos_sct'      => 4,
            'horas_catedra'     => 3,
            'horas_taller'      => 0,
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

    $this->adminUser = lockUsuario('19222001-1', 'lock_admin');
    $permisoWildcard = Permiso::firstOrCreate(
        ['slug' => Permissions::GLOBAL_WILDCARD->value],
        ['nombre' => 'SuperAdmin Wildcard', 'descripcion' => 'Acceso total del sistema']
    );
    UsuarioPermisoEspecial::updateOrCreate(
        [
            'id_usuario'  => $this->adminUser->id_usuario,
            'id_permiso'  => $permisoWildcard->id_permiso,
            'id_contexto' => app(GlobalContextService::class)->getContextId(),
        ],
        [
            'esta_permitido'           => true,
            'puede_delegar'            => true,
            'esta_activo'              => true,
            'fue_borrado'              => false,
            'fecha_inicio_planificada' => now()->subMinute(),
            'fecha_fin_planificada'    => now()->addYears(100),
            'fecha_fin_real'           => null,
            'creado_por'               => $this->adminUser->id_usuario,
        ]
    );
    app(PermissionCache::class)->olvidarUsuario((int) $this->adminUser->id_usuario);
    Docente::firstOrCreate(
        ['id_usuario' => $this->adminUser->id_usuario],
        ['grado' => 'Doctor', 'titulo' => 'Admin', 'cargo' => 'Admin']
    );

    $this->docenteUser = lockUsuario('18222002-2', 'lock_docente');
    $this->docente = Docente::firstOrCreate(
        ['id_usuario' => $this->docenteUser->id_usuario],
        ['grado' => 'Magister', 'titulo' => 'Profesor', 'cargo' => 'Titular']
    );

    $this->estUser = lockUsuario('21222003-3', 'lock_est');
    $this->estudiante = Estudiante::firstOrCreate(
        ['id_usuario' => $this->estUser->id_usuario],
        ['id_carrera' => $this->carrera->id_carrera, 'agno_ingreso' => 2025]
    );
    $rolEst = Rol::firstOrCreate(['nombre' => 'Estudiante'], ['creado_por' => $this->adminUser->id_usuario]);
    UsuarioRolAsignacion::firstOrCreate(
        ['id_usuario' => $this->estUser->id_usuario, 'id_rol' => $rolEst->id_rol, 'id_contexto' => 1],
        [
            'asignado_por'             => $this->adminUser->id_usuario,
            'fecha_inicio_planificada' => now()->subMinute(),
            'fecha_fin_planificada'    => now()->addYears(100),
            'esta_activo'              => true,
            'fue_eliminado'            => false,
            'creado_por'               => $this->adminUser->id_usuario,
        ]
    );
});

it('cierra el curso de forma idempotente y bloquea asegurarAbierto y rellenarNotasFaltantesConMinima', function () {
    $curso = lockCrearCurso($this);

    expect($curso->estaCerrado())->toBeFalse();

    $cerroPrimera = $curso->cerrarPorFirmaExterna($this->adminUser, 'Firma detectada en Oracle');
    $cerroSegunda = $curso->cerrarPorFirmaExterna($this->adminUser, 'Reintento');

    $curso->refresh();

    expect($cerroPrimera)->toBeTrue()
        ->and($cerroSegunda)->toBeFalse()
        ->and($curso->estaCerrado())->toBeTrue()
        ->and($curso->estadoInternoEnum())->toBe(EstadoCurso::CERRADO)
        ->and($curso->estadoActaEnum())->toBe(EstadoActa::FIRMADO_INTRANET)
        ->and($curso->fecha_cierre)->not->toBeNull()
        ->and($curso->cerrado_por)->toBe($this->adminUser->id_usuario)
        ->and(ActaEventoLog::where('id_curso', $curso->id_curso)->where('tipo_evento', 'ACTA_FIRMADA_INTRANET')->count())->toBe(1);

    expect(fn () => $curso->asegurarAbierto())->toThrow(CursoCerradoException::class);
    expect(fn () => $curso->rellenarNotasFaltantesConMinima($this->adminUser))->toThrow(CursoCerradoException::class);
});

it('bloquea escrituras de docente, admin y estudiante sobre un curso cerrado (423 JSON/HTTP y flash en Inertia)', function () {
    $curso = lockCrearCurso($this);
    $comp = $curso->componentes()->firstOrFail();
    $unidad = Unidad::create([
        'id_curso'   => $curso->id_curso,
        'num_unidad' => 1,
        'nombre'     => 'Unidad 1',
    ]);
    $inscripcion = InscripcionCurso::create([
        'id_curso'           => $curso->id_curso,
        'id_estudiante'      => $this->estudiante->id_estudiante,
        'cod_inscripcion_uta' => 'LOCK-INS-1',
        'num_intento'        => 1,
        'fecha_inscripcion'  => now()->toDateString(),
        'estado_inscripcion' => 'INSCRITO',
    ]);

    $examen = app(ExamenActividadService::class)->obtenerExamenDeCurso($curso);
    $grupo = app(GrupoIndividualService::class)->asegurarGrupo($examen, $this->estudiante->id_estudiante);

    // Cerrar el curso por firma externa
    $curso->cerrarPorFirmaExterna($this->adminUser);

    // 1. Docente: evaluar actividad -> 423 HTTP, 423 JSON y flash error en Inertia
    $urlEval = route('docente.cursos.actividades.grupos.evaluacion', [
        'curso'     => $curso->id_curso,
        'actividad' => $examen->id_actividad,
        'grupo'     => $grupo->id_actividad_asignada_grupo,
    ]);

    $this->actingAs($this->adminUser)
        ->post($urlEval, ['nota' => 5.5])
        ->assertStatus(423);

    $this->actingAs($this->adminUser)
        ->postJson($urlEval, ['nota' => 5.5])
        ->assertStatus(423)
        ->assertJson([
            'code'     => 'CURSO_CERRADO',
            'id_curso' => $curso->id_curso,
        ]);

    $this->actingAs($this->adminUser)
        ->post($urlEval, ['nota' => 5.5], ['X-Inertia' => 'true'])
        ->assertRedirect()
        ->assertSessionHas('error');

    // 2. Docente: crear actividad y registrar asistencia -> 423
    $this->actingAs($this->adminUser)
        ->post(route('docente.cursos.actividades.store', ['curso' => $curso->id_curso]), [
            'nombre' => 'Actividad tardía',
        ])
        ->assertStatus(423);

    $this->actingAs($this->adminUser)
        ->post(route('docente.cursos.componentes.asistencia.store', [
            'curso'      => $curso->id_curso,
            'componente' => $comp->id_componente,
        ]), [])
        ->assertStatus(423);

    // 3. Admin: editar curso, agregar componente, cambiar estado inscripción y crear inscripción por body id_curso -> 423
    $this->actingAs($this->adminUser)
        ->put(route('admin.cursos.update', ['curso' => $curso->id_curso]), ['nombre' => 'Editado'])
        ->assertStatus(423);

    $this->actingAs($this->adminUser)
        ->post(route('admin.cursos.componentes.store', ['curso' => $curso->id_curso]), [])
        ->assertStatus(423);

    $this->actingAs($this->adminUser)
        ->patch(route('admin.inscripciones_cursos.estado', ['inscripcionCurso' => $inscripcion->id_inscripcion_curso]), [
            'estado_inscripcion' => 'RETIRADO',
        ])
        ->assertStatus(423);

    $this->actingAs($this->adminUser)
        ->post(route('admin.inscripciones_cursos.store'), [
            'id_curso'      => $curso->id_curso,
            'id_estudiante' => $this->estudiante->id_estudiante,
        ])
        ->assertStatus(423);

    // 4. Estudiante: escribir en agenda de un grupo del curso cerrado -> 423
    $this->actingAs($this->estUser)
        ->post(route('estudiante.actividades.agenda.store', [
            'actividadAsignadaGrupo' => $grupo->id_actividad_asignada_grupo,
        ]), [
            'mensaje' => 'Intento tardío',
        ])
        ->assertStatus(423);
});

it('permite lecturas y rutas exentas (copiar curso cerrado y marcar agenda leída) en un curso cerrado', function () {
    $curso = lockCrearCurso($this);
    InscripcionCurso::create([
        'id_curso'           => $curso->id_curso,
        'id_estudiante'      => $this->estudiante->id_estudiante,
        'cod_inscripcion_uta' => 'LOCK-INS-2',
        'num_intento'        => 1,
        'fecha_inscripcion'  => now()->toDateString(),
        'estado_inscripcion' => 'INSCRITO',
    ]);
    $examen = app(ExamenActividadService::class)->obtenerExamenDeCurso($curso);
    $grupo = app(GrupoIndividualService::class)->asegurarGrupo($examen, $this->estudiante->id_estudiante);

    $curso->cerrarPorFirmaExterna($this->adminUser);

    // GET de lectura sigue operativo
    $this->actingAs($this->adminUser)
        ->getJson(route('docente.cursos.actividades.json', ['curso' => $curso->id_curso]))
        ->assertOk();

    // Copiar un curso histórico cerrado a un curso nuevo NO se bloquea con 423
    $respCopia = $this->actingAs($this->adminUser)
        ->post(route('admin.cursos.copiar', ['curso' => $curso->id_curso]), [
            'agno_real'     => 2027,
            'semestre_real' => 1,
            'fecha_inicio'  => '2027-03-01',
        ]);
    expect($respCopia->getStatusCode())->not->toBe(423);

    // Marcar agenda leída por estudiante NO se bloquea con 423
    $respLeida = $this->actingAs($this->estUser)
        ->post(route('estudiante.actividades.agenda.marcarLeida', [
            'actividadAsignadaGrupo' => $grupo->id_actividad_asignada_grupo,
        ]));
    expect($respLeida->getStatusCode())->not->toBe(423);
});

it('bloquea destinos cerrados en réplica de syllabus y copia de actividades, manteniendo permitido usar un curso cerrado como origen', function () {
    $cursoAbierto = lockCrearCurso($this);
    $cursoCerrado = lockCrearCurso($this);
    $cursoDestinoAbierto = lockCrearCurso($this);

    $compAbierto = $cursoAbierto->componentes()->firstOrFail();
    $compCerrado = $cursoCerrado->componentes()->firstOrFail();

    $unidadAbierto = Unidad::create(['id_curso' => $cursoAbierto->id_curso, 'num_unidad' => 1, 'nombre' => 'Unidad 1']);
    $unidadCerrado = Unidad::create(['id_curso' => $cursoCerrado->id_curso, 'num_unidad' => 1, 'nombre' => 'Unidad 1']);
    Unidad::create(['id_curso' => $cursoDestinoAbierto->id_curso, 'num_unidad' => 1, 'nombre' => 'Unidad 1']);

    $actAbierto = Actividad::create([
        'nombre'         => 'Control 1 Abierto',
        'fecha_limite'   => now()->addDays(5),
        'visible'        => true,
        'ponderacion'    => 30,
        'exigencia'      => 60,
        'tipo_actividad' => TipoActividad::SUMATIVA->value,
        'tipo_entrega'   => 'online',
        'es_grupal'      => false,
        'es_plantilla'   => false,
        'id_componente'  => $compAbierto->id_componente,
        'id_unidad'      => $unidadAbierto->id_unidad,
    ]);

    $actCerrado = Actividad::create([
        'nombre'         => 'Control Histórico Cerrado',
        'fecha_limite'   => now()->addDays(5),
        'visible'        => true,
        'ponderacion'    => 30,
        'exigencia'      => 60,
        'tipo_actividad' => TipoActividad::SUMATIVA->value,
        'tipo_entrega'   => 'online',
        'es_grupal'      => false,
        'es_plantilla'   => false,
        'id_componente'  => $compCerrado->id_componente,
        'id_unidad'      => $unidadCerrado->id_unidad,
    ]);

    ProgramaService::generateProgramaWithSyllabus($cursoAbierto, $this->adminUser);
    ProgramaService::generateProgramaWithSyllabus($cursoCerrado, $this->adminUser);

    // Cerrar el curso hermano
    $cursoCerrado->cerrarPorFirmaExterna($this->adminUser);

    // 1. El curso cerrado no aparece en destinos elegibles de réplica ni copia
    $destinosReplicacion = $this->actingAs($this->adminUser)
        ->getJson(route('admin.cursos.syllabus.destinos-replicacion', ['curso' => $cursoAbierto->id_curso]))
        ->assertOk()
        ->json('destinos');
    expect(collect($destinosReplicacion)->pluck('id_curso')->all())
        ->not->toContain($cursoCerrado->id_curso)
        ->toContain($cursoDestinoAbierto->id_curso);

    $opcionesCopia = $this->actingAs($this->adminUser)
        ->getJson(route('docente.cursos.actividades.copiar.opciones', ['curso' => $cursoAbierto->id_curso]))
        ->assertOk()
        ->json('destinos');
    expect(collect($opcionesCopia)->pluck('id_curso')->all())
        ->not->toContain($cursoCerrado->id_curso)
        ->toContain($cursoDestinoAbierto->id_curso);

    // 2. POST directo apuntando al curso cerrado como destino -> 423 y sin mutaciones
    $programasAntes = Programa::where('id_curso', $cursoCerrado->id_curso)->count();
    $this->actingAs($this->adminUser)
        ->postJson(route('admin.cursos.syllabus.replicar', ['curso' => $cursoAbierto->id_curso]), [
            'destinos'        => [$cursoCerrado->id_curso],
            'con_actividades' => true,
        ])
        ->assertStatus(423);
    expect(Programa::where('id_curso', $cursoCerrado->id_curso)->count())->toBe($programasAntes);

    $actividadesAntes = Actividad::whereHas('componente', fn ($q) => $q->where('id_curso', $cursoCerrado->id_curso))->count();
    $this->actingAs($this->adminUser)
        ->postJson(route('docente.cursos.actividades.copiar', ['curso' => $cursoAbierto->id_curso]), [
            'actividades' => [$actAbierto->id_actividad],
            'destinos'    => [$cursoCerrado->id_curso],
        ])
        ->assertStatus(423);
    expect(Actividad::whereHas('componente', fn ($q) => $q->where('id_curso', $cursoCerrado->id_curso))->count())->toBe($actividadesAntes);

    // 3. Usar el curso cerrado como ORIGEN hacia un destino ABIERTO sigue permitido
    $this->actingAs($this->adminUser)
        ->postJson(route('admin.cursos.syllabus.replicar', ['curso' => $cursoCerrado->id_curso]), [
            'destinos'        => [$cursoDestinoAbierto->id_curso],
            'con_actividades' => false,
        ])
        ->assertOk()
        ->assertJson(['success' => true]);
    expect(Programa::where('id_curso', $cursoDestinoAbierto->id_curso)->where('es_actual', true)->exists())->toBeTrue();

    $this->actingAs($this->adminUser)
        ->post(route('docente.cursos.actividades.copiar', ['curso' => $cursoCerrado->id_curso]), [
            'actividades'      => [$actCerrado->id_actividad],
            'destinos'         => [$cursoDestinoAbierto->id_curso],
            'copiar_rubrica'   => false,
            'copiar_enunciado' => false,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();
    expect(
        Actividad::whereHas('componente', fn ($q) => $q->where('id_curso', $cursoDestinoAbierto->id_curso))
            ->where('nombre', 'Control Histórico Cerrado')
            ->exists()
    )->toBeTrue();
});

it('bloquea mutaciones directas en capa de dominio/modelos sobre cursos cerrados incluso para SuperAdmin', function () {
    $curso = lockCrearCurso($this);
    $cursoAbierto = lockCrearCurso($this);
    $comp = $curso->componentes()->firstOrFail();
    $unidad = Unidad::create(['id_curso' => $curso->id_curso, 'num_unidad' => 1, 'nombre' => 'Unidad 1']);
    InscripcionCurso::create([
        'id_curso'            => $curso->id_curso,
        'id_estudiante'       => $this->estudiante->id_estudiante,
        'cod_inscripcion_uta' => 'LOCK-INS-DOM',
        'num_intento'         => 1,
        'fecha_inscripcion'   => now()->toDateString(),
        'estado_inscripcion'  => 'INSCRITO',
    ]);

    $examen = app(ExamenActividadService::class)->obtenerExamenDeCurso($curso);
    $grupo = app(GrupoIndividualService::class)->asegurarGrupo($examen, $this->estudiante->id_estudiante);
    $integrante = IntegranteGrupo::where('id_actividad_asignada_grupo', $grupo->id_actividad_asignada_grupo)->firstOrFail();
    $programa = ProgramaService::generateProgramaWithSyllabus($cursoAbierto, $this->adminUser);

    $curso->cerrarPorFirmaExterna($this->adminUser);

    $this->actingAs($this->adminUser);

    expect(fn () => $curso->update(['nombre' => 'Alterado']))->toThrow(CursoCerradoException::class);
    expect(fn () => $curso->delete())->toThrow(CursoCerradoException::class);

    expect(fn () => Actividad::create([
        'nombre'         => 'Actividad Ilegal',
        'fecha_limite'   => now()->addDays(2),
        'visible'        => false,
        'ponderacion'    => 10,
        'exigencia'      => 60,
        'tipo_actividad' => TipoActividad::SUMATIVA->value,
        'tipo_entrega'   => 'online',
        'es_grupal'      => false,
        'es_plantilla'   => false,
        'id_componente'  => $comp->id_componente,
        'id_unidad'      => $unidad->id_unidad,
    ]))->toThrow(CursoCerradoException::class);

    expect(fn () => $integrante->update(['nota_individual' => 6.0]))->toThrow(CursoCerradoException::class);

    expect(fn () => Mensaje::create([
        'id_componente'    => $comp->id_componente,
        'id_usuario_emisor' => $this->adminUser->id_usuario,
        'tipo_mensaje'     => TipoMensajeCurso::MENSAJE_PARA_TODO_EL_CURSO,
        'mensaje'          => 'Aviso fuera de tiempo',
        'fecha_envio'      => now(),
    ]))->toThrow(CursoCerradoException::class);

    expect(fn () => app(CursoService::class)->copiarSyllabus($cursoAbierto, $curso, $this->adminUser, $programa))
        ->toThrow(CursoCerradoException::class);

    $actAbierta = Actividad::create([
        'nombre'         => 'Act Abierta',
        'fecha_limite'   => now()->addDays(2),
        'visible'        => false,
        'ponderacion'    => 10,
        'exigencia'      => 60,
        'tipo_actividad' => TipoActividad::SUMATIVA->value,
        'tipo_entrega'   => 'online',
        'es_grupal'      => false,
        'es_plantilla'   => false,
        'id_componente'  => $cursoAbierto->componentes()->firstOrFail()->id_componente,
        'id_unidad'      => Unidad::create(['id_curso' => $cursoAbierto->id_curso, 'num_unidad' => 1, 'nombre' => 'U1'])->id_unidad,
    ]);

    expect(fn () => app(CopiaActividadesService::class)->copiar(collect([$actAbierta]), collect([$curso]), false, false))
        ->toThrow(CursoCerradoException::class);
});

it('niega en Policies (incluyendo SuperAdmin) mutaciones sobre cursos cerrados y mantiene lecturas', function () {
    $curso = lockCrearCurso($this);
    $programa = ProgramaService::generateProgramaWithSyllabus($curso, $this->adminUser);
    $inscripcion = InscripcionCurso::create([
        'id_curso'            => $curso->id_curso,
        'id_estudiante'       => $this->estudiante->id_estudiante,
        'cod_inscripcion_uta' => 'LOCK-INS-POL',
        'num_intento'         => 1,
        'fecha_inscripcion'   => now()->toDateString(),
        'estado_inscripcion'  => 'INSCRITO',
    ]);

    expect($this->adminUser->can('update', $curso))->toBeTrue()
        ->and($this->adminUser->can('manageTeam', $curso))->toBeTrue()
        ->and($this->adminUser->can('viewTeam', $curso))->toBeTrue()
        ->and($this->adminUser->can('update', $programa))->toBeTrue();

    $curso->cerrarPorFirmaExterna($this->adminUser);
    $curso->refresh();

    expect($this->adminUser->can('update', $curso))->toBeFalse()
        ->and($this->adminUser->can('delete', $curso))->toBeFalse()
        ->and($this->adminUser->can('editarBibliografia', $curso))->toBeFalse()
        ->and($this->adminUser->can('manageTeam', $curso))->toBeFalse()
        ->and($this->adminUser->can('create', [Programa::class, $curso]))->toBeFalse()
        ->and($this->adminUser->can('update', $programa))->toBeFalse()
        ->and($this->adminUser->can('approve', $programa))->toBeFalse()
        ->and($this->adminUser->can('update', $inscripcion))->toBeFalse()
        ->and($this->adminUser->can('createForCurso', [InscripcionCurso::class, $curso->id_curso]))->toBeFalse()
        ->and($this->adminUser->can('view', $curso))->toBeTrue()
        ->and($this->adminUser->can('view', $programa))->toBeTrue()
        ->and($this->adminUser->can('viewTeam', $curso))->toBeTrue();
});
