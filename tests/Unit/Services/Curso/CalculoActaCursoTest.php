<?php

use App\Enums\Curso\SituacionActa;
use App\Services\Curso\ActaDigestBuilder;
use App\Services\Curso\CalculoActaCursoService;

function makeServicioCalculo(): CalculoActaCursoService
{
    return new CalculoActaCursoService(new ActaDigestBuilder);
}

function makeComponenteUnico(array $actividades, string $tipo = 'Cátedra', int $idComponente = 1): array
{
    return [[
        'id_componente' => $idComponente,
        'tipo' => $tipo,
        'peso_aplicado' => 100.0,
        'peso_normalizado' => 1.0,
        'actividades' => $actividades,
    ]];
}

// U1: Redondeo Art. 25 en límites exactos
test('U1: aplica redondeo en doble paso Art. 25 correctamente', function (float $entrada, float $esperado): void {
    $svc = makeServicioCalculo();

    expect($svc->redondearNota($entrada))->toBe($esperado);
})->with([
    '4.346 -> 4.35 -> 4.4' => [4.346, 4.4],
    '3.946 -> 3.95 -> 4.0' => [3.946, 4.0],
    '3.945 -> 3.95 -> 4.0' => [3.945, 4.0],
    '3.944 -> 3.94 -> 3.9' => [3.944, 3.9],
    '3.95 -> 4.0' => [3.95, 4.0],
    '4.0 -> 4.0' => [4.0, 4.0],
]);

// U2: Redondeo Art. 25 en combinaciones 80/20
test('U2: aplica redondeo Art. 25 en ponderaciones 80/20 de examen', function (float $base, float $examen, float $esperado): void {
    $svc = makeServicioCalculo();

    expect($svc->redondearNota(0.8 * $base + 0.2 * $examen))->toBe($esperado);
})->with([
    '0.8*3.1 + 0.2*7.0 = 3.88 -> 3.9' => [3.1, 7.0, 3.9],
    '0.8*3.2 + 0.2*7.0 = 3.96 -> 4.0' => [3.2, 7.0, 4.0],
    '0.8*3.9 + 0.2*4.2 = 3.96 -> 4.0' => [3.9, 4.2, 4.0],
    '0.8*3.9 + 0.2*4.1 = 3.94 -> 3.9' => [3.9, 4.1, 3.9],
]);

// U3: Normalización de tipos de componente
test('U3: normaliza nombres de tipo de componente eliminando tildes y espacios', function (string $entrada, string $esperado): void {
    $svc = makeServicioCalculo();

    expect($svc->normalizarTipoComponente($entrada))->toBe($esperado);
})->with([
    ['Cátedra', 'CATEDRA'],
    [' CATEDRA ', 'CATEDRA'],
    ['cátedra', 'CATEDRA'],
    ['Taller', 'TALLER'],
    ['Laboratorio', 'LABORATORIO'],
]);

// U4: Precedencia Paso 0 (INCOMPLETO incluso con nota de examen previa)
test('U4: marca INCOMPLETO cuando falta una sumativa visible aunque exista nota de examen', function (): void {
    $svc = makeServicioCalculo();

    $res = $svc->evaluarSituacionEstudiante(
        datosComponente: makeComponenteUnico([
            ['id_actividad' => 1, 'nombre' => 'C1', 'ponderacion' => 40, 'nota' => 5.5],
            ['id_actividad' => 2, 'nombre' => 'C2', 'ponderacion' => 30, 'nota' => null],
            ['id_actividad' => 3, 'nombre' => 'C3', 'ponderacion' => 30, 'nota' => 6.0],
        ]),
        asistenciaPorComponente: [[
            'id_componente' => 1,
            'tipo' => 'Cátedra',
            'presentes' => 10,
            'total_clases' => 10,
            'umbral_exigido' => 0.0,
        ]],
        notaExamen: 5.0,
    );

    expect($res['situacion'])->toBe(SituacionActa::INCOMPLETO)
        ->and($res['pp'])->toBeNull()
        ->and($res['np'])->toBeNull()
        ->and($res['pf'])->toBeNull()
        ->and($res['notas_pendientes_count'])->toBe(1)
        ->and($res['nota_examen'])->toBe(5.0)
        ->and($res['examen_anulado'])->toBeFalse();
});

