<?php

/**
 * FIX-19: Un estudiante inscrito en un curso que además tiene perfil Docente
 * (por ejemplo, imparte otra asignatura) no debe ver ni hacer ver sus mensajes
 * y entregas como `es_de_docente: true`.
 *
 * Verifica los tres orígenes backend del hilo y bitácora:
 * - Student\ActivityController::show
 * - App\Services\Student\BitacoraCursoEstudiante::compilar
 * - App\Services\Docente\ConversacionDocenteService::hiloCompletoGrupo
 */

use App\Enums\DB\TipoMensaje;
use App\Models\Agenda\Agenda;
use App\Models\Curso\Curso;
use App\Models\Operaciones\Archivo;
use App\Models\Usuario\Docente;
use App\Models\Usuario\Estudiante;
use App\Models\Usuario\Usuario;
use App\Services\Docente\ConversacionDocenteService;
use App\Services\Student\BitacoraCursoEstudiante;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

uses(DatabaseTransactions::class);

/**
 * @return array{
 *     curso: Curso,
 *     id_actividad: int,
 *     id_grupo: int,
 *     estudiante: Estudiante,
 *     usuario_estudiante: Usuario,
 *     usuario_docente: Usuario,
 *     agendas: array<string, Agenda>
 * }|null
 */
