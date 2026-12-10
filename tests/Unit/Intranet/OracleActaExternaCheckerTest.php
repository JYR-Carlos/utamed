<?php

use App\Exceptions\Intranet\OracleActaUnavailableException;
use App\Models\Administrativo\AsignacionPlan;
use App\Models\Administrativo\Asignatura;
use App\Models\Administrativo\Carrera;
use App\Models\Administrativo\Departamento;
use App\Models\Administrativo\Facultad;
use App\Models\Administrativo\Plan;
use App\Models\Curso\Acta;
use App\Models\Curso\Componente;
use App\Models\Curso\Curso;
use App\Models\Curso\TipoComponente;
use App\Models\Usuario\Docente;
use App\Models\Usuario\Usuario;
use App\Services\Intranet\OracleActaExternaChecker;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

uses(DatabaseTransactions::class);

function crearCursoParaChecker(?int $intranetCurCodigo = null, ?int $cbaIdActa = null): Curso
{
    $facultad = Facultad::firstOrCreate(['nombre' => 'CHK Test Facultad'], ['id_contexto' => 1]);
    $departamento = Departamento::firstOrCreate(
        ['nombre' => 'CHK Test Departamento'],
        ['id_facultad' => $facultad->id_facultad, 'id_contexto' => 1]
    );
    $carrera = Carrera::firstOrCreate(
        ['nombre' => 'CHK Test Carrera'],
        ['id_departamento' => $departamento->id_departamento, 'id_contexto' => 1]
    );
    $plan = Plan::firstOrCreate(
        ['id_carrera' => $carrera->id_carrera, 'agno_plan' => 2026, 'version_plan' => 1],
        ['id_contexto' => 1]
    );
    $asignatura = Asignatura::firstOrCreate(
        ['cod_asignatura' => 'CHK-101'],
        [
            'nombre'            => 'Asignatura Checker Test',
            'creditos_sct'      => 4,
            'horas_catedra'     => 3,
            'horas_taller'      => 0,
            'horas_laboratorio' => 0,
            'horas_dirigidas'   => 0,
            'horas_autonomas'   => 0,
        ]
    );
    $asignacionPlan = AsignacionPlan::firstOrCreate(
        ['id_plan' => $plan->id_plan, 'id_asignatura' => $asignatura->id_asignatura],
        ['tipo_ramo' => 1, 'agno_planificado' => 1, 'semestre_planificado' => 1]
    );

    $usuario = Usuario::firstOrCreate(
        ['rut' => '19444001-1'],
        [
            'username'    => 'chk_docente',
            'passhash'    => bcrypt('password'),
            'nombre1'     => 'Checker',
            'apellido1'   => 'Docente',
            'esta_activo' => true,
        ]
    );
    $docente = Docente::firstOrCreate(
        ['id_usuario' => $usuario->id_usuario],
        ['id_contexto' => 1, 'grado' => 'Dr.', 'titulo' => 'Ingeniero', 'cargo' => 'Profesor']
    );

    $curso = Curso::create([
        'id_asignacion_plan' => $asignacionPlan->id_asignacion_plan,
        'id_docente_titular' => $docente->id_docente,
        'nombre' => 'Curso Checker Test',
        'agno_real' => 2026,
        'semestre_real' => 1,
        'fecha_inicio' => '2026-03-02',
        'fecha_fin' => '2026-07-15',
    ]);

    $tipo = TipoComponente::firstOrCreate(['tipo' => 'Cátedra']);

    $componente = Componente::create([
        'id_curso' => $curso->id_curso,
        'id_tipo_componente' => $tipo->id_tipo_componente,
        'genera_acta' => true,
        'porcentaje_aprobacion' => 60,
        'aprobacion_obligatoria' => true,
        'porcentaje_asistencia_obligatoria' => 0,
        'intranet_cur_codigo' => $intranetCurCodigo,
    ]);

    if ($cbaIdActa !== null) {
        Acta::create([
            'id_curso' => $curso->id_curso,
            'id_componente' => $componente->id_componente,
            'cba_id_oracle' => $cbaIdActa,
            'cur_codigo_oracle' => $intranetCurCodigo,
            'estado_acta' => 'ENVIADO',
            'version_actual' => 1,
        ]);
    }

    return $curso;
}