// U5: Eximición sin rojos
test('U5: exime cuando no hay rojos sumativos y NP >= 4.0', function (): void {
    $svc = makeServicioCalculo();

    $res = $svc->evaluarSituacionEstudiante(
        datosComponente: makeComponenteUnico([
            ['id_actividad' => 1, 'nombre' => 'C1', 'ponderacion' => 40, 'nota' => 5.0],
            ['id_actividad' => 2, 'nombre' => 'C2', 'ponderacion' => 60, 'nota' => 6.0],
        ]),
        asistenciaPorComponente: [],
        notaExamen: null,
    );

    expect($res['situacion'])->toBe(SituacionActa::EXIMIDO)
        ->and($res['pp'])->toBe(5.6)
        ->and($res['np'])->toBe(5.6)
        ->and($res['tiene_rojo_sumativo'])->toBeFalse()
        ->and($res['pf'])->toBe(5.6);
});

// U6: Regla del Rojo + Examen aprobado (>= 4.2 usa PP)
test('U6: aplica Regla del Rojo y con examen >= 4.2 calcula PF con PP', function (): void {
    $svc = makeServicioCalculo();

    $res = $svc->evaluarSituacionEstudiante(
        datosComponente: makeComponenteUnico([
            ['id_actividad' => 1, 'nombre' => 'C1', 'ponderacion' => 50, 'nota' => 6.0],
            ['id_actividad' => 2, 'nombre' => 'C2', 'ponderacion' => 50, 'nota' => 3.8],
        ]),
        asistenciaPorComponente: [],
        notaExamen: 4.2,
    );

    expect($res['situacion'])->toBe(SituacionActa::APROBADO_EXAMEN)
        ->and($res['pp'])->toBe(4.9)
        ->and($res['np'])->toBe(3.9)
        ->and($res['tiene_rojo_sumativo'])->toBeTrue()
        ->and($res['pf'])->toBe(4.8); // 0.8*4.9 + 0.2*4.2 = 4.76 -> 4.8
});

// U7: Regla del Rojo + Examen reprobado (< 4.2 usa NP)
test('U7: aplica Regla del Rojo y con examen < 4.2 calcula PF con NP', function (): void {
    $svc = makeServicioCalculo();

    $res = $svc->evaluarSituacionEstudiante(
        datosComponente: makeComponenteUnico([
            ['id_actividad' => 1, 'nombre' => 'C1', 'ponderacion' => 50, 'nota' => 6.0],
            ['id_actividad' => 2, 'nombre' => 'C2', 'ponderacion' => 50, 'nota' => 3.8],
        ]),
        asistenciaPorComponente: [],
        notaExamen: 4.1,
    );

    expect($res['situacion'])->toBe(SituacionActa::REPROBADO_EXAMEN)
        ->and($res['np'])->toBe(3.9)
        ->and($res['pf'])->toBe(3.9); // 0.8*3.9 + 0.2*4.1 = 3.94 -> 3.9
});

// U8: Regla del Rojo sin nota de examen -> A_EXAMEN
test('U8: deja en A_EXAMEN cuando hay rojo sumativo y nota de examen es null', function (): void {
    $svc = makeServicioCalculo();

    $res = $svc->evaluarSituacionEstudiante(
        datosComponente: makeComponenteUnico([
            ['id_actividad' => 1, 'nombre' => 'C1', 'ponderacion' => 50, 'nota' => 6.5],
            ['id_actividad' => 2, 'nombre' => 'C2', 'ponderacion' => 50, 'nota' => 3.9],
        ]),
        asistenciaPorComponente: [],
        notaExamen: null,
    );

    expect($res['situacion'])->toBe(SituacionActa::A_EXAMEN)
        ->and($res['pp'])->toBe(5.2)
        ->and($res['np'])->toBe(3.9)
        ->and($res['pf'])->toBeNull()
        ->and($res['examen_anulado'])->toBeFalse();
});

