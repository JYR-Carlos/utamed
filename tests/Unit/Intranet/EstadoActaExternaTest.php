<?php

use App\DTOs\Intranet\EstadoActaExterna;
use Carbon\CarbonImmutable;

it('evalua estaCerradaOficialmente para todas las combinaciones posibles', function (
    bool $firmadaEnIntranet,
    bool $enviadaARegistraduria,
    bool $esperado,
) {
    $estado = new EstadoActaExterna(
        existeEnOracle: true,
        cbaIdOracle: 1001,
        curCodigoOracle: 55001,
        firmadaEnIntranet: $firmadaEnIntranet,
        enviadaARegistraduria: $enviadaARegistraduria,
        fechaFirmaExterna: $firmadaEnIntranet ? CarbonImmutable::parse('2026-12-01 10:00:00') : null,
        fechaEnvioRegistraduria: $enviadaARegistraduria ? CarbonImmutable::parse('2026-12-02 12:00:00') : null,
        cabeceraRaw: ['CBA_ID' => 1001],
    );

    expect($estado->estaCerradaOficialmente())->toBe($esperado);
})->with([
    'ni firmada ni enviada' => [false, false, false],
    'solo firmada en intranet' => [true, false, true],
    'solo enviada a registraduria' => [false, true, true],
    'firmada y enviada' => [true, true, true],
]);

it('construye defaults consistentes en noEncontrada', function () {
    $estado = EstadoActaExterna::noEncontrada(curCodigoOracle: 7788, cbaIdOracle: 99);

    expect($estado->existeEnOracle)->toBeFalse()
        ->and($estado->curCodigoOracle)->toBe(7788)
        ->and($estado->cbaIdOracle)->toBe(99)
        ->and($estado->firmadaEnIntranet)->toBeFalse()
        ->and($estado->enviadaARegistraduria)->toBeFalse()
        ->and($estado->estaCerradaOficialmente())->toBeFalse()
        ->and($estado->fechaFirmaExterna)->toBeNull()
        ->and($estado->fechaEnvioRegistraduria)->toBeNull()
        ->and($estado->cabeceraRaw)->toBe([]);
});

it('normaliza fechas y strings con padding en toCacheArray para jsonb', function () {
    $fechaFirma = CarbonImmutable::parse('2026-12-05T14:30:00-03:00');
    $fechaCabecera = new DateTimeImmutable('2026-12-05T14:30:00-03:00');

    $estado = new EstadoActaExterna(
        existeEnOracle: true,
        cbaIdOracle: 4321,
        curCodigoOracle: 98765,
        firmadaEnIntranet: true,
        enviadaARegistraduria: false,
        fechaFirmaExterna: $fechaFirma,
        fechaEnvioRegistraduria: null,
        cabeceraRaw: [
            'CBA_ID' => 4321,
            'CBA_ESTADO' => '  CERRADA   ',
            'CBA_FECHA_CIERRE' => $fechaCabecera,
            'META' => ['OBS' => '  ok  '],
        ],
    );

    $cache = $estado->toCacheArray();
    $json = json_encode($cache, JSON_THROW_ON_ERROR);

    expect($cache['existe_en_oracle'])->toBeTrue()
        ->and($cache['cba_id_oracle'])->toBe(4321)
        ->and($cache['cur_codigo_oracle'])->toBe(98765)
        ->and($cache['firmada_en_intranet'])->toBeTrue()
        ->and($cache['enviada_a_registraduria'])->toBeFalse()
        ->and($cache['cerrada_oficialmente'])->toBeTrue()
        ->and($cache['fecha_firma_externa'])->toBe($fechaFirma->toIso8601String())
        ->and($cache['fecha_envio_registraduria'])->toBeNull()
        ->and($cache['cabecera_raw']['CBA_ESTADO'])->toBe('CERRADA')
        ->and($cache['cabecera_raw']['CBA_FECHA_CIERRE'])->toBe($fechaCabecera->format(DateTimeInterface::ATOM))
        ->and($cache['cabecera_raw']['META']['OBS'])->toBe('ok')
        ->and($json)->toBeString();
});
