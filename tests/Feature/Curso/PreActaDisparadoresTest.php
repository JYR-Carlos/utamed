<?php

use App\Enums\DB\TipoActividad;
use App\Events\Curso\AsistenciaCursoModificada;
use App\Events\Curso\EstructuraEvaluativaModificada;
use App\Events\Curso\NotaCursoModificada;
use App\Events\Curso\NotasMinimasRellenadas;
use App\Models\Administrativo\AsignacionPlan;
use App\Models\Administrativo\Asignatura;
use App\Models\Administrativo\Carrera;
use App\Models\Administrativo\Departamento;
use App\Models\Administrativo\Facultad;
use App\Models\Administrativo\Plan;
use App\Models\Agenda\Actividad;
use App\Models\Agenda\ActividadAsignadaGrupo;
use App\Models\Agenda\IntegranteGrupo;
use App\Models\Agenda\Rubrica;
use App\Models\Curso\Clase;
use App\Models\Curso\Componente;
use App\Models\Curso\Curso;
use App\Models\Curso\InscripcionComponente;
use App\Models\Curso\InscripcionCurso;
use App\Models\Curso\Programa;
use App\Models\Curso\TipoComponente;
use App\Models\Curso\Unidad;
use App\Models\Usuario\Docente;
use App\Models\Usuario\Estudiante;
use App\Models\Usuario\Permiso;
use App\Models\Usuario\Usuario;
use App\Models\Usuario\UsuarioPermisoEspecial;
use App\Services\Authorization\GlobalContextService;
use App\Services\Authorization\PermissionCache;
use App\Services\CursoService;
use App\Services\IntranetService;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Event;

uses(DatabaseTransactions::class);

function dispUsuario(string $rut, string $username): Usuario
{
    $usuario = Usuario::firstOrCreate(
        ['rut' => $rut],
        [
            'username'    => $username,
            'passhash'    => bcrypt('password'),
            'nombre1'     => 'Disp',
            'apellido1'   => $username,
            'esta_activo' => true,
        ]
    );
    $usuario->forceFill(['fecha_cambio_passhash' => now()])->save();

    return $usuario;
}

function dispCrearCurso($test, string $nombre = 'Curso Disparadores'): Curso
{
    return app(CursoService::class)->create([
        'id_asignatura'                => $test->asignatura->id_asignatura,
        'id_plan'                      => $test->plan->id_plan,
        'agno_real'                    => 2026,
        'semestre_real'                => 1,
        'fecha_inicio'                 => '2026-03-02',
        'id_docente_sugerido'          => $test->docente->id_docente,
        'id_tipo_componente_principal' => $test->tipoCatedra->id_tipo_componente,
        'tipos_componente_ids'         => [$test->tipoTaller->id_tipo_componente],
        'nombre'                       => $nombre,
    ]);
}