it('no consulta Oracle y retorna noEncontrada cuando faltan cba_id_oracle e intranet_cur_codigo', function () {
    $curso = crearCursoParaChecker(intranetCurCodigo: null, cbaIdActa: null);

    DB::shouldReceive('connection')->never();

    $estado = app(OracleActaExternaChecker::class)->consultarEstado($curso);

    expect($estado->existeEnOracle)->toBeFalse()
        ->and($estado->estaCerradaOficialmente())->toBeFalse()
        ->and($estado->cbaIdOracle)->toBeNull()
        ->and($estado->curCodigoOracle)->toBeNull();
});

it('consulta por CBA_ID y normaliza columnas en minusculas de PDO::CASE_LOWER', function () {
    $curso = crearCursoParaChecker(intranetCurCodigo: 55001, cbaIdActa: 1234);

    $builder = Mockery::mock(Builder::class);
    $builder->shouldReceive('where')->once()->with('CBA_ID', 1234)->andReturnSelf();
    $builder->shouldReceive('first')->once()->andReturn((object) [
        'cba_id' => 1234,
        'cur_codigo' => 55001,
        'cba_fecha_cierre' => '2026-12-08 16:45:00',
    ]);

    $conn = Mockery::mock(ConnectionInterface::class);
    $conn->shouldReceive('table')->once()->with('REGISTRADURIA.REG_CAB_ACTA')->andReturn($builder);

    DB::shouldReceive('connection')->once()->with('oracle')->andReturn($conn);

    $estado = app(OracleActaExternaChecker::class)->consultarEstado($curso);

    expect($estado->existeEnOracle)->toBeTrue()
        ->and($estado->cbaIdOracle)->toBe(1234)
        ->and($estado->curCodigoOracle)->toBe(55001)
        ->and($estado->firmadaEnIntranet)->toBeTrue()
        ->and($estado->enviadaARegistraduria)->toBeFalse()
        ->and($estado->estaCerradaOficialmente())->toBeTrue()
        ->and($estado->fechaFirmaExterna?->format('Y-m-d H:i:s'))->toBe('2026-12-08 16:45:00')
        ->and($estado->cabeceraRaw)->toHaveKeys(['CBA_ID', 'CUR_CODIGO', 'CBA_FECHA_CIERRE']);
});

it('hace fallback por CUR_CODIGO desde componente.intranet_cur_codigo priorizando filas cerradas', function () {
    $curso = crearCursoParaChecker(intranetCurCodigo: 88990, cbaIdActa: null);

    $builder = Mockery::mock(Builder::class);
    $builder->shouldReceive('where')->once()->with('CUR_CODIGO', 88990)->andReturnSelf();
    $builder->shouldReceive('orderByRaw')->once()->with('CASE WHEN CBA_FECHA_CIERRE IS NOT NULL THEN 0 ELSE 1 END ASC')->andReturnSelf();
    $builder->shouldReceive('orderByDesc')->once()->with('CBA_ID')->andReturnSelf();
    $builder->shouldReceive('first')->once()->andReturn((object) [
        'cba_id' => 9001,
        'cur_codigo' => 88990,
        'cba_fecha_cierre' => null,
    ]);

    $conn = Mockery::mock(ConnectionInterface::class);
    $conn->shouldReceive('table')->once()->with('REGISTRADURIA.REG_CAB_ACTA')->andReturn($builder);

    DB::shouldReceive('connection')->once()->with('oracle')->andReturn($conn);

    $estado = app(OracleActaExternaChecker::class)->consultarEstado($curso);

    expect($estado->existeEnOracle)->toBeTrue()
        ->and($estado->cbaIdOracle)->toBe(9001)
        ->and($estado->curCodigoOracle)->toBe(88990)
        ->and($estado->firmadaEnIntranet)->toBeFalse()
        ->and($estado->estaCerradaOficialmente())->toBeFalse();
});