// U9: Corte nota mínima (< 3.2)
test('U9: reprueba sin derecho a examen cuando NP < 3.2', function (): void {
    $svc = makeServicioCalculo();

    $res = $svc->evaluarSituacionEstudiante(
        datosComponente: makeComponenteUnico([
            ['id_actividad' => 1, 'nombre' => 'C1', 'ponderacion' => 100, 'nota' => 3.1],
        ]),
        asistenciaPorComponente: [],
        notaExamen: null,
    );

    expect($res['situacion'])->toBe(SituacionActa::REPROBADO_NOTA)
        ->and($res['np'])->toBe(3.1)
        ->and($res['pf'])->toBe(3.1);
});

// U10: Borde derecho a examen = 3.2
test('U10: otorga derecho a examen en borde exacto NP = 3.2', function (): void {
    $svc = makeServicioCalculo();
    $comp = makeComponenteUnico([
        ['id_actividad' => 1, 'nombre' => 'C1', 'ponderacion' => 100, 'nota' => 3.2],
    ]);

    $sinExamen = $svc->evaluarSituacionEstudiante($comp, [], null);
    $conExamen = $svc->evaluarSituacionEstudiante($comp, [], 7.0);

    expect($sinExamen['situacion'])->toBe(SituacionActa::A_EXAMEN)
        ->and($conExamen['situacion'])->toBe(SituacionActa::APROBADO_EXAMEN)
        ->and($conExamen['pf'])->toBe(4.0);
});

// U11: Inasistencia manda sobre todo (PP = 6.2)
test('U11: inasistencia tiene precedencia sobre eximición y topa PF en 3.9', function (): void {
    $svc = makeServicioCalculo();

    $res = $svc->evaluarSituacionEstudiante(
        datosComponente: makeComponenteUnico([
            ['id_actividad' => 1, 'nombre' => 'C1', 'ponderacion' => 100, 'nota' => 6.2],
        ]),
        asistenciaPorComponente: [[
            'id_componente' => 2,
            'tipo' => 'Taller',
            'porcentaje' => 69.99,
            'total_clases' => 100,
            'umbral_exigido' => 70.0,
        ]],
        notaExamen: null,
    );

    expect($res['situacion'])->toBe(SituacionActa::REPROBADO_INASISTENCIA)
        ->and($res['pf'])->toBe(3.9);
});

// U12: Inasistencia con PP < 3.9
test('U12: inasistencia con PP menor a 3.9 conserva el PP como PF', function (): void {
    $svc = makeServicioCalculo();

    $res = $svc->evaluarSituacionEstudiante(
        datosComponente: makeComponenteUnico([
            ['id_actividad' => 1, 'nombre' => 'C1', 'ponderacion' => 100, 'nota' => 2.8],
        ]),
        asistenciaPorComponente: [[
            'id_componente' => 2,
            'tipo' => 'Taller',
            'porcentaje' => 50.0,
            'total_clases' => 10,
            'umbral_exigido' => 70.0,
        ]],
        notaExamen: null,
    );

    expect($res['situacion'])->toBe(SituacionActa::REPROBADO_INASISTENCIA)
        ->and($res['pf'])->toBe(2.8);
});