beforeEach(function () {
    $intranetMock = Mockery::mock(IntranetService::class);
    $intranetMock->shouldReceive('resolverComponentesDesdeParametros')->andReturn(collect());
    app()->instance(IntranetService::class, $intranetMock);

    $facultad = Facultad::firstOrCreate(['nombre' => 'DISP Test Facultad'], ['id_contexto' => 1]);
    $departamento = Departamento::firstOrCreate(
        ['nombre' => 'DISP Test Departamento'],
        ['id_facultad' => $facultad->id_facultad, 'id_contexto' => 1]
    );
    $this->carrera = Carrera::firstOrCreate(
        ['nombre' => 'DISP Test Carrera'],
        ['id_departamento' => $departamento->id_departamento, 'id_contexto' => 1]
    );
    $this->plan = Plan::firstOrCreate(
        ['id_carrera' => $this->carrera->id_carrera, 'agno_plan' => 2026, 'version_plan' => 1],
        ['id_contexto' => 1]
    );
    $this->asignatura = Asignatura::firstOrCreate(
        ['cod_asignatura' => 'DSP-601'],
        [
            'nombre'            => 'Asignatura Disparadores Test',
            'creditos_sct'      => 4,
            'horas_catedra'     => 3,
            'horas_taller'      => 2,
            'horas_laboratorio' => 0,
            'horas_dirigidas'   => 0,
            'horas_autonomas'   => 0,
            'id_contexto'       => 1,
        ]
    );
    AsignacionPlan::firstOrCreate([
        'id_plan'       => $this->plan->id_plan,
        'id_asignatura' => $this->asignatura->id_asignatura,
    ], ['tipo_ramo' => 1, 'agno_planificado' => 1, 'semestre_planificado' => 1]);

    $this->tipoCatedra = TipoComponente::firstOrCreate(['tipo' => 'Cátedra']);
    $this->tipoTaller = TipoComponente::firstOrCreate(['tipo' => 'Taller']);
    $this->tipoLab = TipoComponente::firstOrCreate(['tipo' => 'Laboratorio']);

    $this->adminUser = dispUsuario('88880001-1', 'disp_superadmin');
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
        ['grado' => 'Dr.', 'titulo' => 'Admin', 'cargo' => 'Admin']
    );

    $this->docUser = dispUsuario('88880002-2', 'disp_docente');
    $this->docente = Docente::firstOrCreate(
        ['id_usuario' => $this->docUser->id_usuario],
        ['grado' => 'Mg.', 'titulo' => 'Prof.', 'cargo' => 'Titular']
    );

    $this->estudiantes = collect([1, 2, 3])->map(function (int $i) {
        $u = dispUsuario("8888100{$i}-{$i}", "disp_est_{$i}");

        return Estudiante::firstOrCreate(
            ['id_usuario' => $u->id_usuario],
            ['id_carrera' => $this->carrera->id_carrera, 'agno_ingreso' => 2025]
        );
    });
});

