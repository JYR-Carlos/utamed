<?php

use App\Enums\DB\TipoActividad;
use App\Models\Administrativo\AsignacionPlan;
use App\Models\Administrativo\Asignatura;
use App\Models\Administrativo\Carrera;
use App\Models\Administrativo\Departamento;
use App\Models\Administrativo\Facultad;
use App\Models\Administrativo\Plan;
use App\Models\Agenda\Actividad;
use App\Models\Agenda\ActividadAsignadaGrupo;
use App\Models\Agenda\IntegranteGrupo;
use App\Models\Curso\Componente;
use App\Models\Curso\Curso;
use App\Models\Curso\InscripcionCurso;
use App\Models\Curso\TipoComponente;
use App\Models\Curso\Unidad;
use App\Models\Usuario\Docente;
use App\Models\Usuario\Estudiante;
use App\Models\Usuario\Permiso;
use App\Models\Usuario\Usuario;
use App\Models\Usuario\UsuarioPermisoEspecial;
use App\Services\Authorization\GlobalContextService;
use App\Services\Authorization\PermissionCache;
use App\Services\Curso\ExamenActividadService;
use App\Services\CursoService;
use App\Services\IntranetService;
use App\Services\Student\RendimientoCursoEstudiante;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(DatabaseTransactions::class);

function examUsuario(string $rut, string $username): Usuario
{
    $usuario = Usuario::firstOrCreate(
        ['rut' => $rut],
        [
            'username'    => $username,
            'passhash'    => bcrypt('password'),
            'nombre1'     => 'Exam',
            'apellido1'   => $username,
            'esta_activo' => true,
        ]
    );
    $usuario->forceFill(['fecha_cambio_passhash' => now()])->save();

    return $usuario;
}

beforeEach(function () {
    // Evitar llamadas reales a Oracle durante CursoService::create / copiar
    $intranetMock = Mockery::mock(IntranetService::class);
    $intranetMock->shouldReceive('resolverComponentesDesdeParametros')->andReturn(collect());
    app()->instance(IntranetService::class, $intranetMock);

    $facultad = Facultad::firstOrCreate(['nombre' => 'EXAM Test Facultad'], ['id_contexto' => 1]);
    $departamento = Departamento::firstOrCreate(
        ['nombre' => 'EXAM Test Departamento'],
        ['id_facultad' => $facultad->id_facultad, 'id_contexto' => 1]
    );
    $carrera = Carrera::firstOrCreate(
        ['nombre' => 'EXAM Test Carrera'],
        ['id_departamento' => $departamento->id_departamento, 'id_contexto' => 1]
    );
    $this->plan = Plan::firstOrCreate(
        ['id_carrera' => $carrera->id_carrera, 'agno_plan' => 2026, 'version_plan' => 1],
        ['id_contexto' => 1]
    );
    $this->asignatura = Asignatura::firstOrCreate(
        ['cod_asignatura' => 'EXM-101'],
        [
            'nombre' => 'Asignatura Examen Test',
            'creditos_sct' => 4,
            'horas_catedra' => 3,
            'horas_taller' => 2,
            'horas_laboratorio' => 0,
            'horas_dirigidas' => 0,
            'horas_autonomas' => 0,
        ]
    );
    $this->asignacionPlan = AsignacionPlan::firstOrCreate(
        ['id_plan' => $this->plan->id_plan, 'id_asignatura' => $this->asignatura->id_asignatura],
        ['tipo_ramo' => 1, 'agno_planificado' => 1, 'semestre_planificado' => 1]
    );

    $this->tipoCatedra = TipoComponente::firstOrCreate(['tipo' => 'Cátedra']);
    $this->tipoTaller = TipoComponente::firstOrCreate(['tipo' => 'Taller']);

    $this->adminUser = examUsuario('19000111-1', 'exam_admin');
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

    $this->docenteUser = examUsuario('18000222-2', 'exam_docente');
    $this->docente = Docente::firstOrCreate(
        ['id_usuario' => $this->docenteUser->id_usuario],
        ['grado' => 'Magister', 'titulo' => 'Profesor', 'cargo' => 'Titular']
    );
    // SuperAdmin también con ficha Docente para pasar middleware is_docente en rutas /docente/*
    Docente::firstOrCreate(
        ['id_usuario' => $this->adminUser->id_usuario],
        ['grado' => 'Doctor', 'titulo' => 'Admin', 'cargo' => 'Titular']
    );

    $this->estUser1 = examUsuario('21000333-3', 'exam_est_1');
    $this->est1 = Estudiante::firstOrCreate(
        ['id_usuario' => $this->estUser1->id_usuario],
        ['id_carrera' => $carrera->id_carrera, 'agno_ingreso' => 2025]
    );

    $this->estUser2 = examUsuario('21000444-4', 'exam_est_2');
    $this->est2 = Estudiante::firstOrCreate(
        ['id_usuario' => $this->estUser2->id_usuario],
        ['id_carrera' => $carrera->id_carrera, 'agno_ingreso' => 2025]
    );
});