// U13: Fallback asistencia null (Cátedra 0% vs Taller 70%)
test('U13: aplica fallback 0% para Cátedra y 70% para Práctico cuando umbral es null', function (): void {
    $svc = makeServicioCalculo();
    $comp = makeComponenteUnico([
        ['id_actividad' => 1, 'nombre' => 'C1', 'ponderacion' => 100, 'nota' => 5.5],
    ]);

    $soloCatedra = $svc->evaluarSituacionEstudiante($comp, [[
        'id_componente' => 1,
        'tipo' => 'Cátedra',
        'presentes' => 2,
        'total_clases' => 10,
        'umbral_exigido' => null,
    ]], null);

    $conTaller = $svc->evaluarSituacionEstudiante($comp, [
        [
            'id_componente' => 1,
            'tipo' => 'Cátedra',
            'presentes' => 2,
            'total_clases' => 10,
            'umbral_exigido' => null,
        ],
        [
            'id_componente' => 2,
            'tipo' => 'Taller',
            'presentes' => 6,
            'total_clases' => 10,
            'umbral_exigido' => null,
        ],
    ], null);

    expect($soloCatedra['situacion'])->toBe(SituacionActa::EXIMIDO)
        ->and($conTaller['situacion'])->toBe(SituacionActa::REPROBADO_INASISTENCIA);
});

// U14: 0 clases en componente
test('U14: no reprueba por inasistencia ni divide por cero cuando hay 0 clases', function (): void {
    $svc = makeServicioCalculo();

    $res = $svc->evaluarSituacionEstudiante(
        datosComponente: makeComponenteUnico([
            ['id_actividad' => 1, 'nombre' => 'C1', 'ponderacion' => 100, 'nota' => 5.5],
        ]),
        asistenciaPorComponente: [[
            'id_componente' => 2,
            'tipo' => 'Taller',
            'presentes' => 0,
            'total_clases' => 0,
            'umbral_exigido' => 70.0,
        ]],
        notaExamen: null,
    );

    expect($res['situacion'])->toBe(SituacionActa::EXIMIDO)
        ->and($res['porcentaje_asistencia'])->toBeNull();
});

// U15: Múltiples componentes + pesos Sección IX
test('U15: pondera múltiples componentes correctamente para calcular PP', function (): void {
    $svc = makeServicioCalculo();

    $res = $svc->evaluarSituacionEstudiante(
        datosComponente: [
            [
                'id_componente' => 1,
                'tipo' => 'Cátedra',
                'peso_aplicado' => 70.0,
                'peso_normalizado' => 0.7,
                'actividades' => [
                    ['id_actividad' => 1, 'nombre' => 'C1', 'ponderacion' => 100, 'nota' => 5.0],
                ],
            ],
            [
                'id_componente' => 2,
                'tipo' => 'Taller',
                'peso_aplicado' => 30.0,
                'peso_normalizado' => 0.3,
                'actividades' => [
                    ['id_actividad' => 2, 'nombre' => 'T1', 'ponderacion' => 100, 'nota' => 6.0],
                ],
            ],
        ],
        asistenciaPorComponente: [],
        notaExamen: null,
        origenPesos: 'SECCION_IX',
    );

    expect($res['pp'])->toBe(5.3)
        ->and($res['situacion'])->toBe(SituacionActa::EXIMIDO);
});

// U16: Anulación no destructiva del examen (3 motivos)
test('U16: anula el examen sin borrar nota_examen en EXIMIDO, REPROBADO_NOTA y REPROBADO_INASISTENCIA', function (
    float $notaSumativa,
    float $asistenciaPct,
    SituacionActa $situacionEsperada,
    string $motivoEsperado,
): void {
    $svc = makeServicioCalculo();

    $res = $svc->evaluarSituacionEstudiante(
        datosComponente: makeComponenteUnico([
            ['id_actividad' => 1, 'nombre' => 'C1', 'ponderacion' => 100, 'nota' => $notaSumativa],
        ]),
        asistenciaPorComponente: [[
            'id_componente' => 2,
            'tipo' => 'Taller',
            'porcentaje' => $asistenciaPct,
            'total_clases' => 10,
            'umbral_exigido' => 70.0,
        ]],
        notaExamen: 5.0,
    );

    expect($res['situacion'])->toBe($situacionEsperada)
        ->and($res['nota_examen'])->toBe(5.0)
        ->and($res['examen_anulado'])->toBeTrue()
        ->and($res['motivo_anulacion_examen'])->toBe($motivoEsperado);
})->with([
    'EXIMIDO' => [5.5, 100.0, SituacionActa::EXIMIDO, CalculoActaCursoService::MOTIVO_ANULACION_EXIMIDO],
    'REPROBADO_NOTA' => [3.0, 100.0, SituacionActa::REPROBADO_NOTA, CalculoActaCursoService::MOTIVO_ANULACION_NOTA_MINIMA],
    'REPROBADO_INASISTENCIA' => [5.5, 60.0, SituacionActa::REPROBADO_INASISTENCIA, CalculoActaCursoService::MOTIVO_ANULACION_INASISTENCIA],
]);