test('9: DocenteActivityController notas dispara NotaCursoModificada solo en SUMATIVA/EXAMEN y cuando cambia la nota', function () {
    Event::fake([NotaCursoModificada::class]);

    $curso = dispCrearCurso($this);
    $componente = $curso->componentes()->firstOrFail();
    $unidad = Unidad::create(['id_curso' => $curso->id_curso, 'nombre' => 'U1', 'numero_unidad' => 1]);
    $est = $this->estudiantes[0];

    InscripcionCurso::create([
        'id_curso'           => $curso->id_curso,
        'id_estudiante'      => $est->id_estudiante,
        'estado_inscripcion' => 'INSCRITO',
    ]);

    $sumativa = Actividad::create([
        'nombre'          => 'Sumativa 1',
        'tipo_actividad'  => TipoActividad::SUMATIVA,
        'tipo_entrega'    => 'online',
        'es_grupal'       => false,
        'max_integrantes' => 1,
        'ponderacion'     => 50,
        'exigencia'       => 60,
        'es_plantilla'    => false,
        'id_componente'   => $componente->id_componente,
        'id_unidad'       => $unidad->id_unidad,
        'id_contexto'     => $curso->id_contexto,
        'fecha_limite'    => now()->addDays(5),
        'visible'         => true,
    ]);
    $grupoSum = ActividadAsignadaGrupo::create(['id_actividad' => $sumativa->id_actividad]);
    $integranteSum = IntegranteGrupo::create([
        'id_actividad_asignada_grupo' => $grupoSum->id_actividad_asignada_grupo,
        'id_estudiante'               => $est->id_estudiante,
    ]);
    $rubrica = Rubrica::create([
        'id_actividad'   => $sumativa->id_actividad,
        'rubrica'        => ['criterios' => []],
        'estado_rubrica' => 'POSTULADA',
        'id_contexto'    => $curso->id_contexto,
    ]);

    $formativa = Actividad::create([
        'nombre'          => 'Formativa 1',
        'tipo_actividad'  => TipoActividad::FORMATIVA,
        'tipo_entrega'    => 'online',
        'es_grupal'       => false,
        'max_integrantes' => 1,
        'ponderacion'     => 0,
        'exigencia'       => 60,
        'es_plantilla'    => false,
        'id_componente'   => $componente->id_componente,
        'id_unidad'       => $unidad->id_unidad,
        'id_contexto'     => $curso->id_contexto,
        'fecha_limite'    => now()->addDays(5),
        'visible'         => true,
    ]);
    $grupoForm = ActividadAsignadaGrupo::create(['id_actividad' => $formativa->id_actividad]);
    IntegranteGrupo::create([
        'id_actividad_asignada_grupo' => $grupoForm->id_actividad_asignada_grupo,
        'id_estudiante'               => $est->id_estudiante,
    ]);

    // 1. storeEvaluacion en FORMATIVA -> NO dispara
    $this->actingAs($this->adminUser)
        ->post(route('docente.cursos.actividades.grupos.evaluacion', [$curso->id_curso, $formativa->id_actividad, $grupoForm->id_actividad_asignada_grupo]), [
            'evaluacion_obtenida' => 'Bueno',
            'mensaje'             => 'Eval formativa',
        ]);
    Event::assertNotDispatched(NotaCursoModificada::class);

    // 2. storeEvaluacion en SUMATIVA -> SÍ dispara (1 evento)
    $this->actingAs($this->adminUser)
        ->post(route('docente.cursos.actividades.grupos.evaluacion', [$curso->id_curso, $sumativa->id_actividad, $grupoSum->id_actividad_asignada_grupo]), [
            'id_rubrica'        => $rubrica->id_rubrica,
            'puntaje_obtenido'  => 80,
            'resultado_rubrica' => ['criterio_1' => 80],
            'nota'              => 5.5,
            'mensaje'           => 'Eval sumativa',
        ]);
    Event::assertDispatchedTimes(NotaCursoModificada::class, 1);

    // 3. updateIntegrante con cambio de décimas efectivo -> SÍ dispara (total 2)
    $this->actingAs($this->adminUser)
        ->put(route('docente.cursos.actividades.integrantes.update', [$curso->id_curso, $sumativa->id_actividad, $grupoSum->id_actividad_asignada_grupo, $integranteSum->getKey()]), [
            'diferencia_decimas' => 0.3,
        ]);
    Event::assertDispatchedTimes(NotaCursoModificada::class, 2);

    // 4. updateIntegrante con mismo valor de décimas -> NO dispara (sigue en 2)
    $this->actingAs($this->adminUser)
        ->put(route('docente.cursos.actividades.integrantes.update', [$curso->id_curso, $sumativa->id_actividad, $grupoSum->id_actividad_asignada_grupo, $integranteSum->getKey()]), [
            'diferencia_decimas' => 0.3,
        ]);
    Event::assertDispatchedTimes(NotaCursoModificada::class, 2);

    // 5. recalcularNotasIndividuales tras cambio directo en nota grupal -> SÍ dispara (total 3)
    $grupoSum->update(['nota' => 6.0]);
    $this->actingAs($this->adminUser)
        ->post(route('docente.cursos.actividades.grupos.recalcular', [$curso->id_curso, $sumativa->id_actividad, $grupoSum->id_actividad_asignada_grupo]));
    Event::assertDispatchedTimes(NotaCursoModificada::class, 3);
});

