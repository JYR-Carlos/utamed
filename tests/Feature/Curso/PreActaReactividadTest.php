<?php

use App\Enums\Curso\EstadoActa;
use App\Enums\Curso\EstadoCurso;
use App\Enums\Curso\SituacionActa;
use App\Enums\DB\TipoActividad;
use App\Events\Curso\ActaFirmaExternaDetectada;
use App\Events\Curso\AsistenciaCursoModificada;
use App\Events\Curso\EstructuraEvaluativaModificada;
use App\Events\Curso\NotaCursoModificada;
use App\Events\Curso\NotasMinimasRellenadas;
use App\Events\Curso\PreActaRecalculada;
use App\Jobs\Curso\RecalcularPreActaCursoJob;
use App\Listeners\Curso\RecalcularPreActaCursoListener;
use App\Models\Administrativo\AsignacionPlan;
use App\Models\Administrativo\Asignatura;
use App\Models\Administrativo\Carrera;
use App\Models\Administrativo\Departamento;
use App\Models\Administrativo\Facultad;
use App\Models\Administrativo\Plan;
use App\Models\Agenda\Actividad;
use App\Models\Agenda\ActividadAsignadaGrupo;
use App\Models\Agenda\IntegranteGrupo;
use App\Models\Curso\Acta;
use App\Models\Curso\Componente;
use App\Models\Curso\Curso;
use App\Models\Curso\InscripcionCurso;
use App\Models\Curso\TipoComponente;
use App\Models\Curso\Unidad;
use App\Models\Usuario\Docente;
use App\Models\Usuario\Estudiante;
use App\Models\Usuario\Usuario;
use App\Services\Curso\CalculoActaCursoService;
use App\Services\CursoService;
use App\Services\IntranetService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

uses(DatabaseTransactions::class);

function reactUsuario(string $rut, string $username): Usuario
{
    $usuario = Usuario::firstOrCreate(
        ['rut' => $rut],
        [
            'username'    => $username,
            'passhash'    => bcrypt('password'),
            'nombre1'     => 'React',
            'apellido1'   => $username,
            'esta_activo' => true,
        ]
    );
    $usuario->forceFill(['fecha_cambio_passhash' => now()])->save();

    return $usuario;
}

function reactCrearCurso($test, string $nombre): Curso
{
    return app(CursoService::class)->create([
        'id_asignatura'                => $test->asignatura->id_asignatura,
        'id_plan'                      => $test->plan->id_plan,
        'agno_real'                    => 2026,
        'semestre_real'                => 1,
        'fecha_inicio'                 => '2026-03-02',
        'id_docente_sugerido'          => $test->docente->id_docente,
        'id_tipo_componente_principal' => $test->tipoCatedra->id_tipo_componente,
        'nombre'                       => $nombre,
    ]);
}