it('evalua hook configurable de Registraduria por strategy column (fecha y flag)', function () {
    $curso = crearCursoParaChecker(intranetCurCodigo: 44110, cbaIdActa: 700);

    config()->set('services.intranet_actas.registraduria.enabled', true);
    config()->set('services.intranet_actas.registraduria.strategy', 'column');
    config()->set('services.intranet_actas.registraduria.column_fecha', 'CBA_FECHA_ENVIO_REG');
    config()->set('services.intranet_actas.registraduria.column_flag', 'CBA_ENV_REG');

    $builder = Mockery::mock(Builder::class);
    $builder->shouldReceive('where')->once()->with('CBA_ID', 700)->andReturnSelf();
    $builder->shouldReceive('first')->once()->andReturn((object) [
        'cba_id' => 700,
        'cur_codigo' => 44110,
        'cba_fecha_cierre' => null,
        'cba_fecha_envio_reg' => '2026-12-09 09:15:00',
    ]);

    $conn = Mockery::mock(ConnectionInterface::class);
    $conn->shouldReceive('table')->once()->with('REGISTRADURIA.REG_CAB_ACTA')->andReturn($builder);
    DB::shouldReceive('connection')->once()->with('oracle')->andReturn($conn);

    $estadoFecha = app(OracleActaExternaChecker::class)->consultarEstado($curso);

    expect($estadoFecha->firmadaEnIntranet)->toBeFalse()
        ->and($estadoFecha->enviadaARegistraduria)->toBeTrue()
        ->and($estadoFecha->estaCerradaOficialmente())->toBeTrue()
        ->and($estadoFecha->fechaEnvioRegistraduria?->format('Y-m-d H:i:s'))->toBe('2026-12-09 09:15:00');
});

it('evalua hook configurable de Registraduria por strategy table', function () {
    $curso = crearCursoParaChecker(intranetCurCodigo: 44220, cbaIdActa: 701);

    config()->set('services.intranet_actas.registraduria.enabled', true);
    config()->set('services.intranet_actas.registraduria.strategy', 'table');
    config()->set('services.intranet_actas.registraduria.table', 'REGISTRADURIA.REG_ENVIO');
    config()->set('services.intranet_actas.registraduria.table_fk_column', 'CBA_ID');
    config()->set('services.intranet_actas.registraduria.table_fecha_column', 'ENV_FECHA');

    $cabBuilder = Mockery::mock(Builder::class);
    $cabBuilder->shouldReceive('where')->once()->with('CBA_ID', 701)->andReturnSelf();
    $cabBuilder->shouldReceive('first')->once()->andReturn((object) [
        'cba_id' => 701,
        'cur_codigo' => 44220,
        'cba_fecha_cierre' => null,
    ]);

    $regBuilder = Mockery::mock(Builder::class);
    $regBuilder->shouldReceive('where')->once()->with('CBA_ID', 701)->andReturnSelf();
    $regBuilder->shouldReceive('first')->once()->andReturn((object) [
        'cba_id' => 701,
        'env_fecha' => '2026-12-09 11:30:00',
    ]);

    $conn = Mockery::mock(ConnectionInterface::class);
    $conn->shouldReceive('table')->once()->with('REGISTRADURIA.REG_CAB_ACTA')->andReturn($cabBuilder);
    $conn->shouldReceive('table')->once()->with('REGISTRADURIA.REG_ENVIO')->andReturn($regBuilder);

    DB::shouldReceive('connection')->once()->with('oracle')->andReturn($conn);

    $estado = app(OracleActaExternaChecker::class)->consultarEstado($curso);

    expect($estado->firmadaEnIntranet)->toBeFalse()
        ->and($estado->enviadaARegistraduria)->toBeTrue()
        ->and($estado->estaCerradaOficialmente())->toBeTrue()
        ->and($estado->fechaEnvioRegistraduria?->format('Y-m-d H:i:s'))->toBe('2026-12-09 11:30:00');
});

it('lanza OracleActaUnavailableException y loguea error ante fallos de conectividad Oracle', function () {
    $curso = crearCursoParaChecker(intranetCurCodigo: 55999, cbaIdActa: 333);

    Log::shouldReceive('error')->once();

    $conn = Mockery::mock(ConnectionInterface::class);
    $conn->shouldReceive('table')->once()->andThrow(new PDOException('ORA-12170: TNS:Connect timeout occurred'));

    DB::shouldReceive('connection')->once()->with('oracle')->andReturn($conn);

    try {
        app(OracleActaExternaChecker::class)->consultarEstado($curso);
        $this->fail('Se esperaba OracleActaUnavailableException');
    } catch (OracleActaUnavailableException $e) {
        expect($e->idCurso)->toBe((int) $curso->id_curso)
            ->and($e->cbaIdOracle)->toBe(333)
            ->and($e->curCodigoOracle)->toBe(55999)
            ->and($e->getCode())->toBe(503)
            ->and($e->getPrevious())->toBeInstanceOf(PDOException::class);
    }
});