test('10: DocenteActivityController CRUD, visibilidad y grupos evaluados filtran correctamente', function () {
    Event::fake([EstructuraEvaluativaModificada::class, NotaCursoModificada::class]);

    $curso = dispCrearCurso($this);
    $componente = $curso->componentes()->firstOrFail();
    $unidad = Unidad::create(['id_curso' => $curso->id_curso, 'nombre' => 'U1', 'numero_unidad' => 1]);
    $est = $this->estudiantes[0];

    InscripcionCurso::create([
        'id_curso'           => $curso->id_curso,
        'id_estudiante'      => $est->id_estudiante,
        'estado_inscripcion' => 'INSCRITO',
    ]);

    // store sumativa oculta -> NO dispara
    $this->actingAs($this->adminUser)
        ->post(route('docente.cursos.actividades.store', $curso->id_curso), [
            'nombre'          => 'Sumativa Oculta',
            'tipo_actividad'  => 'SUMATIVA',
            'tipo_entrega'    => 'online',
            'es_grupal'       => false,
            'max_integrantes' => 1,
            'ponderacion'     => 25,
            'exigencia'       => 60,
            'id_componente'   => $componente->id_componente,
            'id_unidad'       => $unidad->id_unidad,
            'fecha_limite'    => now()->addDays(5)->toDateString(),
            'visible'         => false,
        ]);
    Event::assertNotDispatched(EstructuraEvaluativaModificada::class);

    $act = Actividad::where('nombre', 'Sumativa Oculta')->firstOrFail();

    // toggleVisibilidad -> SÍ dispara ('ACTIVIDAD_VISIBLE')
    $this->actingAs($this->adminUser)
        ->patch(route('docente.cursos.actividades.visibilidad.toggle', [$curso->id_curso, $act->id_actividad]));
    Event::assertDispatchedTimes(EstructuraEvaluativaModificada::class, 1);

    // update cosmético (solo nombre) -> NO dispara
    $this->actingAs($this->adminUser)
        ->put(route('docente.cursos.actividades.update', [$curso->id_curso, $act->id_actividad]), [
            'nombre'          => 'Sumativa Renombrada',
            'tipo_actividad'  => 'SUMATIVA',
            'tipo_entrega'    => 'online',
            'es_grupal'       => false,
            'max_integrantes' => 1,
            'ponderacion'     => 25,
            'exigencia'       => 60,
            'id_componente'   => $componente->id_componente,
            'id_unidad'       => $unidad->id_unidad,
            'fecha_limite'    => now()->addDays(5)->toDateString(),
            'visible'         => true,
        ]);
    Event::assertDispatchedTimes(EstructuraEvaluativaModificada::class, 1);

    // update ponderación -> SÍ dispara (total 2)
    $this->actingAs($this->adminUser)
        ->put(route('docente.cursos.actividades.update', [$curso->id_curso, $act->id_actividad]), [
            'nombre'          => 'Sumativa Renombrada',
            'tipo_actividad'  => 'SUMATIVA',
            'tipo_entrega'    => 'online',
            'es_grupal'       => false,
            'max_integrantes' => 1,
            'ponderacion'     => 40,
            'exigencia'       => 60,
            'id_componente'   => $componente->id_componente,
            'id_unidad'       => $unidad->id_unidad,
            'fecha_limite'    => now()->addDays(5)->toDateString(),
            'visible'         => true,
        ]);
    Event::assertDispatchedTimes(EstructuraEvaluativaModificada::class, 2);

    // quitarEstudianteDeGrupo / agregarEstudianteAGrupo en actividad grupal con nota -> dispara NotaCursoModificada
    $actGrupal = Actividad::create([
        'nombre'          => 'Sumativa Grupal',
        'tipo_actividad'  => TipoActividad::SUMATIVA,
        'tipo_entrega'    => 'online',
        'es_grupal'       => true,
        'max_integrantes' => 3,
        'ponderacion'     => 25,
        'exigencia'       => 60,
        'es_plantilla'    => false,
        'id_componente'   => $componente->id_componente,
        'id_unidad'       => $unidad->id_unidad,
        'id_contexto'     => $curso->id_contexto,
        'fecha_limite'    => now()->addDays(5),
        'visible'         => true,
    ]);
    $grupo = ActividadAsignadaGrupo::create(['id_actividad' => $actGrupal->id_actividad, 'nota' => 5.0]);
    $this->actingAs($this->adminUser)
        ->post(route('docente.cursos.actividades.grupos.estudiante.add', [$curso->id_curso, $actGrupal->id_actividad, $grupo->id_actividad_asignada_grupo]), [
            'id_estudiante' => $est->id_estudiante,
        ]);
    Event::assertDispatchedTimes(NotaCursoModificada::class, 1);

    $this->actingAs($this->adminUser)
        ->delete(route('docente.cursos.actividades.grupos.estudiante.remove', [$curso->id_curso, $actGrupal->id_actividad, $grupo->id_actividad_asignada_grupo, $est->id_estudiante]));
    Event::assertDispatchedTimes(NotaCursoModificada::class, 2);

    // destroy sumativa visible -> SÍ dispara EstructuraEvaluativaModificada (total 3)
    $this->actingAs($this->adminUser)
        ->delete(route('docente.cursos.actividades.destroy', [$curso->id_curso, $act->id_actividad]));
    Event::assertDispatchedTimes(EstructuraEvaluativaModificada::class, 3);
});

