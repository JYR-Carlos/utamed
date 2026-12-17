<?php

use App\Contracts\Intranet\ActaExternaStatusChecker;
use App\DTOs\Intranet\EstadoActaExterna;
use App\Enums\Curso\EstadoActa;
use App\Enums\Curso\EstadoCurso;
use App\Enums\DB\TipoActividad;
use App\Events\Curso\ActaFirmaExternaDetectada;
use App\Exceptions\CursoCerradoException;
use App\Exceptions\Intranet\OracleActaUnavailableException;
use App\Models\Administrativo\AsignacionPlan;
use App\Models\Administrativo\Asignatura;
use App\Models\Administrativo\Carrera;
use App\Models\Administrativo\Departamento;
use App\Models\Administrativo\Facultad;
use App\Models\Administrativo\Plan;
use App\Models\Agenda\Actividad;
use App\Models\Agenda\IntegranteGrupo;
use App\Models\Curso\Acta;
use App\Models\Curso\ActaEventoLog;
use App\Models\Curso\Curso;
use App\Models\Curso\InscripcionCurso;
use App\Models\Curso\TipoComponente;
use App\Models\Curso\Unidad;
use App\Models\Usuario\Docente;
use App\Models\Usuario\Estudiante;
use App\Models\Usuario\Permiso;
use App\Models\Usuario\Usuario;
use App\Models\Usuario\UsuarioPermisoEspecial;
use App\Services\Agenda\GrupoIndividualService;
use App\Services\Authorization\GlobalContextService;
use App\Services\Authorization\PermissionCache;
use App\Services\CursoService;
use App\Services\Intranet\OracleActaExternaChecker;
use App\Services\Intranet\OracleActaStatusService;
use App\Services\IntranetService;
use App\Support\Permissions;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

uses(DatabaseTransactions::class);

function verifUsuario(string $rut, string $username): Usuario
{
    $usuario = Usuario::firstOrCreate(
        ['rut' => $rut],
        [
            'username'    => $username,
            'passhash'    => bcrypt('password'),
            'nombre1'     => 'Verif',
            'apellido1'   => $username,
            'esta_activo' => true,
        ]
    );
    $usuario->forceFill(['fecha_cambio_passhash' => now()])->save();

    return $usuario;
}

function verifCrearCurso($test, ?int $curCodigo = 77001): Curso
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
    $comp->update(['genera_acta' => true, 'intranet_cur_codigo' => $curCodigo]);

    return $curso;
}