beforeEach(function () {
    Cache::flush();

    $intranetMock = Mockery::mock(IntranetService::class);
    $intranetMock->shouldReceive('resolverComponentesDesdeParametros')->andReturn(collect());
    app()->instance(IntranetService::class, $intranetMock);

    $facultad = Facultad::firstOrCreate(['nombre' => 'REACT Test Facultad'], ['id_contexto' => 1]);
    $departamento = Departamento::firstOrCreate(
        ['nombre' => 'REACT Test Departamento'],
        ['id_facultad' => $facultad->id_facultad, 'id_contexto' => 1]
    );
    $this->carrera = Carrera::firstOrCreate(
        ['nombre' => 'REACT Test Carrera'],
        ['id_departamento' => $departamento->id_departamento, 'id_contexto' => 1]
    );
    $this->plan = Plan::firstOrCreate(
        ['id_carrera' => $this->carrera->id_carrera, 'agno_plan' => 2026, 'version_plan' => 1],
        ['id_contexto' => 1]
    );
    $this->asignatura = Asignatura::firstOrCreate(
        ['cod_asignatura' => 'RCT-501'],
        [
            'nombre'            => 'Asignatura Reactividad Test',
            'creditos_sct'      => 4,
            'horas_catedra'     => 3,
            'horas_taller'      => 0,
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

    $docUser = reactUsuario('77777777-1', 'react_docente');
    $this->docente = Docente::firstOrCreate(
        ['id_usuario' => $docUser->id_usuario],
        ['grado' => 'Mg.', 'titulo' => 'Ing.', 'cargo' => 'Profesor']
    );
    $this->actor = $docUser;
});

test('1: auto-discovery registra exactamente 1 listener por evento disparador y 0 para eventos de salida/externos', function () {
    foreach ([
        NotaCursoModificada::class,
        NotasMinimasRellenadas::class,
        AsistenciaCursoModificada::class,
        EstructuraEvaluativaModificada::class,
    ] as $eventClass) {
        $listeners = Event::getListeners($eventClass);
        expect($listeners)->toHaveCount(1);
    }

    expect(Event::getListeners(PreActaRecalculada::class))->toHaveCount(0);
    expect(Event::getListeners(ActaFirmaExternaDetectada::class))->toHaveCount(0);

    $listener = new RecalcularPreActaCursoListener();
    expect($listener)->toBeInstanceOf(\Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit::class);
});

test('2: afterCommit con ROLLBACK no encola job ni deja lock huérfano en cache', function () {
    Queue::fake();

    $curso = reactCrearCurso($this, 'Curso Rollback');

    try {
        DB::transaction(function () use ($curso) {
            NotaCursoModificada::dispatch($curso->id_curso, 1, 10, $this->actor->id_usuario);
            throw new RuntimeException('Rollback forzado');
        });
    } catch (RuntimeException) {
        // Esperado
    }

    Queue::assertNothingPushed();

    // Un evento posterior en transacción exitosa sí debe encolarse (sin lock colgado)
    DB::transaction(function () use ($curso) {
        NotaCursoModificada::dispatch($curso->id_curso, 1, 10, $this->actor->id_usuario);
    });

    Queue::assertPushed(RecalcularPreActaCursoJob::class, 1);
});

test('3: afterCommit en transacciones anidadas solo encola al confirmar la transacción raíz', function () {
    Queue::fake();

    $curso = reactCrearCurso($this, 'Curso Anidado');

    // Caso A: commit interno + rollback externo => 0 jobs
    try {
        DB::transaction(function () use ($curso) {
            DB::transaction(function () use ($curso) {
                AsistenciaCursoModificada::dispatch($curso->id_curso, 5, $this->actor->id_usuario);
            });
            Queue::assertNothingPushed();
            throw new RuntimeException('Rollback externo');
        });
    } catch (RuntimeException) {
        // Esperado
    }

    Queue::assertNothingPushed();

    // Caso B: commit interno + commit externo => 1 job al finalizar la externa
    DB::transaction(function () use ($curso) {
        DB::transaction(function () use ($curso) {
            AsistenciaCursoModificada::dispatch($curso->id_curso, 5, $this->actor->id_usuario);
        });
        Queue::assertNothingPushed();
    });

    Queue::assertPushed(RecalcularPreActaCursoJob::class, 1);
});

test('4: coalescing de ráfagas colapsa múltiples eventos heterogéneos del mismo curso en 1 único job', function () {
    Queue::fake();

    $curso = reactCrearCurso($this, 'Curso Ráfaga');

    for ($i = 1; $i <= 10; $i++) {
        NotaCursoModificada::dispatch($curso->id_curso, $i, 100 + $i, $this->actor->id_usuario);
    }
    AsistenciaCursoModificada::dispatch($curso->id_curso, 1, $this->actor->id_usuario);
    AsistenciaCursoModificada::dispatch($curso->id_curso, 2, $this->actor->id_usuario);
    EstructuraEvaluativaModificada::dispatch($curso->id_curso, 'ACTIVIDAD_CREADA', $this->actor->id_usuario);

    Queue::assertPushed(RecalcularPreActaCursoJob::class, 1);
});

test('5: independencia de locks entre cursos distintos permite encolar ambos en paralelo', function () {
    Queue::fake();

    $cursoA = reactCrearCurso($this, 'Curso A');
    $cursoB = reactCrearCurso($this, 'Curso B');

    NotaCursoModificada::dispatch($cursoA->id_curso, 1, 10, $this->actor->id_usuario);
    NotaCursoModificada::dispatch($cursoB->id_curso, 2, 20, $this->actor->id_usuario);

    Queue::assertPushed(RecalcularPreActaCursoJob::class, 2);

    $jobA = new RecalcularPreActaCursoJob($cursoA->id_curso);
    $jobB = new RecalcularPreActaCursoJob($cursoB->id_curso);
    expect($jobA->uniqueId())->toBe("preacta-curso-{$cursoA->id_curso}");
    expect($jobB->uniqueId())->toBe("preacta-curso-{$cursoB->id_curso}");
});

test('6: semántica UntilProcessing sobre cola database real colapsa ráfagas y habilita 2da corrida durante handle()', function () {
    $curso = reactCrearCurso($this, 'Curso Queue Database');

    $originalDefault = config('queue.default');
    config(['queue.default' => 'database']);
    DB::table('jobs')->delete();
    Cache::flush();

    try {
        for ($i = 0; $i < 5; $i++) {
            NotaCursoModificada::dispatch($curso->id_curso, 1, null, $this->actor->id_usuario);
        }

        expect(DB::table('jobs')->count())->toBe(1);

        // Simulamos que durante el procesamiento del job #1 entra una nueva mutación para el mismo curso
        $listenerAttached = false;
        Event::listen(PreActaRecalculada::class, function () use ($curso, &$listenerAttached) {
            if (! $listenerAttached) {
                $listenerAttached = true;
                NotaCursoModificada::dispatch($curso->id_curso, 1, null, $this->actor->id_usuario);
            }
        });

        Artisan::call('queue:work', [
            'connection' => 'database',
            '--once'     => true,
        ]);

        // Como UntilProcessing liberó el lock al iniciar handle(), la nueva mutación pudo encolar 1 job de convergencia
        expect(DB::table('jobs')->count())->toBe(1);
    } finally {
        DB::table('jobs')->delete();
        config(['queue.default' => $originalDefault]);
    }
});

test('7: integración E2E con CalculoActaCursoService actualiza pre-acta y emite PreActaRecalculada', function () {
    Event::fake([PreActaRecalculada::class]);

    $curso = reactCrearCurso($this, 'Curso E2E Sync');
    $componente = $curso->componentes()->firstOrFail();
    $componente->update(['genera_acta' => true]);

    $estUser = reactUsuario('77777778-K', 'react_est1');
    $est = Estudiante::firstOrCreate(
        ['id_usuario' => $estUser->id_usuario],
        ['id_carrera' => $this->carrera->id_carrera, 'agno_ingreso' => 2025]
    );

    InscripcionCurso::create([
        'id_curso'           => $curso->id_curso,
        'id_estudiante'      => $est->id_estudiante,
        'estado_inscripcion' => 'INSCRITO',
    ]);

    $unidad = Unidad::create([
        'id_curso'     => $curso->id_curso,
        'nombre'       => 'Unidad 1',
        'numero_unidad'=> 1,
    ]);

    $sumativa = Actividad::create([
        'nombre'         => 'Certamen 1',
        'tipo_actividad' => TipoActividad::SUMATIVA,
        'tipo_entrega'   => 'online',
        'es_grupal'      => false,
        'max_integrantes'=> 1,
        'ponderacion'    => 100,
        'exigencia'      => 60,
        'es_plantilla'   => false,
        'id_componente'  => $componente->id_componente,
        'id_unidad'      => $unidad->id_unidad,
        'id_contexto'    => $curso->id_contexto,
        'fecha_limite'   => now()->addDays(5),
        'visible'        => true,
    ]);

    $grupo = ActividadAsignadaGrupo::create([
        'id_actividad' => $sumativa->id_actividad,
        'nota'         => 5.8,
    ]);
    IntegranteGrupo::create([
        'id_actividad_asignada_grupo' => $grupo->id_actividad_asignada_grupo,
        'id_estudiante'               => $est->id_estudiante,
        'nota_individual'             => 5.8,
    ]);

    NotaCursoModificada::dispatch($curso->id_curso, $sumativa->id_actividad, $est->id_estudiante, $this->actor->id_usuario);

    $acta = Acta::where('id_curso', $curso->id_curso)->first();
    expect($acta)->not->toBeNull();
    expect($acta->hash_preacta_actual)->not->toBeNull();

    Event::assertDispatched(PreActaRecalculada::class, function (PreActaRecalculada $e) use ($curso, $acta) {
        return $e->idCurso === $curso->id_curso
            && $e->hashPreacta === $acta->hash_preacta_actual
            && $e->estadoNuevo === EstadoActa::PREACTA_CALCULADA->value
            && $e->incompletosCount === 0;
    });
});

test('8: idempotencia con curso CERRADO y curso inexistente retorna limpio sin mutar ni emitir PreActaRecalculada', function () {
    Event::fake([PreActaRecalculada::class]);

    $cursoCerrado = reactCrearCurso($this, 'Curso Cerrado');
    $cursoCerrado->refresh();
    $cursoCerrado->forceFill([
        'estado_interno' => EstadoCurso::CERRADO,
        'estado_acta'    => EstadoActa::FIRMADO_INTRANET,
        'fecha_cierre'   => now(),
    ])->save();

    RecalcularPreActaCursoJob::dispatchSync($cursoCerrado->id_curso, $this->actor->id_usuario);
    RecalcularPreActaCursoJob::dispatchSync(999999999, $this->actor->id_usuario);

    expect(Acta::where('id_curso', $cursoCerrado->id_curso)->exists())->toBeFalse();
    Event::assertNotDispatched(PreActaRecalculada::class);
});

test('9: convergencia E2E en cola database calcula la última nota tras ráfaga y ejecuta 2da corrida hasta vaciar cola', function () {
    $curso = reactCrearCurso($this, 'Curso Convergencia E2E');
    $componente = $curso->componentes()->firstOrFail();
    $componente->update(['genera_acta' => true]);

    $estUser = reactUsuario('77777779-8', 'react_est_conv');
    $est = Estudiante::firstOrCreate(
        ['id_usuario' => $estUser->id_usuario],
        ['id_carrera' => $this->carrera->id_carrera, 'agno_ingreso' => 2025]
    );

    $inscripcion = InscripcionCurso::create([
        'id_curso'           => $curso->id_curso,
        'id_estudiante'      => $est->id_estudiante,
        'estado_inscripcion' => 'INSCRITO',
    ]);

    $unidad = Unidad::create([
        'id_curso'   => $curso->id_curso,
        'nombre'     => 'Unidad 1',
        'num_unidad' => 1,
    ]);

    $sumativa = Actividad::create([
        'nombre'          => 'Certamen Convergencia',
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

    $grupo = ActividadAsignadaGrupo::create([
        'id_actividad' => $sumativa->id_actividad,
        'nota'         => 4.5,
    ]);
    $integrante = IntegranteGrupo::create([
        'id_actividad_asignada_grupo' => $grupo->id_actividad_asignada_grupo,
        'id_estudiante'               => $est->id_estudiante,
        'nota_individual'             => 4.5,
    ]);

    $originalDefault = config('queue.default');
    config(['queue.default' => 'database']);
    DB::table('jobs')->delete();
    Cache::flush();

    try {
        // Ráfaga inicial antes de correr el worker: 4.5 -> 5.2 colapsada en 1 solo job
        NotaCursoModificada::dispatch($curso->id_curso, $sumativa->id_actividad, $est->id_estudiante, $this->actor->id_usuario);
        $grupo->update(['nota' => 5.2]);
        $integrante->update(['nota_individual' => 5.2]);
        NotaCursoModificada::dispatch($curso->id_curso, $sumativa->id_actividad, $est->id_estudiante, $this->actor->id_usuario);

        expect(DB::table('jobs')->count())->toBe(1);

        // Mutación que llega durante la corrida del Job #1 (6.4)
        $hashTrasJob1 = null;
        $disparoDuranteProceso = false;
        Event::listen(PreActaRecalculada::class, function (PreActaRecalculada $e) use ($curso, $sumativa, $est, $grupo, $integrante, &$hashTrasJob1, &$disparoDuranteProceso) {
            if (! $disparoDuranteProceso && $e->idCurso === $curso->id_curso) {
                $disparoDuranteProceso = true;
                $hashTrasJob1 = $e->hashPreacta;
                $grupo->update(['nota' => 6.4]);
                $integrante->update(['nota_individual' => 6.4]);
                NotaCursoModificada::dispatch($curso->id_curso, $sumativa->id_actividad, $est->id_estudiante, $this->actor->id_usuario);
            }
        });

        // 1ra corrida: procesa la ráfaga inicial (5.2, no 4.5) y deja 1 job de convergencia
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true]);

        $inscripcion->refresh();
        expect($disparoDuranteProceso)->toBeTrue()
            ->and($hashTrasJob1)->not->toBeNull()
            ->and($inscripcion->promedio_final)->toBe(5.2)
            ->and(DB::table('jobs')->count())->toBe(1);

        // 2da corrida: converge a 6.4, actualiza hash y vacía la cola
        Artisan::call('queue:work', ['connection' => 'database', '--once' => true]);

        $inscripcion->refresh();
        $acta = Acta::where('id_curso', $curso->id_curso)->firstOrFail();

        expect(DB::table('jobs')->count())->toBe(0)
            ->and($inscripcion->promedio_final)->toBe(6.4)
            ->and($inscripcion->situacionActaEnum())->toBe(SituacionActa::EXIMIDO)
            ->and($acta->hash_preacta_actual)->not->toBe($hashTrasJob1);
    } finally {
        DB::table('jobs')->delete();
        config(['queue.default' => $originalDefault]);
    }
});