test('11: Curso::rellenarNotasFaltantesConMinima emite NotasMinimasRellenadas solo si totalRellenadas > 0', function () {
    Event::fake([NotasMinimasRellenadas::class]);

    $curso = dispCrearCurso($this);
    $componente = $curso->componentes()->firstOrFail();
    $unidad = Unidad::create(['id_curso' => $curso->id_curso, 'nombre' => 'U1', 'numero_unidad' => 1]);
    $est = $this->estudiantes[0];

    InscripcionCurso::create([
        'id_curso'           => $curso->id_curso,
        'id_estudiante'      => $est->id_estudiante,
        'estado_inscripcion' => 'INSCRITO',
    ]);

    $sumativa = Actividad::create([
        'nombre'          => 'Sumativa Relleno',
        'tipo_actividad'  => TipoActividad::SUMATIVA,
        'tipo_entrega'    => 'online',
        'es_grupal'       => false,
        'max_integrantes' => 1,
        'ponderacion'     => 100,
        'exigencia'       => 60,
        'es_plantilla'    => false,
        'id_componente'   => $componente->id_componente,
        'id_unidad'       => $unidad->id_unidad,
        'id_contexto'     => $curso->id_contexto,
        'fecha_limite'    => now()->addDays(5),
        'visible'         => true,
    ]);
    $grupo = ActividadAsignadaGrupo::create(['id_actividad' => $sumativa->id_actividad, 'nota' => null]);
    IntegranteGrupo::create([
        'id_actividad_asignada_grupo' => $grupo->id_actividad_asignada_grupo,
        'id_estudiante'               => $est->id_estudiante,
        'nota_individual'             => null,
    ]);

    $res1 = $curso->rellenarNotasFaltantesConMinima($this->adminUser);
    expect($res1['total_rellenadas'])->toBe(1);
    Event::assertDispatchedTimes(NotasMinimasRellenadas::class, 1);

    // 2da ejecución inmediata => 0 rellenadas => 0 eventos adicionales
    $res2 = $curso->rellenarNotasFaltantesConMinima($this->adminUser);
    expect($res2['total_rellenadas'])->toBe(0);
    Event::assertDispatchedTimes(NotasMinimasRellenadas::class, 1);
});

test('12: AsistenciaController store, update y destroy despachan AsistenciaCursoModificada', function () {
    Event::fake([AsistenciaCursoModificada::class]);

    $curso = dispCrearCurso($this);
    $componente = $curso->componentes()->firstOrFail();
    $est = $this->estudiantes[0];

    $ic = InscripcionComponente::create([
        'id_componente' => $componente->id_componente,
        'id_estudiante' => $est->id_estudiante,
        'estado'        => 'INSCRITO',
    ]);

    // store
    $this->actingAs($this->adminUser)
        ->post(route('docente.cursos.componentes.asistencia.store', [$curso->id_curso, $componente->id_componente]), [
            'dia'         => '2026-03-10',
            'hora_inicio' => '08:30',
            'hora_fin'    => '10:00',
            'asistencias' => [
                ['id_inscripcion_componente' => $ic->id_inscripcion_componente, 'esta_presente' => true],
            ],
        ]);
    Event::assertDispatchedTimes(AsistenciaCursoModificada::class, 1);

    $clase = Clase::where('id_componente', $componente->id_componente)->firstOrFail();

    // update
    $this->actingAs($this->adminUser)
        ->put(route('docente.cursos.componentes.asistencia.update', [$curso->id_curso, $componente->id_componente, $clase->id_clase]), [
            'dia'         => '2026-03-10',
            'hora_inicio' => '08:30',
            'hora_fin'    => '10:00',
            'asistencias' => [
                ['id_inscripcion_componente' => $ic->id_inscripcion_componente, 'esta_presente' => false],
            ],
        ]);
    Event::assertDispatchedTimes(AsistenciaCursoModificada::class, 2);

    // destroy
    $this->actingAs($this->adminUser)
        ->delete(route('docente.cursos.componentes.asistencia.destroy', [$curso->id_curso, $componente->id_componente, $clase->id_clase]));
    Event::assertDispatchedTimes(AsistenciaCursoModificada::class, 3);
});

