<?php

/**
 * FIX-19: La pertenencia al bando docente (`es_de_docente`) en la agenda se
 * determina exclusivamente por el tipo de interacción, nunca por el perfil
 * global del usuario emisor.
 */

use App\Enums\DB\TipoMensaje;
use App\Models\Agenda\Agenda;
use App\Services\Docente\ConversacionDocenteService;
use Illuminate\Support\Facades\Auth;

test('Agenda::esTipoDeDocente identifica exactamente los tipos del equipo docente', function (TipoMensaje $tipo, bool $esperado) {
    expect(Agenda::esTipoDeDocente($tipo))->toBe($esperado)
        ->and(Agenda::esTipoDeDocente($tipo->value))->toBe($esperado);
})->with([
    'Feedback' => [TipoMensaje::FEEDBACK, true],
    'Evaluación' => [TipoMensaje::EVALUACIÓN, true],
    'Resolución de apelación' => [TipoMensaje::RESOLUCIÓN_DE_APELACIÓN, true],
    'Mensaje al profesor' => [TipoMensaje::MENSAJE_AL_PROFESOR, false],
    'Entrega de archivo' => [TipoMensaje::ENTREGA_DE_ARCHIVO, false],
    'Cancelación de entrega' => [TipoMensaje::CANCELACIÓN_DE_ENTREGA, false],
    'Cierre de actividad' => [TipoMensaje::CIERRE_DE_ACTIVIDAD, false],
    'Solicitud de apelación' => [TipoMensaje::SOLICITUD_DE_APELACIÓN, false],
]);

test('Agenda::esTipoDeDocente devuelve false para nulo o cadenas desconocidas', function () {
    expect(Agenda::esTipoDeDocente(null))->toBeFalse()
        ->and(Agenda::esTipoDeDocente(''))->toBeFalse()
        ->and(Agenda::esTipoDeDocente('Plazo vencido'))->toBeFalse();
});

test('ConversacionDocenteService::decorar deriva es_de_docente por tipo y es_propio con Auth::id()', function (TipoMensaje $tipo, bool $esperadoDocente) {
    Auth::shouldReceive('id')->andReturn(42);

    $service = new ConversacionDocenteService;
    $registro = (object) [
        'id_agenda' => 101,
        'fecha_envio' => '2026-10-10 12:00:00',
        'mensaje' => 'Texto de prueba',
        'tipo_registro' => $tipo->value,
        'emisor_nombre' => 'Docente Ejemplo',
        'emisor_id_usuario' => 42,
        'uuid_archivo_subido' => null,
        'id_evaluacion' => null,
    ];

    $decorado = $service->decorar($registro);

    expect($decorado['es_de_docente'])->toBe($esperadoDocente)
        ->and($decorado['es_propio'])->toBeTrue();
})->with([
    'Feedback' => [TipoMensaje::FEEDBACK, true],
    'Evaluación' => [TipoMensaje::EVALUACIÓN, true],
    'Resolución de apelación' => [TipoMensaje::RESOLUCIÓN_DE_APELACIÓN, true],
    'Mensaje al profesor' => [TipoMensaje::MENSAJE_AL_PROFESOR, false],
    'Entrega de archivo' => [TipoMensaje::ENTREGA_DE_ARCHIVO, false],
    'Cancelación de entrega' => [TipoMensaje::CANCELACIÓN_DE_ENTREGA, false],
    'Cierre de actividad' => [TipoMensaje::CIERRE_DE_ACTIVIDAD, false],
    'Solicitud de apelación' => [TipoMensaje::SOLICITUD_DE_APELACIÓN, false],
]);
