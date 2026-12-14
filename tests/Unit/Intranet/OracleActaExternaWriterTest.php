<?php

use App\Contracts\Intranet\ActaExternaWriter;
use App\DTOs\Intranet\PayloadEnvioActaExterna;
use App\Exceptions\Intranet\OracleActaUnavailableException;
use App\Models\External\DocPeriodo;
use App\Models\External\RegCabActa;
use App\Models\External\RegDetActa;
use App\Models\External\RegFolioDcto;
use App\Models\External\RegHistoriaDenota;
use App\Services\Intranet\OracleActaExternaWriter;
use App\Services\Intranet\UnconfiguredActaExternaWriter;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Yajra\Oci8\Oci8Connection;

function writerPayloadBase(array $overrides = []): PayloadEnvioActaExterna
{
    $data = array_merge([
        'idCurso'               => 10,
        'idActa'                => 20,
        'idComponenteActa'      => 30,
        'curCodigoOracle'       => 55501,
        'cbaIdOracle'           => null,
        'version'               => 1,
        'rutTitularPrincipal'   => '12345678-9',
        'titularesFirmantesIds' => [101],
        'idUsuarioActor'        => 999,
        'enviadoPorAdmin'       => true,
        'hashContenido'         => str_repeat('a', 64),
        'alumnos'               => [
            [
                'id_inscripcion_curso'    => 1,
                'id_estudiante'           => 501,
                'ins_id_oracle'           => 7001,
                'rut'                     => '20111111-1',
                'nombre_completo'         => 'ALUMNO UNO',
                'promedio_parcial'        => 5.5,
                'nota_presentacion'       => 5.5,
                'tiene_rojo_sumativo'     => false,
                'nota_examen'             => null,
                'examen_anulado'          => false,
                'motivo_anulacion_examen' => null,
                'porcentaje_asistencia'   => 90.0,
                'promedio_final'          => 5.5,
                'situacion_acta'          => 'EXIMIDO',
                'notas_pendientes_count'  => 0,
                'detalle_calculo_acta'    => null,
            ],
            [
                'id_inscripcion_curso'    => 2,
                'id_estudiante'           => 502,
                'ins_id_oracle'           => 7002,
                'rut'                     => '20222222-2',
                'nombre_completo'         => 'ALUMNO DOS',
                'promedio_parcial'        => 4.2,
                'nota_presentacion'       => 3.9,
                'tiene_rojo_sumativo'     => true,
                'nota_examen'             => 5.0,
                'examen_anulado'          => false,
                'motivo_anulacion_examen' => null,
                'porcentaje_asistencia'   => 80.0,
                'promedio_final'          => 4.4,
                'situacion_acta'          => 'APROBADO_EXAMEN',
                'notas_pendientes_count'  => 0,
                'detalle_calculo_acta'    => null,
            ],
        ],
        'agnoReal'              => 2026,
        'semestreReal'          => 2,
        'ipEmisor'              => '10.20.30.40',
    ], $overrides);

    return new PayloadEnvioActaExterna(...$data);
}