// U17: ActaDigestBuilder determinismo (orden y formato numérico)
test('U17: ActaDigestBuilder genera el mismo SHA-256 independiente del orden y formato numérico', function (): void {
    $builder = new ActaDigestBuilder;

    $a = [
        'id_estudiante' => 10,
        'ins_id' => 1001,
        'pp' => 5,
        'np' => 5.0,
        'nota_examen' => null,
        'examen_anulado' => false,
        'asistencia' => 85,
        'pf' => '5.00',
        'situacion' => SituacionActa::EXIMIDO,
        'pendientes' => 0,
    ];
    $b = [
        'id_estudiante' => 20,
        'ins_id' => 1002,
        'pp' => '5.0',
        'np' => 5,
        'nota_examen' => 4.5,
        'examen_anulado' => false,
        'asistencia' => '85.00',
        'pf' => 4.9,
        'situacion' => 'APROBADO_EXAMEN',
        'pendientes' => 0,
    ];

    $hash1 = $builder->calcularHash([$a, $b]);
    $hash2 = $builder->calcularHash([
        [...$b, 'asistencia' => 85.0, 'pf' => '4.9'],
        [...$a, 'pp' => '5.0', 'np' => '5.0', 'asistencia' => '85.0', 'pf' => 5],
    ]);

    expect($hash1)->toHaveLength(64)
        ->and($hash1)->toBe($hash2);
});

// U18: ActaDigestBuilder filtrado RETIRADO y examen_anulado
test('U18: ActaDigestBuilder ignora RETIRADO y anula nota_examen_efectiva cuando examen_anulado es true', function (): void {
    $builder = new ActaDigestBuilder;

    $inscrito = [
        'id_estudiante' => 1,
        'estado_inscripcion' => 'INSCRITO',
        'pp' => 5.5,
        'np' => 5.5,
        'nota_examen' => 5.0,
        'examen_anulado' => true,
        'asistencia' => 100,
        'pf' => 5.5,
        'situacion' => SituacionActa::EXIMIDO,
        'pendientes' => 0,
    ];
    $retirado = [
        'id_estudiante' => 2,
        'estado_inscripcion' => 'RETIRADO',
        'pp' => 2.0,
        'np' => 2.0,
        'nota_examen' => null,
        'examen_anulado' => false,
        'asistencia' => 10,
        'pf' => 2.0,
        'situacion' => SituacionActa::REPROBADO_NOTA,
        'pendientes' => 0,
    ];

    $hashConRetirado = $builder->calcularHash([$inscrito, $retirado]);
    $hashSoloInscrito = $builder->calcularHash([
        [...$inscrito, 'nota_examen' => 6.8],
    ]);

    expect($hashConRetirado)->toBe($hashSoloInscrito);
});

// U19: ActaDigestBuilder sin inscritos
test('U19: ActaDigestBuilder maneja vector vacío retornando hash de []', function (): void {
    $builder = new ActaDigestBuilder;

    expect($builder->calcularHash([]))->toBe(hash('sha256', '[]'));
});