function crearCursoConServicio($test): Curso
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
    ]);
}

it('crea automáticamente 1 actividad EXAMEN oculta, individual, sin unidad y sin grupos al crear un curso', function () {
    $curso = crearCursoConServicio($this);

    $examenes = Actividad::whereHas('componente', fn ($q) => $q->where('id_curso', $curso->id_curso))
        ->where('tipo_actividad', TipoActividad::EXAMEN->value)
        ->get();

    expect($examenes)->toHaveCount(1);

    $examen = $examenes->first();
    $compPrincipal = $curso->componentes()->where('genera_acta', true)->firstOrFail();

    expect($examen->id_componente)->toBe($compPrincipal->id_componente)
        ->and($examen->nombre)->toBe('Examen')
        ->and($examen->visible)->toBeFalse()
        ->and($examen->es_grupal)->toBeFalse()
        ->and((int) $examen->ponderacion)->toBe(0)
        ->and($examen->id_unidad)->toBeNull()
        ->and($examen->fecha_limite)->toBeNull()
        ->and($examen->esExamen())->toBeTrue()
        ->and($examen->esEvaluacionNumerica())->toBeTrue()
        ->and($examen->actividadAsignadaGrupos()->count())->toBe(0);
});

it('al copiar un curso genera un EXAMEN limpio y oculto en el nuevo curso', function () {
    $cursoOrigen = crearCursoConServicio($this);
    $examenOrigen = app(ExamenActividadService::class)->obtenerExamenDeCurso($cursoOrigen);
    $examenOrigen->update(['nombre' => 'Examen Especial Origen', 'visible' => true, 'fecha_limite' => '2026-07-10']);

    $cursoCopia = app(CursoService::class)->copiar($cursoOrigen, [
        'fecha_inicio'  => '2026-08-03',
        'agno_real'     => 2026,
        'semestre_real' => 2,
        'copiar_fechas' => false,
    ], $this->adminUser);

    $examenesCopia = Actividad::whereHas('componente', fn ($q) => $q->where('id_curso', $cursoCopia->id_curso))
        ->where('tipo_actividad', TipoActividad::EXAMEN->value)
        ->get();

    expect($examenesCopia)->toHaveCount(1)
        ->and($examenesCopia->first()->visible)->toBeFalse()
        ->and($examenesCopia->first()->fecha_limite)->toBeNull()
        ->and($examenesCopia->first()->actividadAsignadaGrupos()->count())->toBe(0);
});

it('mantiene 0 grupos mientras EXAMEN está oculto, asigna a todos al hacerlo visible y auto-asigna nuevos inscritos', function () {
    $curso = crearCursoConServicio($this);
    $examen = app(ExamenActividadService::class)->obtenerExamenDeCurso($curso);

    // Alumno 1 inscrito antes de hacer visible el examen -> no debe crear grupo todavía (Opción 2)
    InscripcionCurso::create([
        'id_curso'           => $curso->id_curso,
        'id_estudiante'      => $this->est1->id_estudiante,
        'estado_inscripcion' => 'INSCRITO',
        'fecha_inscripcion'  => now()->toDateString(),
    ]);

    expect($examen->actividadAsignadaGrupos()->count())->toBe(0);

    // Hacer visible el examen -> asigna grupo individual al alumno 1
    $this->actingAs($this->adminUser)
        ->patch(route('docente.cursos.actividades.visibilidad.toggle', [$curso, $examen]))
        ->assertSessionHasNoErrors();

    $examen->refresh();
    expect($examen->visible)->toBeTrue()
        ->and(IntegranteGrupo::whereHas('actividadAsignadaGrupo', fn ($q) => $q->where('id_actividad', $examen->id_actividad))
            ->where('id_estudiante', $this->est1->id_estudiante)
            ->exists())->toBeTrue();

    // Alumno 2 entra después -> se asigna automáticamente al EXAMEN visible
    InscripcionCurso::create([
        'id_curso'           => $curso->id_curso,
        'id_estudiante'      => $this->est2->id_estudiante,
        'estado_inscripcion' => 'INSCRITO',
        'fecha_inscripcion'  => now()->toDateString(),
    ]);

    expect(IntegranteGrupo::whereHas('actividadAsignadaGrupo', fn ($q) => $q->where('id_actividad', $examen->id_actividad))
        ->where('id_estudiante', $this->est2->id_estudiante)
        ->exists())->toBeTrue();

    // No se puede volver a ocultar una actividad que ya tiene grupos
    $this->actingAs($this->adminUser)
        ->patch(route('docente.cursos.actividades.visibilidad.toggle', [$curso, $examen]))
        ->assertSessionHasErrors('visible');

    expect($examen->fresh()->visible)->toBeTrue();
});