function configurarConexionTemporalEnMemoria(): void
{
    $connName = 'pgsql';

    config([
        'services.intranet_actas.connection'            => $connName,
        'services.intranet_actas.tabla_cabecera'        => 'pg_temp.REG_CAB_ACTA',
        'services.intranet_actas.writer.tabla_detalle'  => 'pg_temp.REG_DET_ACTA',
        'services.intranet_actas.writer.tabla_historia' => 'pg_temp.REG_HISTORIA_DENOTA',
        'services.intranet_actas.writer.tabla_periodo'  => 'pg_temp.DOC_PERIODO',
        'services.intranet_actas.writer.tabla_folio'    => 'pg_temp.REG_FOLIO_DCTO',
        'services.intranet_actas.writer.funcion_folio'  => null,
    ]);

    $schema = Schema::connection($connName);
    foreach (['REG_HISTORIA_DENOTA', 'REG_DET_ACTA', 'REG_CAB_ACTA', 'REG_FOLIO_DCTO', 'DOC_PERIODO'] as $tabla) {
        $schema->dropIfExists("pg_temp.{$tabla}");
    }

    $schema->create('pg_temp.DOC_PERIODO', function (Blueprint $table) {
        $table->integer('PER_CODIGO')->primary();
        $table->integer('PER_ANIO');
        $table->integer('SEM_CODIGO');
    });
    $schema->create('pg_temp.REG_FOLIO_DCTO', function (Blueprint $table) {
        $table->integer('PER_CODIGO');
        $table->integer('TDF_CODIGO');
        $table->integer('RFD_FOLIO');
        $table->dateTime('RFD_FECHA')->nullable();
    });
    $schema->create('pg_temp.REG_CAB_ACTA', function (Blueprint $table) {
        $table->integer('CBA_ID')->primary();
        $table->integer('ACT_CODIGO');
        $table->integer('CUR_CODIGO');
        $table->dateTime('CBA_FECHA_CREACION')->nullable();
        $table->dateTime('CBA_FECHA_CIERRE')->nullable();
        $table->string('CBA_IP', 20)->nullable();
        $table->integer('CBA_USUARIO')->nullable();
    });
    $schema->create('pg_temp.REG_DET_ACTA', function (Blueprint $table) {
        $table->integer('INS_ID');
        $table->integer('CUR_CODIGO');
        $table->integer('CBA_ID');
        $table->integer('TNA_CODIGO');
        $table->integer('THN_CODIGO');
        $table->float('DAC_NOTA')->nullable();
    });
    $schema->create('pg_temp.REG_HISTORIA_DENOTA', function (Blueprint $table) {
        $table->integer('HDN_ID')->primary();
        $table->integer('INS_ID');
        $table->integer('CUR_CODIGO');
        $table->integer('CBA_ID');
        $table->integer('TNA_CODIGO');
        $table->dateTime('HDN_FECHA');
        $table->integer('THN_CODIGO');
        $table->float('HDN_NOTA')->nullable();
        $table->string('HDN_IP', 20)->nullable();
        $table->integer('HDN_USUARIO')->nullable();
    });
}

it('resuelve UnconfiguredActaExternaWriter por defecto y OracleActaExternaWriter cuando driver es oracle', function () {
    config(['services.intranet_actas.writer.driver' => OracleActaExternaWriter::DRIVER_UNCONFIGURED]);
    expect(app(ActaExternaWriter::class))->toBeInstanceOf(UnconfiguredActaExternaWriter::class);

    config(['services.intranet_actas.writer.driver' => OracleActaExternaWriter::DRIVER_ORACLE]);
    expect(app(ActaExternaWriter::class))->toBeInstanceOf(OracleActaExternaWriter::class);
});

it('rechaza tempranamente payloads sin curCodigoOracle, sin periodo en v1 o sin ins_id_oracle sin tocar Oracle', function () {
    $writer = new OracleActaExternaWriter();

    expect(fn () => $writer->enviar(writerPayloadBase(['curCodigoOracle' => null])))
        ->toThrow(InvalidArgumentException::class, 'curCodigoOracle');

    expect(fn () => $writer->enviar(writerPayloadBase(['agnoReal' => null])))
        ->toThrow(InvalidArgumentException::class, 'agnoReal');

    $alumnosSinInsId = writerPayloadBase()->alumnos;
    $alumnosSinInsId[0]['ins_id_oracle'] = null;
    expect(fn () => $writer->enviar(writerPayloadBase(['alumnos' => $alumnosSinInsId])))
        ->toThrow(InvalidArgumentException::class, 'ins_id_oracle');
});

