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
use App\Models\External\RegCabActa;
use App\Models\Usuario\Docente;
use App\Models\Usuario\Usuario;
use App\Services\Intranet\OracleActaExternaChecker;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

uses(DatabaseTransactions::class);

function crearTablaCabeceraTemporalParaChecker(): void
{
    config([
        'services.intranet_actas.connection'     => 'pgsql',
        'services.intranet_actas.tabla_cabecera' => 'pg_temp.REG_CAB_ACTA',
    ]);

    $schema = Schema::connection('pgsql');
    $schema->dropIfExists('pg_temp.REG_ENVIO');
    $schema->dropIfExists('pg_temp.REG_CAB_ACTA');

    $schema->create('pg_temp.REG_CAB_ACTA', function (Blueprint $table) {
        $table->integer('CBA_ID')->primary();
        $table->integer('ACT_CODIGO')->default(RegCabActa::ACT_CODIGO_ACTA);
        $table->integer('CUR_CODIGO');
        $table->dateTime('CBA_FECHA_CREACION')->nullable();
        $table->dateTime('CBA_FECHA_CIERRE')->nullable();
        $table->string('CBA_IP', 20)->nullable();
        $table->integer('CBA_USUARIO')->nullable();
        $table->dateTime('CBA_FECHA_ENVIO_REG')->nullable();
    });
}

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

it('consulta por CBA_ID mediante RegCabActa y detecta cierre externo', function () {
    crearTablaCabeceraTemporalParaChecker();
    $curso = crearCursoParaChecker(intranetCurCodigo: 55001, cbaIdActa: 1234);

    RegCabActa::create([
        'CBA_ID'           => 1234,
        'ACT_CODIGO'       => RegCabActa::ACT_CODIGO_ACTA,
        'CUR_CODIGO'       => 55001,
        'CBA_FECHA_CIERRE' => '2026-12-08 16:45:00',
    ]);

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
    crearTablaCabeceraTemporalParaChecker();
    $curso = crearCursoParaChecker(intranetCurCodigo: 88990, cbaIdActa: null);

    // Fila más reciente pero abierta vs fila cerrada -> debe priorizar la abierta si hay dos o cerrada según criterio; aquí probamos retorno de fila abierta única y prioridad cerrada
    RegCabActa::create([
        'CBA_ID'           => 9001,
        'ACT_CODIGO'       => RegCabActa::ACT_CODIGO_ACTA,
        'CUR_CODIGO'       => 88990,
        'CBA_FECHA_CIERRE' => null,
    ]);

    $estado = app(OracleActaExternaChecker::class)->consultarEstado($curso);

    expect($estado->existeEnOracle)->toBeTrue()
        ->and($estado->cbaIdOracle)->toBe(9001)
        ->and($estado->curCodigoOracle)->toBe(88990)
        ->and($estado->firmadaEnIntranet)->toBeFalse()
        ->and($estado->estaCerradaOficialmente())->toBeFalse();

    // Si aparece una fila cerrada previa (CBA_ID menor), debe priorizar la cerrada sobre la abierta
    RegCabActa::create([
        'CBA_ID'           => 9000,
        'ACT_CODIGO'       => RegCabActa::ACT_CODIGO_ACTA,
        'CUR_CODIGO'       => 88990,
        'CBA_FECHA_CIERRE' => '2026-12-01 10:00:00',
    ]);

    $estadoCerrado = app(OracleActaExternaChecker::class)->consultarEstado($curso);

    expect($estadoCerrado->cbaIdOracle)->toBe(9000)
        ->and($estadoCerrado->firmadaEnIntranet)->toBeTrue()
        ->and($estadoCerrado->estaCerradaOficialmente())->toBeTrue();
});

it('evalua hook configurable de Registraduria por strategy column (fecha y flag)', function () {
    crearTablaCabeceraTemporalParaChecker();
    $curso = crearCursoParaChecker(intranetCurCodigo: 44110, cbaIdActa: 700);

    config()->set('services.intranet_actas.registraduria.enabled', true);
    config()->set('services.intranet_actas.registraduria.strategy', 'column');
    config()->set('services.intranet_actas.registraduria.column_fecha', 'CBA_FECHA_ENVIO_REG');
    config()->set('services.intranet_actas.registraduria.column_flag', 'CBA_ENV_REG');

    RegCabActa::create([
        'CBA_ID'              => 700,
        'ACT_CODIGO'          => RegCabActa::ACT_CODIGO_ACTA,
        'CUR_CODIGO'          => 44110,
        'CBA_FECHA_CIERRE'    => null,
        'CBA_FECHA_ENVIO_REG' => '2026-12-09 09:15:00',
    ]);

    $estadoFecha = app(OracleActaExternaChecker::class)->consultarEstado($curso);

    expect($estadoFecha->firmadaEnIntranet)->toBeFalse()
        ->and($estadoFecha->enviadaARegistraduria)->toBeTrue()
        ->and($estadoFecha->estaCerradaOficialmente())->toBeTrue()
        ->and($estadoFecha->fechaEnvioRegistraduria?->format('Y-m-d H:i:s'))->toBe('2026-12-09 09:15:00');
});

it('evalua hook configurable de Registraduria por strategy table', function () {
    crearTablaCabeceraTemporalParaChecker();
    Schema::connection('pgsql')->create('pg_temp.REG_ENVIO', function (Blueprint $table) {
        $table->integer('CBA_ID');
        $table->dateTime('ENV_FECHA');
    });

    $curso = crearCursoParaChecker(intranetCurCodigo: 44220, cbaIdActa: 701);

    config()->set('services.intranet_actas.registraduria.enabled', true);
    config()->set('services.intranet_actas.registraduria.strategy', 'table');
    config()->set('services.intranet_actas.registraduria.table', 'pg_temp.REG_ENVIO');
    config()->set('services.intranet_actas.registraduria.table_fk_column', 'CBA_ID');
    config()->set('services.intranet_actas.registraduria.table_fecha_column', 'ENV_FECHA');

    RegCabActa::create([
        'CBA_ID'           => 701,
        'ACT_CODIGO'       => RegCabActa::ACT_CODIGO_ACTA,
        'CUR_CODIGO'       => 44220,
        'CBA_FECHA_CIERRE' => null,
    ]);
    DB::connection('pgsql')->table('pg_temp.REG_ENVIO')->insert([
        'CBA_ID'    => 701,
        'ENV_FECHA' => '2026-12-09 11:30:00',
    ]);

    $estado = app(OracleActaExternaChecker::class)->consultarEstado($curso);

    expect($estado->firmadaEnIntranet)->toBeFalse()
        ->and($estado->enviadaARegistraduria)->toBeTrue()
        ->and($estado->estaCerradaOficialmente())->toBeTrue()
        ->and($estado->fechaEnvioRegistraduria?->format('Y-m-d H:i:s'))->toBe('2026-12-09 11:30:00');
});

it('lanza OracleActaUnavailableException y loguea error ante fallos de conectividad Oracle', function () {
    app('db')->extend('oracle_fail_mock', function () {
        throw new PDOException('ORA-12170: TNS:Connect timeout occurred');
    });

    config([
        'database.connections.oracle_fail_mock' => ['driver' => 'oracle_fail_mock'],
        'services.intranet_actas.connection'    => 'oracle_fail_mock',
        'services.intranet_actas.tabla_cabecera' => RegCabActa::TABLA_DEFAULT,
    ]);
    DB::purge('oracle_fail_mock');

    $curso = crearCursoParaChecker(intranetCurCodigo: 55999, cbaIdActa: 333);

    Log::shouldReceive('error')->once();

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