it('protege al EXAMEN contra eliminación y cambios estructurales pero permite editar nombre, fecha y exigencia', function () {
    $curso = crearCursoConServicio($this);
    $examen = app(ExamenActividadService::class)->obtenerExamenDeCurso($curso);

    // Inborrable
    $this->actingAs($this->adminUser)
        ->delete(route('docente.cursos.actividades.destroy', [$curso, $examen]))
        ->assertSessionHasErrors('error');
    expect(Actividad::find($examen->id_actividad))->not->toBeNull();

    // Editable nombre, fecha y exigencia
    $this->actingAs($this->adminUser)
        ->put(route('docente.cursos.actividades.update', [$curso, $examen]), [
            'nombre'       => 'Examen Final Integrador',
            'fecha_limite' => '2026-07-15',
            'exigencia'    => 65,
            'visible'      => false,
        ])
        ->assertSessionHasNoErrors();

    $examen->refresh();
    expect($examen->nombre)->toBe('Examen Final Integrador')
        ->and($examen->fecha_limite?->format('Y-m-d'))->toBe('2026-07-15')
        ->and((int) $examen->exigencia)->toBe(65);

    // Bloquea cambio a grupal o ponderación != 0
    $this->actingAs($this->adminUser)
        ->put(route('docente.cursos.actividades.update', [$curso, $examen]), [
            'nombre'      => 'Examen Final Integrador',
            'exigencia'   => 65,
            'es_grupal'   => true,
            'ponderacion' => 0,
        ])
        ->assertSessionHasErrors('es_grupal');

    $this->actingAs($this->adminUser)
        ->put(route('docente.cursos.actividades.update', [$curso, $examen]), [
            'nombre'      => 'Examen Final Integrador',
            'exigencia'   => 65,
            'ponderacion' => 20,
        ])
        ->assertSessionHasErrors('ponderacion');
});

it('bloquea crear grupos en actividades grupales ocultas', function () {
    $curso = crearCursoConServicio($this);
    $comp = $curso->componentes()->firstOrFail();
    $unidad = Unidad::create(['id_curso' => $curso->id_curso, 'num_unidad' => 1, 'nombre' => 'Unidad 1']);

    InscripcionCurso::create([
        'id_curso'           => $curso->id_curso,
        'id_estudiante'      => $this->est1->id_estudiante,
        'estado_inscripcion' => 'INSCRITO',
        'fecha_inscripcion'  => now()->toDateString(),
    ]);

    $grupalOculta = Actividad::create([
        'nombre'          => 'Proyecto Oculto',
        'fecha_limite'    => '2026-05-10',
        'visible'         => false,
        'ponderacion'     => 30,
        'exigencia'       => 60,
        'tipo_actividad'  => TipoActividad::SUMATIVA->value,
        'tipo_entrega'    => 'online',
        'es_grupal'       => true,
        'max_integrantes' => 3,
        'es_plantilla'    => false,
        'id_componente'   => $comp->id_componente,
        'id_unidad'       => $unidad->id_unidad,
    ]);

    $this->actingAs($this->adminUser)
        ->post(route('docente.cursos.actividades.grupos.create', [$curso, $grupalOculta]), [
            'nombre_grupo' => 'Grupo 1',
            'estudiantes'  => [$this->est1->id_estudiante],
        ])
        ->assertSessionHasErrors('error');

    expect($grupalOculta->actividadAsignadaGrupos()->count())->toBe(0);
});

