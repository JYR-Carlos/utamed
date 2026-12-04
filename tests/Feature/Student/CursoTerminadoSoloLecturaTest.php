<?php

/**
 * PERM-11: el alumno conserva la lectura de sus cursos terminados.
 *
 * - APROBADO y REPROBADO abren la ficha, la actividad y «Mis cursos», pero de
 *   sólo lectura: no escriben en la agenda, no entregan ni retiran entregas y
 *   no envían mensajes del curso.
 * - RETIRADO, SUSPENDIDO y ANULADO no abren el curso ni lo ven listado.
 * - INSCRITO sigue escribiendo como siempre.
 */

use App\Enums\DB\TipoMensaje;
use App\Models\Agenda\Agenda;
use App\Models\Usuario\Usuario;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

uses(DatabaseTransactions::class);

/**
 * Alumno de rol Estudiante, integrante de un grupo visible de un curso que
 * cursa, con un mensaje propio en la agenda del grupo.
 *
 * @return array{usuario: Usuario, estudiante: int, grupo: int, curso: int, actividad: int, componente: int, titular: int, propio: Agenda}
 */
function fixtureCursoTerminado($test): array
{
    $row = DB::selectOne("
        SELECT g.id_actividad_asignada_grupo, g.id_actividad, co.id_componente, c.id_curso,
               e.id_usuario, e.id_estudiante, d.id_usuario AS id_usuario_titular
        FROM agenda.actividad_asignada_grupo g
        JOIN agenda.actividad a ON a.id_actividad = g.id_actividad
        JOIN curso.componente co ON co.id_componente = a.id_componente
        JOIN curso.curso c ON c.id_curso = co.id_curso
        JOIN usuario.docente d ON d.id_docente = c.id_docente_titular
        JOIN agenda.integrante_grupo ig ON ig.id_actividad_asignada_grupo = g.id_actividad_asignada_grupo
        JOIN usuario.estudiante e ON e.id_estudiante = ig.id_estudiante
        JOIN curso.inscripcion_curso ic ON ic.id_estudiante = e.id_estudiante AND ic.id_curso = c.id_curso
             AND ic.estado_inscripcion = 'INSCRITO'
        JOIN usuario.usuario_rol_asignacion ura ON ura.id_usuario = e.id_usuario
        JOIN usuario.rol r ON r.id_rol = ura.id_rol
        WHERE ura.esta_activo AND NOT ura.fue_eliminado AND r.nombre = 'Estudiante'
          AND a.visible = true
        ORDER BY g.id_actividad_asignada_grupo
        LIMIT 1
    ");
    if (!$row) {
        $test->markTestSkipped('No hay un grupo visible con un estudiante inscrito de rol Estudiante.');
    }

    $usuario = Usuario::findOrFail($row->id_usuario);
    $usuario->fecha_cambio_passhash = now();
    $usuario->save();

    return [
        'usuario' => $usuario,
        'estudiante' => (int) $row->id_estudiante,
        'grupo' => (int) $row->id_actividad_asignada_grupo,
        'curso' => (int) $row->id_curso,
        'actividad' => (int) $row->id_actividad,
        'componente' => (int) $row->id_componente,
        'titular' => (int) $row->id_usuario_titular,
        'propio' => Agenda::create([
            'fecha_envio' => now()->toDateTimeString(),
            'tipo_mensaje' => TipoMensaje::MENSAJE_AL_PROFESOR,
            'mensaje' => 'consulta del alumno (test PERM-11)',
            'id_usuario_emisor' => $row->id_usuario,
            'id_actividad_asignada_grupo' => $row->id_actividad_asignada_grupo,
        ]),
    ];
}

/** Cambia el estado sin pasar por el modelo: el hook de guardado no es lo que se prueba. */
function terminarInscripcion(array $f, string $estado): void
{
    DB::table('curso.inscripcion_curso')
        ->where('id_estudiante', $f['estudiante'])
        ->where('id_curso', $f['curso'])
        ->update(['estado_inscripcion' => $estado]);
}

function idsEnMisCursos($test, array $f): array
{
    $ids = [];
    $test->actingAs($f['usuario'])->get('/estudiante/cursos')
        ->assertOk()
        ->assertInertia(function (Assert $page) use (&$ids) {
            $ids = collect($page->toArray()['props']['cursos'])->pluck('estado_inscripcion', 'id_curso')->all();
        });

    return $ids;
}

test('con el curso aprobado el alumno lo lee: ficha, actividad y «Mis cursos», marcados de sólo lectura', function () {
    $f = fixtureCursoTerminado($this);
    terminarInscripcion($f, 'APROBADO');

    $this->actingAs($f['usuario'])->get("/estudiante/cursos/{$f['curso']}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('curso.solo_lectura', true));

    $this->actingAs($f['usuario'])->get("/estudiante/cursos/{$f['curso']}/actividad/{$f['actividad']}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('solo_lectura', true));

    expect(idsEnMisCursos($this, $f))->toHaveKey($f['curso'])
        ->and(idsEnMisCursos($this, $f)[$f['curso']])->toBe('APROBADO');

    // Marcar la agenda como leída es leer, no escribir.
    $this->actingAs($f['usuario'])
        ->post("/estudiante/grupos-asignados/{$f['grupo']}/agenda/leida")
        ->assertNoContent();
});

test('con el curso reprobado el alumno no escribe: ni agenda, ni entrega, ni retiro, ni mensaje', function () {
    $f = fixtureCursoTerminado($this);
    terminarInscripcion($f, 'REPROBADO');
    $agendaAntes = Agenda::where('id_actividad_asignada_grupo', $f['grupo'])->count();
    $mensajesAntes = DB::table('curso.mensaje')->where('id_componente', $f['componente'])->count();

    $this->actingAs($f['usuario'])
        ->post("/estudiante/grupos-asignados/{$f['grupo']}/agenda", ['tipo' => 'Consulta', 'mensaje' => 'hola'])
        ->assertForbidden();

    $pdf = UploadedFile::fake()->createWithContent('entrega.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
    $this->actingAs($f['usuario'])
        ->post("/estudiante/grupos-asignados/{$f['grupo']}/entregas", ['archivo' => $pdf])
        ->assertForbidden();

    $this->actingAs($f['usuario'])
        ->delete("/estudiante/grupos-asignados/{$f['grupo']}/entregas/{$f['propio']->id_agenda}")
        ->assertForbidden();

    $this->actingAs($f['usuario'])
        ->post("/estudiante/cursos/{$f['curso']}/mensajeria/componentes/{$f['componente']}/mensaje", [
            'mensaje' => 'hola',
            'id_usuario_receptor' => $f['titular'],
        ])
        ->assertForbidden();

    expect(Agenda::where('id_actividad_asignada_grupo', $f['grupo'])->count())->toBe($agendaAntes)
        ->and(DB::table('curso.mensaje')->where('id_componente', $f['componente'])->count())->toBe($mensajesAntes);
});

test('retirado, suspendido o anulado no abre el curso ni lo ve en «Mis cursos»', function (string $estado) {
    $f = fixtureCursoTerminado($this);
    terminarInscripcion($f, $estado);

    $this->actingAs($f['usuario'])->get("/estudiante/cursos/{$f['curso']}")->assertForbidden();
    $this->actingAs($f['usuario'])->get("/estudiante/cursos/{$f['curso']}/actividad/{$f['actividad']}")->assertForbidden();

    expect(idsEnMisCursos($this, $f))->not->toHaveKey($f['curso']);
})->with(['RETIRADO', 'SUSPENDIDO', 'ANULADO']);

test('mientras lo cursa, el alumno escribe en la agenda y la ficha no es de sólo lectura', function () {
    $f = fixtureCursoTerminado($this);

    $this->actingAs($f['usuario'])->get("/estudiante/cursos/{$f['curso']}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('curso.solo_lectura', false));

    $this->actingAs($f['usuario'])
        ->post("/estudiante/grupos-asignados/{$f['grupo']}/agenda", ['tipo' => 'Consulta', 'mensaje' => 'consulta (test PERM-11)'])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(Agenda::where('id_actividad_asignada_grupo', $f['grupo'])
        ->where('mensaje', 'consulta (test PERM-11)')->exists())->toBeTrue();
});