beforeEach(function () {
    $intranetMock = Mockery::mock(IntranetService::class);
    $intranetMock->shouldReceive('resolverComponentesDesdeParametros')->andReturn(collect());
    app()->instance(IntranetService::class, $intranetMock);

    $facultad = Facultad::firstOrCreate(['nombre' => 'VERIF Test Facultad'], ['id_contexto' => 1]);
    $departamento = Departamento::firstOrCreate(
        ['nombre' => 'VERIF Test Departamento'],
        ['id_facultad' => $facultad->id_facultad, 'id_contexto' => 1]
    );
    $this->carrera = Carrera::firstOrCreate(
        ['nombre' => 'VERIF Test Carrera'],
        ['id_departamento' => $departamento->id_departamento, 'id_contexto' => 1]
    );
    $this->plan = Plan::firstOrCreate(
        ['id_carrera' => $this->carrera->id_carrera, 'agno_plan' => 2026, 'version_plan' => 1],
        ['id_contexto' => 1]
    );
    $this->asignatura = Asignatura::firstOrCreate(
        ['cod_asignatura' => 'VRF-401'],
        [
            'nombre'            => 'Asignatura Verif Test',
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

    $this->adminUser = verifUsuario('19333001-1', 'verif_admin');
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
        ['id_contexto' => 1, 'grado' => 'Dr.', 'titulo' => 'Ingeniero', 'cargo' => 'Profesor']
    );
    $this->docente = Docente::where('id_usuario', $this->adminUser->id_usuario)->firstOrFail();

    $estUser = verifUsuario('19333002-2', 'verif_estudiante');
    $this->estudiante = Estudiante::firstOrCreate(
        ['id_usuario' => $estUser->id_usuario],
        ['agno_ingreso' => 2026, 'id_carrera' => $this->carrera->id_carrera]
    );
});

it('resuelve OracleActaExternaChecker y OracleActaStatusService desde el IoC container', function () {
    expect(app(ActaExternaStatusChecker::class))->toBeInstanceOf(OracleActaExternaChecker::class)
        ->and(app(OracleActaStatusService::class))->toBeInstanceOf(OracleActaStatusService::class);
});

it('conserva el curso ABIERTO y estado_acta local cuando Oracle reporta acta abierta', function () {
    Event::fake([ActaFirmaExternaDetectada::class]);

    $curso = verifCrearCurso($this, 77001);
    $comp = $curso->componentes()->firstOrFail();

    Acta::create([
        'id_curso' => $curso->id_curso,
        'id_componente' => $comp->id_componente,
        'estado_acta' => EstadoActa::ENVIADO->value,
        'version_actual' => 1,
    ]);

    $checker = Mockery::mock(ActaExternaStatusChecker::class);
    $checker->shouldReceive('consultarEstado')->once()->andReturn(new EstadoActaExterna(
        existeEnOracle: true,
        cbaIdOracle: 5001,
        curCodigoOracle: 77001,
        firmadaEnIntranet: false,
        enviadaARegistraduria: false,
        fechaFirmaExterna: null,
        fechaEnvioRegistraduria: null,
        cabeceraRaw: ['CBA_ID' => 5001, 'CUR_CODIGO' => 77001, 'CBA_FECHA_CIERRE' => null],
    ));
    app()->instance(ActaExternaStatusChecker::class, $checker);

    app(OracleActaStatusService::class)->sincronizarEstadoExterno($curso, $this->adminUser);

    $curso->refresh();
    $acta = $curso->acta()->firstOrFail();

    expect($curso->estadoInternoEnum())->toBe(EstadoCurso::ABIERTO)
        ->and($curso->estadoActaEnum())->toBe(EstadoActa::NO_ENVIADO)
        ->and($acta->estadoActaEnum())->toBe(EstadoActa::ENVIADO)
        ->and($acta->cba_id_oracle)->toBe(5001)
        ->and($acta->cur_codigo_oracle)->toBe(77001)
        ->and($acta->fecha_ultima_verificacion_externa)->not->toBeNull()
        ->and($acta->cabecera_oracle_cache['existe_en_oracle'] ?? null)->toBeTrue();

    Event::assertNotDispatched(ActaFirmaExternaDetectada::class);
});

it('cierra el curso atomicamente, crea 1 ActaEventoLog y emite 1 ActaFirmaExternaDetectada al detectar firma oficial', function () {
    Event::fake([ActaFirmaExternaDetectada::class]);

    $curso = verifCrearCurso($this, 77002);
    $fechaFirma = CarbonImmutable::parse('2026-12-08 15:00:00');

    $checker = Mockery::mock(ActaExternaStatusChecker::class);
    $checker->shouldReceive('consultarEstado')->once()->andReturn(new EstadoActaExterna(
        existeEnOracle: true,
        cbaIdOracle: 6001,
        curCodigoOracle: 77002,
        firmadaEnIntranet: true,
        enviadaARegistraduria: false,
        fechaFirmaExterna: $fechaFirma,
        fechaEnvioRegistraduria: null,
        cabeceraRaw: ['CBA_ID' => 6001, 'CBA_FECHA_CIERRE' => '2026-12-08 15:00:00'],
    ));
    app()->instance(ActaExternaStatusChecker::class, $checker);

    app(OracleActaStatusService::class)->sincronizarEstadoExterno($curso, $this->adminUser);

    $curso->refresh();
    $acta = $curso->acta()->firstOrFail();
    $logs = ActaEventoLog::where('id_curso', $curso->id_curso)
        ->where('tipo_evento', 'ACTA_FIRMADA_INTRANET')
        ->get();

    expect($curso->estadoInternoEnum())->toBe(EstadoCurso::CERRADO)
        ->and($curso->estadoActaEnum())->toBe(EstadoActa::FIRMADO_INTRANET)
        ->and($curso->cerrado_por)->toBe($this->adminUser->id_usuario)
        ->and($acta->estadoActaEnum())->toBe(EstadoActa::FIRMADO_INTRANET)
        ->and($acta->fecha_firma_externa)->not->toBeNull()
        ->and($logs)->toHaveCount(1)
        ->and($logs->first()->id_acta)->toBe($acta->id_acta);

    Event::assertDispatchedTimes(ActaFirmaExternaDetectada::class, 1);
    Event::assertDispatched(ActaFirmaExternaDetectada::class, function (ActaFirmaExternaDetectada $e) use ($curso) {
        return $e->idCurso === (int) $curso->id_curso && $e->cbaIdOracle === 6001;
    });
});

it('cierra el curso cuando solo se detecta envio a Registraduria via hook', function () {
    Event::fake([ActaFirmaExternaDetectada::class]);

    $curso = verifCrearCurso($this, 77003);
    $fechaEnvio = CarbonImmutable::parse('2026-12-09 10:00:00');

    $checker = Mockery::mock(ActaExternaStatusChecker::class);
    $checker->shouldReceive('consultarEstado')->once()->andReturn(new EstadoActaExterna(
        existeEnOracle: true,
        cbaIdOracle: 6002,
        curCodigoOracle: 77003,
        firmadaEnIntranet: false,
        enviadaARegistraduria: true,
        fechaFirmaExterna: null,
        fechaEnvioRegistraduria: $fechaEnvio,
        cabeceraRaw: ['CBA_ID' => 6002],
    ));
    app()->instance(ActaExternaStatusChecker::class, $checker);

    app(OracleActaStatusService::class)->sincronizarEstadoExterno($curso, $this->adminUser);

    $curso->refresh();
    $acta = $curso->acta()->firstOrFail();

    expect($curso->estadoInternoEnum())->toBe(EstadoCurso::CERRADO)
        ->and($curso->estadoActaEnum())->toBe(EstadoActa::FIRMADO_INTRANET)
        ->and($acta->fecha_envio_registraduria)->not->toBeNull();

    Event::assertDispatchedTimes(ActaFirmaExternaDetectada::class, 1);
});

it('es estrictamente idempotente en verificaciones repetidas y completa metadatos posteriores de Registraduria', function () {
    Event::fake([ActaFirmaExternaDetectada::class]);

    $curso = verifCrearCurso($this, 77004);
    $fechaFirma = CarbonImmutable::parse('2026-12-08 15:00:00');
    $fechaEnvio = CarbonImmutable::parse('2026-12-09 18:00:00');

    $checker = Mockery::mock(ActaExternaStatusChecker::class);
    $checker->shouldReceive('consultarEstado')->twice()->andReturn(
        new EstadoActaExterna(
            existeEnOracle: true,
            cbaIdOracle: 6003,
            curCodigoOracle: 77004,
            firmadaEnIntranet: true,
            enviadaARegistraduria: false,
            fechaFirmaExterna: $fechaFirma,
            fechaEnvioRegistraduria: null,
            cabeceraRaw: ['CBA_ID' => 6003],
        ),
        new EstadoActaExterna(
            existeEnOracle: true,
            cbaIdOracle: 6003,
            curCodigoOracle: 77004,
            firmadaEnIntranet: true,
            enviadaARegistraduria: true,
            fechaFirmaExterna: $fechaFirma,
            fechaEnvioRegistraduria: $fechaEnvio,
            cabeceraRaw: ['CBA_ID' => 6003, 'ENVIO' => 'S'],
        ),
    );
    app()->instance(ActaExternaStatusChecker::class, $checker);

    $service = app(OracleActaStatusService::class);
    $service->sincronizarEstadoExterno($curso, $this->adminUser);
    $service->sincronizarEstadoExterno($curso, $this->adminUser);

    $acta = $curso->acta()->firstOrFail();
    $logsCount = ActaEventoLog::where('id_curso', $curso->id_curso)
        ->where('tipo_evento', 'ACTA_FIRMADA_INTRANET')
        ->count();

    expect($logsCount)->toBe(1)
        ->and($acta->fecha_envio_registraduria)->not->toBeNull()
        ->and($acta->cabecera_oracle_cache['enviada_a_registraduria'] ?? null)->toBeTrue();

    Event::assertDispatchedTimes(ActaFirmaExternaDetectada::class, 1);
});

it('jamas reabre un curso ya cerrado aunque el checker retorne estado abierto', function () {
    Event::fake([ActaFirmaExternaDetectada::class]);

    $curso = verifCrearCurso($this, 77005);
    $curso->cerrarPorFirmaExterna($this->adminUser);

    $checker = Mockery::mock(ActaExternaStatusChecker::class);
    $checker->shouldReceive('consultarEstado')->once()->andReturn(EstadoActaExterna::noEncontrada(77005));
    app()->instance(ActaExternaStatusChecker::class, $checker);

    app(OracleActaStatusService::class)->sincronizarEstadoExterno($curso, $this->adminUser);

    $curso->refresh();
    expect($curso->estadoInternoEnum())->toBe(EstadoCurso::CERRADO)
        ->and($curso->estadoActaEnum())->toBe(EstadoActa::FIRMADO_INTRANET);

    Event::assertNotDispatched(ActaFirmaExternaDetectada::class);
});

it('actua de forma fail-safe cuando Oracle falla durante sincronizarEstadoExterno', function () {
    Event::fake([ActaFirmaExternaDetectada::class]);

    $curso = verifCrearCurso($this, 77006);

    $checker = Mockery::mock(ActaExternaStatusChecker::class);
    $checker->shouldReceive('consultarEstado')->once()->andThrow(
        new OracleActaUnavailableException(idCurso: (int) $curso->id_curso, curCodigoOracle: 77006)
    );
    app()->instance(ActaExternaStatusChecker::class, $checker);

    expect(fn () => app(OracleActaStatusService::class)->sincronizarEstadoExterno($curso, $this->adminUser))
        ->toThrow(OracleActaUnavailableException::class);

    $curso->refresh();
    expect($curso->estadoInternoEnum())->toBe(EstadoCurso::ABIERTO)
        ->and(ActaEventoLog::where('id_curso', $curso->id_curso)->count())->toBe(0);

    Event::assertNotDispatched(ActaFirmaExternaDetectada::class);
});

it('activa candado HTTP 423 (EnsureCursoAbierto) y guard de dominio (BloqueablePorCursoCerrado) tras cierre externo', function () {
    Event::fake([ActaFirmaExternaDetectada::class]);

    $curso = verifCrearCurso($this, 77007);
    $comp = $curso->componentes()->firstOrFail();
    $unidad = Unidad::create([
        'id_curso' => $curso->id_curso,
        'num_unidad' => 1,
        'nombre' => 'U1',
    ]);

    InscripcionCurso::create([
        'id_curso' => $curso->id_curso,
        'id_estudiante' => $this->estudiante->id_estudiante,
        'cod_estado_inscripcion' => 'INS',
        'num_intento' => 1,
        'fecha_inscripcion' => now(),
    ]);

    $actividad = Actividad::create([
        'id_unidad' => $unidad->id_unidad,
        'id_componente' => $comp->id_componente,
        'nombre' => 'Control 1',
        'fecha_inicio' => '2026-04-01 10:00:00',
        'fecha_fin' => '2026-04-01 12:00:00',
        'tipo_actividad' => TipoActividad::SUMATIVA->value,
        'tipo_entrega' => 'ONLINE',
        'es_grupal' => false,
        'max_integrantes' => 1,
        'visible' => true,
        'es_plantilla' => false,
        'ponderacion' => 0.2,
    ]);
    $grupo = app(GrupoIndividualService::class)->asegurarGrupo($actividad, $this->estudiante->id_estudiante);

    $checker = Mockery::mock(ActaExternaStatusChecker::class);
    $checker->shouldReceive('consultarEstado')->once()->andReturn(new EstadoActaExterna(
        existeEnOracle: true,
        cbaIdOracle: 6007,
        curCodigoOracle: 77007,
        firmadaEnIntranet: true,
        enviadaARegistraduria: false,
        fechaFirmaExterna: CarbonImmutable::now(),
        fechaEnvioRegistraduria: null,
    ));
    app()->instance(ActaExternaStatusChecker::class, $checker);

    app(OracleActaStatusService::class)->sincronizarEstadoExterno($curso, $this->adminUser);

    $urlEval = route('docente.cursos.actividades.grupos.evaluacion', [
        'curso' => $curso->id_curso,
        'actividad' => $actividad->id_actividad,
        'grupo' => $grupo->id_actividad_asignada_grupo,
    ]);

    $this->actingAs($this->adminUser)
        ->postJson($urlEval, ['nota' => 5.5])
        ->assertStatus(423)
        ->assertJson([
            'code' => 'CURSO_CERRADO',
            'id_curso' => $curso->id_curso,
        ]);

    expect(fn () => IntegranteGrupo::where('id_actividad_asignada_grupo', $grupo->id_actividad_asignada_grupo)
        ->firstOrFail()
        ->update(['nota' => 5.0]))
        ->toThrow(CursoCerradoException::class);

    $this->actingAs($this->adminUser)
        ->get(route('docente.cursos.show', ['curso' => $curso->id_curso]))
        ->assertStatus(200);
});

it('no emite ActaFirmaExternaDetectada si la transaccion externa hace rollback', function () {
    Event::fake([ActaFirmaExternaDetectada::class]);

    $curso = verifCrearCurso($this, 77008);

    $checker = Mockery::mock(ActaExternaStatusChecker::class);
    $checker->shouldReceive('consultarEstado')->once()->andReturn(new EstadoActaExterna(
        existeEnOracle: true,
        cbaIdOracle: 6008,
        curCodigoOracle: 77008,
        firmadaEnIntranet: true,
        enviadaARegistraduria: false,
        fechaFirmaExterna: CarbonImmutable::now(),
        fechaEnvioRegistraduria: null,
    ));
    app()->instance(ActaExternaStatusChecker::class, $checker);

    DB::beginTransaction();
    app(OracleActaStatusService::class)->sincronizarEstadoExterno($curso, $this->adminUser);
    DB::rollBack();

    Event::assertNotDispatched(ActaFirmaExternaDetectada::class);
});