it('permite evaluar EXAMEN con nota numérica sin rúbrica y no contamina el promedio parcial', function () {
    $curso = crearCursoConServicio($this);
    $comp = $curso->componentes()->where('genera_acta', true)->firstOrFail();
    $unidad = Unidad::create(['id_curso' => $curso->id_curso, 'num_unidad' => 1, 'nombre' => 'Unidad 1']);

    InscripcionCurso::create([
        'id_curso'           => $curso->id_curso,
        'id_estudiante'      => $this->est1->id_estudiante,
        'estado_inscripcion' => 'INSCRITO',
        'fecha_inscripcion'  => now()->toDateString(),
    ]);

    // Sumativa visible con nota 6.0
    $sumativa = Actividad::create([
        'nombre'          => 'Certamen 1',
        'fecha_limite'    => '2026-04-15',
        'visible'         => true,
        'ponderacion'     => 100,
        'exigencia'       => 60,
        'tipo_actividad'  => TipoActividad::SUMATIVA->value,
        'tipo_entrega'    => 'presencial',
        'es_grupal'       => false,
        'max_integrantes' => 1,
        'es_plantilla'    => false,
        'id_componente'   => $comp->id_componente,
        'id_unidad'       => $unidad->id_unidad,
    ]);
    $grupoSum = ActividadAsignadaGrupo::create([
        'id_actividad' => $sumativa->id_actividad,
        'estado_actividad_asignada' => 'ACTIVA',
        'nota' => 6.0,
    ]);
    IntegranteGrupo::create([
        'id_actividad_asignada_grupo' => $grupoSum->id_actividad_asignada_grupo,
        'id_estudiante' => $this->est1->id_estudiante,
        'nota_individual' => 6.0,
    ]);

    // Hacer visible el examen y evaluarlo con 2.0 sin rúbrica
    $examen = app(ExamenActividadService::class)->obtenerExamenDeCurso($curso);
    $this->actingAs($this->adminUser)
        ->patch(route('docente.cursos.actividades.visibilidad.toggle', [$curso, $examen]))
        ->assertSessionHasNoErrors();

    $grupoExamen = ActividadAsignadaGrupo::where('id_actividad', $examen->id_actividad)->firstOrFail();

    $this->actingAs($this->adminUser)
        ->post(route('docente.cursos.actividades.grupos.evaluacion', [$curso, $examen, $grupoExamen->id_actividad_asignada_grupo]), [
            'nota'    => 2.0,
            'mensaje' => 'Nota examen final',
        ])
        ->assertSessionHasNoErrors();

    $integranteExamen = IntegranteGrupo::where('id_actividad_asignada_grupo', $grupoExamen->id_actividad_asignada_grupo)
        ->where('id_estudiante', $this->est1->id_estudiante)
        ->firstOrFail();

    expect((float) $grupoExamen->fresh()->nota)->toBe(2.0)
        ->and((float) $integranteExamen->nota_individual)->toBe(2.0);

    // El promedio parcial del componente en RendimientoCursoEstudiante sigue siendo 6.0 (ignora EXAMEN)
    $rendimiento = app(RendimientoCursoEstudiante::class)->calcular($curso, $this->est1);
    $compResumen = collect($rendimiento['componentes'])->firstWhere('id_componente', $comp->id_componente);
    expect((float) $compResumen['mi_promedio'])->toBe(6.0);
});

it('backfill-examenes crea el EXAMEN de forma idempotente en cursos existentes sin examen', function () {
    $curso = crearCursoConServicio($this);
    // Eliminar directo en BD para simular curso preexistente sin examen
    DB::table('agenda.actividad')
        ->whereIn('id_componente', $curso->componentes()->pluck('id_componente'))
        ->where('tipo_actividad', TipoActividad::EXAMEN->value)
        ->delete();

    expect(app(ExamenActividadService::class)->obtenerExamenDeCurso($curso))->toBeNull();

    Artisan::call('actas:backfill-examenes', ['--curso' => $curso->id_curso]);
    $primero = app(ExamenActividadService::class)->obtenerExamenDeCurso($curso);
    expect($primero)->not->toBeNull();

    // Segunda ejecución no duplica
    Artisan::call('actas:backfill-examenes', ['--curso' => $curso->id_curso]);
    $total = Actividad::whereHas('componente', fn ($q) => $q->where('id_curso', $curso->id_curso))
        ->where('tipo_actividad', TipoActividad::EXAMEN->value)
        ->count();
    expect($total)->toBe(1);
});

it('permite subir enunciado al EXAMEN sin unidad asociada usando el segmento examen', function () {
    Storage::fake(config('files.storage.disk', 'local_archives'));

    $curso = crearCursoConServicio($this);
    $examen = app(ExamenActividadService::class)->obtenerExamenDeCurso($curso);

    expect($examen)->not->toBeNull()
        ->and($examen->id_unidad)->toBeNull();

    $archivo = UploadedFile::fake()->image('pauta-examen.png', 120, 120);

    $this->actingAs($this->adminUser)
        ->post(route('docente.cursos.actividades.enunciado.store', [$curso, $examen]), [
            'archivo' => $archivo,
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    $examen->refresh();
    $examen->load('archivo');

    expect($examen->uuid_archivo_enunciado)->not->toBeNull()
        ->and($examen->archivo)->not->toBeNull()
        ->and($examen->archivo->ruta_fisica)->toContain('/examen/');
});
