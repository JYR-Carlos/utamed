<?php

use App\DTOs\Intranet\PayloadEnvioActaExterna;
use App\Models\External\DocPeriodo;
use App\Models\External\RegCabActa;
use App\Models\External\RegDetActa;
use App\Models\External\RegFolioDcto;
use App\Models\External\RegHistoriaDenota;
use App\Services\Intranet\OracleActaExternaWriter;
use Dotenv\Dotenv;
use Illuminate\Support\Facades\DB;

function desaPayload(
    int $curCodigoOracle,
    int $agnoReal,
    int $semestreReal,
    array $alumnos,
    ?int $cbaIdOracle = null,
    int $version = 1,
): PayloadEnvioActaExterna {
    return new PayloadEnvioActaExterna(
        idCurso: 1,
        idActa: 1,
        idComponenteActa: 1,
        curCodigoOracle: $curCodigoOracle,
        cbaIdOracle: $cbaIdOracle,
        version: $version,
        rutTitularPrincipal: '12345678-9',
        titularesFirmantesIds: [1],
        idUsuarioActor: 1,
        enviadoPorAdmin: true,
        hashContenido: str_repeat('a', 64),
        alumnos: $alumnos,
        agnoReal: $agnoReal,
        semestreReal: $semestreReal,
    );
}