test('13: Admin\\ComponenteController filtra toggleGeneraActa, update (tipo vs docente) y destroy', function () {
    Event::fake([EstructuraEvaluativaModificada::class]);

    $curso = dispCrearCurso($this);
    $catedra = $curso->componentes()->where('id_tipo_componente', $this->tipoCatedra->id_tipo_componente)->firstOrFail();
    $taller = $curso->componentes()->where('id_tipo_componente', $this->tipoTaller->id_tipo_componente)->firstOrFail();

    // toggleGeneraActa cambiando a true -> SÍ dispara (1)
    $this->actingAs($this->adminUser)
        ->putJson("/admin/cursos/{$curso->id_curso}/componentes/{$taller->id_componente}/genera-acta", [
            'genera_acta' => true,
        ])->assertOk();
    Event::assertDispatchedTimes(EstructuraEvaluativaModificada::class, 1);

    // toggleGeneraActa con mismo valor -> NO dispara (sigue en 1)
    $this->actingAs($this->adminUser)
        ->putJson("/admin/cursos/{$curso->id_curso}/componentes/{$taller->id_componente}/genera-acta", [
            'genera_acta' => true,
        ])->assertOk();
    Event::assertDispatchedTimes(EstructuraEvaluativaModificada::class, 1);

    // update solo cambiando id_docente -> NO dispara (sigue en 1)
    $this->actingAs($this->adminUser)
        ->putJson("/admin/cursos/{$curso->id_curso}/componentes/{$catedra->id_componente}", [
            'id_tipo_componente' => $catedra->id_tipo_componente,
            'id_docente'         => $this->docente->id_docente,
        ])->assertOk();
    Event::assertDispatchedTimes(EstructuraEvaluativaModificada::class, 1);

    // update cambiando id_tipo_componente -> SÍ dispara (total 2)
    $this->actingAs($this->adminUser)
        ->putJson("/admin/cursos/{$curso->id_curso}/componentes/{$taller->id_componente}", [
            'id_tipo_componente' => $this->tipoLab->id_tipo_componente,
        ])->assertOk();
    Event::assertDispatchedTimes(EstructuraEvaluativaModificada::class, 2);

    // destroy componente secundario (genera_acta = false) -> SÍ dispara (total 3)
    $taller->update(['genera_acta' => false]);
    $this->actingAs($this->adminUser)
        ->deleteJson("/admin/cursos/{$curso->id_curso}/componentes/{$taller->id_componente}")
        ->assertOk();
    Event::assertDispatchedTimes(EstructuraEvaluativaModificada::class, 3);
});

test('14: Admin\\InscripcionCursoController emite 1 evento por operación y filtra sin cambios', function () {
    Event::fake([EstructuraEvaluativaModificada::class]);

    $curso = dispCrearCurso($this);

    // storeBulk con 2 alumnos -> 1 único evento
    $this->actingAs($this->adminUser)
        ->postJson('/admin/inscripciones_cursos/bulk', [
            'id_curso'       => $curso->id_curso,
            'id_estudiantes' => [$this->estudiantes[0]->id_estudiante, $this->estudiantes[1]->id_estudiante],
        ])->assertOk();
    Event::assertDispatchedTimes(EstructuraEvaluativaModificada::class, 1);

    $inscripcion = InscripcionCurso::where('id_curso', $curso->id_curso)->firstOrFail();

    // updateEstado con mismo estado -> 0 eventos nuevos (sigue en 1)
    $this->actingAs($this->adminUser)
        ->patchJson("/admin/inscripciones_cursos/{$inscripcion->id_inscripcion_curso}/estado", [
            'estado_inscripcion' => $inscripcion->estado_inscripcion,
        ])->assertOk();
    Event::assertDispatchedTimes(EstructuraEvaluativaModificada::class, 1);

    // updateEstado con cambio a RETIRADO -> +1 evento (total 2)
    $this->actingAs($this->adminUser)
        ->patchJson("/admin/inscripciones_cursos/{$inscripcion->id_inscripcion_curso}/estado", [
            'estado_inscripcion' => 'RETIRADO',
        ])->assertOk();
    Event::assertDispatchedTimes(EstructuraEvaluativaModificada::class, 2);

    // destroy directo sobre el controlador (la ruta resource usa {inscripciones_curso})
    $this->actingAs($this->adminUser);
    app(\App\Http\Controllers\Admin\InscripcionCursoController::class)->destroy($inscripcion);
    Event::assertDispatchedTimes(EstructuraEvaluativaModificada::class, 3);
});