it('ejecuta v1 mediante modelos externos: folio, cabecera abierta con RUT int e IP, detalle e historia MAX()+1', function () {
    configurarConexionTemporalEnMemoria();
    config(['services.intranet_actas.writer.server_ip' => OracleActaExternaWriter::SERVER_IP]);

    $conn = DB::connection(config('services.intranet_actas.connection'));
    $conn->table((new DocPeriodo())->getTable())->insert(['PER_CODIGO' => 62, 'PER_ANIO' => 2026, 'SEM_CODIGO' => 2]);
    RegFolioDcto::create([
        'PER_CODIGO' => 62,
        'TDF_CODIGO' => RegFolioDcto::TDF_CODIGO_ACTA,
        'RFD_FOLIO'  => 202620010,
        'RFD_FECHA'  => now(),
    ]);
    RegHistoriaDenota::create([
        'HDN_ID'      => 500,
        'INS_ID'      => 9999,
        'CUR_CODIGO'  => 11111,
        'CBA_ID'      => 11111,
        'TNA_CODIGO'  => RegHistoriaDenota::TNA_CODIGO_FINAL,
        'HDN_FECHA'   => now(),
        'THN_CODIGO'  => RegHistoriaDenota::THN_CODIGO_VIGENTE,
        'HDN_NOTA'    => 4.0,
        'HDN_IP'      => OracleActaExternaWriter::SERVER_IP,
        'HDN_USUARIO' => 11111111,
    ]);

    $resultado = (new OracleActaExternaWriter())->enviar(writerPayloadBase());

    $cab = RegCabActa::findOrFail(202620011);
    $detalles = RegDetActa::where('CBA_ID', 202620011)->orderBy('INS_ID')->get();
    $historias = RegHistoriaDenota::where('CBA_ID', 202620011)->orderBy('HDN_ID')->get();

    expect($resultado->cbaIdOracle)->toBe(202620011)
        ->and($resultado->esCreacion)->toBeTrue()
        ->and($cab->ACT_CODIGO)->toBe(RegCabActa::ACT_CODIGO_ACTA)
        ->and($cab->CUR_CODIGO)->toBe(55501)
        ->and($cab->CBA_IP)->toBe(OracleActaExternaWriter::SERVER_IP)
        ->and($cab->CBA_USUARIO)->toBe(12345678)
        ->and($cab->estaCerrada())->toBeFalse()
        ->and($detalles)->toHaveCount(2)
        ->and($detalles[0]->INS_ID)->toBe(7001)
        ->and($detalles[0]->DAC_NOTA)->toBe(5.5)
        ->and($detalles[0]->TNA_CODIGO)->toBe(RegDetActa::TNA_CODIGO_FINAL)
        ->and($detalles[0]->THN_CODIGO)->toBe(RegDetActa::THN_CODIGO_VIGENTE)
        ->and($historias)->toHaveCount(2)
        ->and($historias[0]->HDN_ID)->toBe(501)
        ->and($historias[1]->HDN_ID)->toBe(502)
        ->and($historias[0]->HDN_USUARIO)->toBe(12345678);
});

it('invoca F_OBTENERFOLIODOCTO vía PL/SQL executeFunction cuando funcion_folio esta configurada', function () {
    config([
        'services.intranet_actas.connection'           => 'oracle_oci_mock',
        'services.intranet_actas.writer.funcion_folio' => RegFolioDcto::FUNCION_DEFAULT,
    ]);

    $ociMock = Mockery::mock(Oci8Connection::class);
    $ociMock->shouldReceive('executeFunction')
        ->once()
        ->with(RegFolioDcto::FUNCION_DEFAULT, ['anio' => 2026, 'sem' => 2], PDO::PARAM_INT)
        ->andReturn(900123);

    DB::shouldReceive('connection')->once()->with('oracle_oci_mock')->andReturn($ociMock);

    expect(RegFolioDcto::obtenerSiguienteFolio(2026, 2))->toBe(900123);
});