function fixtureDobleRolAgenda(): ?array
{
    $row = DB::selectOne("
        SELECT c.id_curso, a.id_actividad, g.id_actividad_asignada_grupo,
               e.id_estudiante, e.id_usuario AS id_usuario_estudiante,
               d.id_usuario AS id_usuario_docente
        FROM curso.curso c
        JOIN usuario.docente d ON d.id_docente = c.id_docente_titular
        JOIN curso.inscripcion_curso ic ON ic.id_curso = c.id_curso AND ic.estado_inscripcion = 'INSCRITO'
        JOIN usuario.estudiante e ON e.id_estudiante = ic.id_estudiante
        JOIN curso.componente comp ON comp.id_curso = c.id_curso
        JOIN agenda.actividad a ON a.id_componente = comp.id_componente
        JOIN agenda.actividad_asignada_grupo g ON g.id_actividad = a.id_actividad
        JOIN agenda.integrante_grupo ig ON ig.id_actividad_asignada_grupo = g.id_actividad_asignada_grupo
             AND ig.id_estudiante = e.id_estudiante
        WHERE a.visible = true
          AND e.id_usuario <> d.id_usuario
        ORDER BY a.id_actividad, g.id_actividad_asignada_grupo
        LIMIT 1
    ");

    if (!$row) {
        return null;
    }

    $usuarioEstudiante = Usuario::findOrFail($row->id_usuario_estudiante);
    $usuarioEstudiante->forceFill(['fecha_cambio_passhash' => now()])->save();

    // El estudiante también posee ficha de docente en el sistema (doble rol).
    Docente::firstOrCreate(['id_usuario' => $usuarioEstudiante->id_usuario]);

    $usuarioDocente = Usuario::findOrFail($row->id_usuario_docente);
    $usuarioDocente->forceFill(['fecha_cambio_passhash' => now()])->save();

    $uuidArchivo = (string) Str::uuid7();
    Archivo::create([
        'uuid_archivo' => $uuidArchivo,
        'ruta_fisica' => "archivos/test/fix19/{$uuidArchivo}.pdf",
        'nombre_original' => 'entrega-doble-rol.pdf',
        'extension' => 'pdf',
        'mime_type' => 'application/pdf',
        'peso_bytes' => 2048,
        'pendiente_de_borrado' => false,
    ]);

    $t0 = now();

    $crear = fn (int $emisor, TipoMensaje $tipo, string $texto, ?string $uuid, int $secOffset) => Agenda::create([
        'fecha_envio' => $t0->copy()->addSeconds($secOffset)->toDateTimeString(),
        'tipo_mensaje' => $tipo,
        'mensaje' => $texto,
        'uuid_archivo_subido' => $uuid,
        'id_usuario_emisor' => $emisor,
        'id_actividad_asignada_grupo' => $row->id_actividad_asignada_grupo,
    ]);

    // Interacciones emitidas por el estudiante con doble rol (bando estudiante)
    $agendas = [
        TipoMensaje::MENSAJE_AL_PROFESOR->value => $crear($usuarioEstudiante->id_usuario, TipoMensaje::MENSAJE_AL_PROFESOR, 'Consulta desde alumno doble rol', null, 1),
        TipoMensaje::ENTREGA_DE_ARCHIVO->value => $crear($usuarioEstudiante->id_usuario, TipoMensaje::ENTREGA_DE_ARCHIVO, 'Entrega de alumno doble rol', $uuidArchivo, 2),
        TipoMensaje::SOLICITUD_DE_APELACIÓN->value => $crear($usuarioEstudiante->id_usuario, TipoMensaje::SOLICITUD_DE_APELACIÓN, 'Apelación desde alumno doble rol', null, 3),
        // Interacciones emitidas por el docente del curso (bando docente)
        TipoMensaje::FEEDBACK->value => $crear($usuarioDocente->id_usuario, TipoMensaje::FEEDBACK, 'Feedback del docente', null, 4),
        TipoMensaje::EVALUACIÓN->value => $crear($usuarioDocente->id_usuario, TipoMensaje::EVALUACIÓN, 'Evaluación del docente', $uuidArchivo, 5),
        TipoMensaje::RESOLUCIÓN_DE_APELACIÓN->value => $crear($usuarioDocente->id_usuario, TipoMensaje::RESOLUCIÓN_DE_APELACIÓN, 'Resolución de apelación del docente', null, 6),
    ];

    return [
        'curso' => Curso::findOrFail($row->id_curso),
        'id_actividad' => (int) $row->id_actividad,
        'id_grupo' => (int) $row->id_actividad_asignada_grupo,
        'estudiante' => Estudiante::findOrFail($row->id_estudiante),
        'usuario_estudiante' => $usuarioEstudiante,
        'usuario_docente' => $usuarioDocente,
        'agendas' => $agendas,
    ];
}

test('ActivityController::show clasifica es_de_docente por tipo y no por perfil docente del alumno', function () {
    $f = fixtureDobleRolAgenda() ?? $this->markTestSkipped('Sin fixture de curso con estudiante y titular.');

    $response = $this->actingAs($f['usuario_estudiante'])
        ->get("/estudiante/cursos/{$f['curso']->id_curso}/actividad/{$f['id_actividad']}");

    $response->assertOk();
    $response->assertInertia(function (Assert $page) use ($f) {
        $page->component('student/Activities/Index');

        $porId = collect($page->toArray()['props']['listado_interacciones'])->keyBy('id_interaccion');
        $id = fn (TipoMensaje $t) => $f['agendas'][$t->value]->id_agenda;

        expect($porId[$id(TipoMensaje::MENSAJE_AL_PROFESOR)]['es_de_docente'])->toBeFalse()
            ->and($porId[$id(TipoMensaje::MENSAJE_AL_PROFESOR)]['es_propio'])->toBeTrue()
            ->and($porId[$id(TipoMensaje::ENTREGA_DE_ARCHIVO)]['es_de_docente'])->toBeFalse()
            ->and($porId[$id(TipoMensaje::ENTREGA_DE_ARCHIVO)]['es_propio'])->toBeTrue()
            ->and($porId[$id(TipoMensaje::SOLICITUD_DE_APELACIÓN)]['es_de_docente'])->toBeFalse()
            ->and($porId[$id(TipoMensaje::FEEDBACK)]['es_de_docente'])->toBeTrue()
            ->and($porId[$id(TipoMensaje::EVALUACIÓN)]['es_de_docente'])->toBeTrue()
            ->and($porId[$id(TipoMensaje::RESOLUCIÓN_DE_APELACIÓN)]['es_de_docente'])->toBeTrue();
    });
});

test('BitacoraCursoEstudiante clasifica es_de_docente por tipo y no por perfil docente del alumno', function () {
    $f = fixtureDobleRolAgenda() ?? $this->markTestSkipped('Sin fixture de curso con estudiante y titular.');

    $bitacora = app(BitacoraCursoEstudiante::class)->compilar($f['curso'], $f['estudiante']);
    $porId = collect($bitacora['entradas'])
        ->filter(fn (array $e) => $e['id_agenda'] !== null)
        ->keyBy('id_agenda');
    $id = fn (TipoMensaje $t) => $f['agendas'][$t->value]->id_agenda;

    expect($porId[$id(TipoMensaje::MENSAJE_AL_PROFESOR)]['es_de_docente'])->toBeFalse()
        ->and($porId[$id(TipoMensaje::ENTREGA_DE_ARCHIVO)]['es_de_docente'])->toBeFalse()
        ->and($porId[$id(TipoMensaje::SOLICITUD_DE_APELACIÓN)]['es_de_docente'])->toBeFalse()
        ->and($porId[$id(TipoMensaje::FEEDBACK)]['es_de_docente'])->toBeTrue()
        ->and($porId[$id(TipoMensaje::EVALUACIÓN)]['es_de_docente'])->toBeTrue()
        ->and($porId[$id(TipoMensaje::RESOLUCIÓN_DE_APELACIÓN)]['es_de_docente'])->toBeTrue();
});

test('ConversacionDocenteService clasifica es_de_docente por tipo y marca es_propio para el docente autenticado', function () {
    $f = fixtureDobleRolAgenda() ?? $this->markTestSkipped('Sin fixture de curso con estudiante y titular.');

    $this->actingAs($f['usuario_docente']);
    $porId = app(ConversacionDocenteService::class)->hiloCompletoGrupo($f['id_grupo'])->keyBy('id_interaccion');
    $id = fn (TipoMensaje $t) => $f['agendas'][$t->value]->id_agenda;

    expect($porId[$id(TipoMensaje::MENSAJE_AL_PROFESOR)]['es_de_docente'])->toBeFalse()
        ->and($porId[$id(TipoMensaje::MENSAJE_AL_PROFESOR)]['es_propio'])->toBeFalse()
        ->and($porId[$id(TipoMensaje::ENTREGA_DE_ARCHIVO)]['es_de_docente'])->toBeFalse()
        ->and($porId[$id(TipoMensaje::ENTREGA_DE_ARCHIVO)]['es_propio'])->toBeFalse()
        ->and($porId[$id(TipoMensaje::SOLICITUD_DE_APELACIÓN)]['es_de_docente'])->toBeFalse()
        ->and($porId[$id(TipoMensaje::FEEDBACK)]['es_de_docente'])->toBeTrue()
        ->and($porId[$id(TipoMensaje::FEEDBACK)]['es_propio'])->toBeTrue()
        ->and($porId[$id(TipoMensaje::EVALUACIÓN)]['es_de_docente'])->toBeTrue()
        ->and($porId[$id(TipoMensaje::EVALUACIÓN)]['es_propio'])->toBeTrue()
        ->and($porId[$id(TipoMensaje::RESOLUCIÓN_DE_APELACIÓN)]['es_de_docente'])->toBeTrue()
        ->and($porId[$id(TipoMensaje::RESOLUCIÓN_DE_APELACIÓN)]['es_propio'])->toBeTrue();
});