it('ejecuta v1 y v2+ mediante modelos externos contra Oracle _DESA dentro de transaccion con rollback limpio', function () {
    if (! filter_var(env('ORACLE_DESA_TEST', false), FILTER_VALIDATE_BOOL)) {
        $this->markTestSkipped('Definir ORACLE_DESA_TEST=true para ejecutar pruebas de integracion contra Oracle _DESA.');
    }

    $connectionName = 'oracle';

    if (empty(config("database.connections.{$connectionName}.username")) && is_file(base_path('.env'))) {
        $dotEnv = Dotenv::parse((string) file_get_contents(base_path('.env')));
        config([
            "database.connections.{$connectionName}.host"         => $dotEnv['ORACLE_DB_HOST'] ?? '',
            "database.connections.{$connectionName}.port"         => $dotEnv['ORACLE_DB_PORT'] ?? '1521',
            "database.connections.{$connectionName}.database"     => $dotEnv['ORACLE_DB_DATABASE'] ?? '',
            "database.connections.{$connectionName}.username"     => $dotEnv['ORACLE_DB_USERNAME'] ?? '',
            "database.connections.{$connectionName}.password"     => $dotEnv['ORACLE_DB_PASSWORD'] ?? '',
            "database.connections.{$connectionName}.service_name" => $dotEnv['ORACLE_DB_SERVICE_NAME'] ?? '',
        ]);
        DB::purge($connectionName);
    }

    if (empty(config("database.connections.{$connectionName}.username"))) {
        $this->markTestSkipped('Faltan credenciales ORACLE_DB_* en entorno/.env para ejecutar el test contra _DESA.');
    }

    config([
        'services.intranet_actas.connection'            => $connectionName,
        'services.intranet_actas.tabla_cabecera'        => 'REG_CAB_ACTA_DESA',
        'services.intranet_actas.writer.tabla_detalle'  => 'REG_DET_ACTA_DESA',
        'services.intranet_actas.writer.tabla_historia' => 'REG_HISTORIA_DENOTA_DESA',
        'services.intranet_actas.writer.tabla_periodo'  => 'DOC_PERIODO_DESA',
        'services.intranet_actas.writer.tabla_folio'    => 'REG_FOLIO_DCTO_DESA',
        'services.intranet_actas.writer.funcion_folio'  => null,
        'services.intranet_actas.writer.server_ip'      => null,
    ]);

    $connection = DB::connection($connectionName);

    $folioRow = RegFolioDcto::query()
        ->where('TDF_CODIGO', RegFolioDcto::TDF_CODIGO_ACTA)
        ->orderByDesc('PER_CODIGO')
        ->first();
    expect($folioRow)->not->toBeNull();

    $periodo = DocPeriodo::findOrFail((int) $folioRow->PER_CODIGO);
    $perCodigo = (int) $periodo->PER_CODIGO;
    $agnoReal = (int) $periodo->PER_ANIO;
    $semestreReal = (int) $periodo->SEM_CODIGO;
    $folioInicial = (int) $folioRow->RFD_FOLIO;

    $detallesMuestra = RegDetActa::query()
        ->select('CUR_CODIGO')
        ->groupBy('CUR_CODIGO')
        ->havingRaw('COUNT(DISTINCT INS_ID) >= 2')
        ->firstOrFail();

    $curCodigoMuestra = (int) $detallesMuestra->CUR_CODIGO;

    $insIds = RegDetActa::query()
        ->where('CUR_CODIGO', $curCodigoMuestra)
        ->select('INS_ID')
        ->distinct()
        ->limit(2)
        ->get()
        ->map(fn (RegDetActa $d): int => (int) $d->INS_ID)
        ->values()
        ->all();

    expect($insIds)->toHaveCount(2);

    $writer = new OracleActaExternaWriter();
    $ipEsperada = $writer->resolverIpServidor();
    $cbaIdGenerado = null;

    $connection->beginTransaction();

    try {
        // 1) v1: crea cabecera abierta, 1 alumno en detalle y 1 traza en historia
        $resV1 = $writer->enviar(desaPayload(
            curCodigoOracle: $curCodigoMuestra,
            agnoReal: $agnoReal,
            semestreReal: $semestreReal,
            alumnos: [
                ['id_estudiante' => 1, 'ins_id_oracle' => $insIds[0], 'promedio_final' => 5.5],
            ],
            cbaIdOracle: null,
            version: 1,
        ));

        $cbaIdGenerado = $resV1->cbaIdOracle;

        expect($resV1->esCreacion)->toBeTrue()
            ->and($cbaIdGenerado)->toBe($folioInicial + 1);

        $cabV1 = RegCabActa::findOrFail($cbaIdGenerado);
        expect($cabV1->ACT_CODIGO)->toBe(RegCabActa::ACT_CODIGO_ACTA)
            ->and($cabV1->CUR_CODIGO)->toBe($curCodigoMuestra)
            ->and($cabV1->CBA_IP)->toBe($ipEsperada)
            ->and($cabV1->CBA_USUARIO)->toBe(12345678)
            ->and($cabV1->estaCerrada())->toBeFalse();

        // 2) v2+: no modifica cabecera, actualiza alumno 1 e inserta alumno 2, agrega 2 trazas de historia
        $resV2 = $writer->enviar(desaPayload(
            curCodigoOracle: $curCodigoMuestra,
            agnoReal: $agnoReal,
            semestreReal: $semestreReal,
            alumnos: [
                ['id_estudiante' => 1, 'ins_id_oracle' => $insIds[0], 'promedio_final' => 6.2],
                ['id_estudiante' => 2, 'ins_id_oracle' => $insIds[1], 'promedio_final' => 4.8],
            ],
            cbaIdOracle: $cbaIdGenerado,
            version: 2,
        ));

        expect($resV2->esCreacion)->toBeFalse()
            ->and($resV2->cbaIdOracle)->toBe($cbaIdGenerado);

        $cabV2 = RegCabActa::findOrFail($cbaIdGenerado);
        expect($cabV2->toSnapshotArray())->toBe($cabV1->toSnapshotArray());

        $detalles = RegDetActa::where('CBA_ID', $cbaIdGenerado)->get()->keyBy(fn ($d) => (int) $d->INS_ID);
        expect($detalles)->toHaveCount(2)
            ->and((float) $detalles[$insIds[0]]->DAC_NOTA)->toBe(6.2)
            ->and((float) $detalles[$insIds[1]]->DAC_NOTA)->toBe(4.8)
            ->and((int) $detalles[$insIds[0]]->TNA_CODIGO)->toBe(RegDetActa::TNA_CODIGO_FINAL)
            ->and((int) $detalles[$insIds[0]]->THN_CODIGO)->toBe(RegDetActa::THN_CODIGO_VIGENTE);

        expect(RegHistoriaDenota::where('CBA_ID', $cbaIdGenerado)->count())->toBe(3);
    } finally {
        $connection->rollBack();
    }

    // Verificar 0 residuos en _DESA tras rollBack()
    expect(RegCabActa::where('CBA_ID', $cbaIdGenerado)->count())->toBe(0)
        ->and(RegDetActa::where('CBA_ID', $cbaIdGenerado)->count())->toBe(0)
        ->and(RegHistoriaDenota::where('CBA_ID', $cbaIdGenerado)->count())->toBe(0);

    $folioFinal = (int) RegFolioDcto::where('PER_CODIGO', $perCodigo)
        ->where('TDF_CODIGO', RegFolioDcto::TDF_CODIGO_ACTA)
        ->firstOrFail()
        ->RFD_FOLIO;

    expect($folioFinal)->toBe($folioInicial);
});