test('15: Admin\\ProgramaController Sección IX dispara y sección II / CopiaActividadesController no disparan', function () {
    Event::fake([EstructuraEvaluativaModificada::class]);

    $curso = dispCrearCurso($this);
    $programa = Programa::create([
        'id_curso'         => $curso->id_curso,
        'version_programa' => 1,
        'es_actual'        => true,
        'estado'           => 'COMPLETO',
        'creado_por'       => $this->adminUser->id_usuario,
        'data_syllabus'    => [
            'tipo_syllabus' => 'COMPLETO',
            'secciones'     => [
                'II' => ['contenido' => ['presentacion' => 'Texto inicial']],
                'IX' => ['contenido' => ['tabla_componentes' => [['componente' => 'Cátedra', 'porcentaje' => 100]]]],
            ],
        ],
    ]);

    $this->actingAs($this->adminUser);
    $programaController = app(\App\Http\Controllers\Admin\ProgramaController::class);

    // updateSeccion('II') -> NO dispara
    $reqII = \Illuminate\Http\Request::create("/admin/programas/{$programa->id_programa}/secciones/II", 'PUT', [
        'contenido' => ['texto' => 'Texto editado'],
    ]);
    $reqII->setUserResolver(fn () => $this->adminUser);
    $resII = $programaController->updateSeccion($reqII, $programa, 'II');
    expect($resII->getStatusCode())->toBe(200);
    Event::assertNotDispatched(EstructuraEvaluativaModificada::class);

    // updateSeccion('IX') con pesos nuevos -> SÍ dispara (1)
    $reqIX = \Illuminate\Http\Request::create("/admin/programas/{$programa->id_programa}/secciones/IX", 'PUT', [
        'contenido' => [
            'tabla_componentes' => [
                ['componente' => 'Cátedra', 'porcentaje' => 70],
                ['componente' => 'Taller', 'porcentaje' => 30],
            ],
            'ponderacion_optativa' => ['aplica' => false],
        ],
    ]);
    $reqIX->setUserResolver(fn () => $this->adminUser);
    $resIX = $programaController->updateSeccion($reqIX, $programa->fresh(), 'IX');
    expect($resIX->getStatusCode())->toBe(200);
    Event::assertDispatchedTimes(EstructuraEvaluativaModificada::class, 1);

    // Copia de actividades entre cursos (siempre visible = false) -> NO dispara
    $cursoOrigen = dispCrearCurso($this, 'Curso Origen Copia');
    $compOrigen = $cursoOrigen->componentes()->firstOrFail();
    $uOrigen = Unidad::create(['id_curso' => $cursoOrigen->id_curso, 'nombre' => 'UO', 'numero_unidad' => 1]);
    $actOrigen = Actividad::create([
        'nombre'          => 'Sumativa Origen',
        'tipo_actividad'  => TipoActividad::SUMATIVA,
        'tipo_entrega'    => 'online',
        'es_grupal'       => false,
        'max_integrantes' => 1,
        'ponderacion'     => 50,
        'exigencia'       => 60,
        'es_plantilla'    => false,
        'id_componente'   => $compOrigen->id_componente,
        'id_unidad'       => $uOrigen->id_unidad,
        'id_contexto'     => $cursoOrigen->id_contexto,
        'fecha_limite'    => now()->addDays(5),
        'visible'         => true,
    ]);

    app(\App\Services\Agenda\CopiaActividadesService::class)->copiar(
        collect([$actOrigen]),
        collect([$curso]),
        false,
        false
    );
    Event::assertDispatchedTimes(EstructuraEvaluativaModificada::class, 1);
});