it('ejecuta v2+: no modifica REG_CAB_ACTA, actualiza alumno existente e inserta nuevo sin eliminar retirados', function () {
    configurarConexionTemporalEnMemoria();
    $writer = new OracleActaExternaWriter();
    $ipEsperada = $writer->resolverIpServidor();

    $fechaOriginal = now()->subDay()->startOfSecond();
    RegCabActa::create([
        'CBA_ID'             => 900123,
        'ACT_CODIGO'         => RegCabActa::ACT_CODIGO_ACTA,
        'CUR_CODIGO'         => 55501,
        'CBA_FECHA_CREACION' => $fechaOriginal,
        'CBA_IP'             => '146.83.111.1',
        'CBA_USUARIO'        => 99999999,
    ]);
    // Alumno existente (7001) y alumno retirado previo (7099) que debe conservarse
    RegDetActa::create([
        'INS_ID'     => 7001,
        'CUR_CODIGO' => 55501,
        'CBA_ID'     => 900123,
        'TNA_CODIGO' => RegDetActa::TNA_CODIGO_FINAL,
        'THN_CODIGO' => RegDetActa::THN_CODIGO_VIGENTE,
        'DAC_NOTA'   => 4.0,
    ]);
    RegDetActa::create([
        'INS_ID'     => 7099,
        'CUR_CODIGO' => 55501,
        'CBA_ID'     => 900123,
        'TNA_CODIGO' => RegDetActa::TNA_CODIGO_FINAL,
        'THN_CODIGO' => RegDetActa::THN_CODIGO_VIGENTE,
        'DAC_NOTA'   => 2.5,
    ]);

    $resultado = $writer->enviar(writerPayloadBase([
        'cbaIdOracle' => 900123,
        'version'     => 2,
    ]));

    $cab = RegCabActa::findOrFail(900123);
    $detalles = RegDetActa::where('CBA_ID', 900123)->get()->keyBy('INS_ID');
    $historias = RegHistoriaDenota::where('CBA_ID', 900123)->orderBy('HDN_ID')->get();

    expect($resultado->cbaIdOracle)->toBe(900123)
        ->and($resultado->esCreacion)->toBeFalse()
        ->and($cab->CBA_IP)->toBe('146.83.111.1')
        ->and($cab->CBA_USUARIO)->toBe(99999999)
        ->and($detalles)->toHaveCount(3)
        ->and($detalles[7001]->DAC_NOTA)->toBe(5.5)
        ->and($detalles[7002]->DAC_NOTA)->toBe(4.4)
        ->and($detalles[7099]->DAC_NOTA)->toBe(2.5)
        ->and($historias)->toHaveCount(2)
        ->and($historias[0]->HDN_ID)->toBe(1)
        ->and($historias[1]->HDN_ID)->toBe(2)
        ->and($historias[0]->HDN_IP)->toBe($ipEsperada);
});

it('aborta en v2+ si REG_CAB_ACTA ya registra CBA_FECHA_CIERRE en Oracle', function () {
    configurarConexionTemporalEnMemoria();

    RegCabActa::create([
        'CBA_ID'             => 900123,
        'ACT_CODIGO'         => RegCabActa::ACT_CODIGO_ACTA,
        'CUR_CODIGO'         => 55501,
        'CBA_FECHA_CREACION' => now()->subDays(2),
        'CBA_FECHA_CIERRE'   => now()->subHour(),
        'CBA_IP'             => OracleActaExternaWriter::SERVER_IP,
        'CBA_USUARIO'        => 12345678,
    ]);

    expect(fn () => (new OracleActaExternaWriter())->enviar(writerPayloadBase([
        'cbaIdOracle' => 900123,
        'version'     => 2,
    ])))->toThrow(RuntimeException::class, 'CBA_FECHA_CIERRE');
});

it('envuelve fallos de conectividad Oracle en OracleActaUnavailableException y registra log de error', function () {
    config(['services.intranet_actas.connection' => 'oracle']);

    Log::shouldReceive('error')->once();

    $connection = Mockery::mock(\Illuminate\Database\ConnectionInterface::class);
    $connection->shouldReceive('transaction')->once()->andThrow(new PDOException('ORA-12541: TNS:no listener'));

    DB::shouldReceive('connection')->once()->with('oracle')->andReturn($connection);

    expect(fn () => (new OracleActaExternaWriter())->enviar(writerPayloadBase()))
        ->toThrow(OracleActaUnavailableException::class);
});

it('resuelve IP del servidor: override config > SERVER_ADDR del dispositivo > interfaces / fallback SERVER_IP', function () {
    $writer = new OracleActaExternaWriter();
    $serverAddrPrevio = $_SERVER['SERVER_ADDR'] ?? null;

    try {
        config(['services.intranet_actas.writer.server_ip' => null]);
        $_SERVER['SERVER_ADDR'] = '10.50.60.70';
        expect($writer->resolverIpServidor())->toBe('10.50.60.70');

        $_SERVER['SERVER_ADDR'] = '127.0.0.1';
        $ipResuelta = $writer->resolverIpServidor();
        expect($ipResuelta)->not->toBe('127.0.0.1')
            ->and(filter_var($ipResuelta, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4))->not->toBeFalse();

        config(['services.intranet_actas.writer.server_ip' => OracleActaExternaWriter::SERVER_IP]);
        expect($writer->resolverIpServidor())->toBe(OracleActaExternaWriter::SERVER_IP);
    } finally {
        if ($serverAddrPrevio === null) {
            unset($_SERVER['SERVER_ADDR']);
        } else {
            $_SERVER['SERVER_ADDR'] = $serverAddrPrevio;
        }
    }
});
