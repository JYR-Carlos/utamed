<?php

use App\Models\Curso\Curso;
use App\Models\Usuario\Usuario;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * FIX-11 — El titular escribe su syllabus sin que el admin lo instancie, y
 * guardar desde el asistente nunca adelanta el flujo.
 *
 * Antes `store` fijaba el estado por tipo: el primer «Guardar borrador» de un
 * BASICO lo dejaba en BASICO_COMPLETO (visible para los estudiantes) y el de
 * un COMPLETO en COMPLETO (en la cola de revisión de la jefatura). Completar el
 * básico y enviar a revisión sólo ocurren desde el visor.
 *
 * Los fixtures se descubren desde la base sembrada: un curso cuyo titular
 * tiene el rol «Docente Titular» en el contexto del curso y que aún no tiene
 * programa (`fixtureTitularSinPrograma()` y el resto de ayudantes, en
 * tests/Pest.php).
 */
uses(DatabaseTransactions::class);

/** Mismo criterio que la cola de jefatura y `pendientes_revision` del dashboard. */
function enColaDeRevision(int $idCurso): bool
{
    return Curso::whereKey($idCurso)
        ->whereHas('programas', fn ($q) => $q->where('es_actual', true)->where('estado', 'COMPLETO'))
        ->exists();
}

beforeEach(function () {
    $f = fixtureTitularSinPrograma();

    if ($f === null) {
        test()->markTestSkipped('La base no tiene un curso sin programa cuyo titular tenga el rol en su contexto.');
    }

    $this->f = $f;
    $this->titular = Usuario::findOrFail($f->id_usuario);
    $this->titular->fecha_cambio_passhash = now();
    $this->titular->save();

    $this->guardar = fn (string $tipo) => $this->actingAs($this->titular)->postJson(
        "/docente/cursos/{$f->id_curso}/programa",
        [
            'syllabus_type' => $tipo === 'BASICO' ? 'simplified' : 'complete',
            'secciones' => seccionesMinimas($tipo, $f->asignatura),
        ]
    );
});

it('abre el asistente sin programa previo, con los datos de la asignatura', function (string $tipo) {
    $this->actingAs($this->titular)
        ->get("/docente/cursos/{$this->f->id_curso}/programa/editar?tipo={$tipo}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('docente/SyllabusWizard')
            ->where('programa', null)
            ->where('tipoSyllabus', $tipo)
            ->where('curso.asignatura_nombre', $this->f->asignatura)
            ->where('seccionesEditables', fn ($s) => collect($s)->contains('I'))
        );
})->with(['BASICO', 'COMPLETO']);

it('el primer guardado crea la versión 1 en BORRADOR y no entra a revisión', function (string $tipo) {
    ($this->guardar)($tipo)
        ->assertOk()
        ->assertJsonPath('programa.estado', 'BORRADOR')
        ->assertJsonPath('programa.version_programa', 1);

    $programa = programaVigente($this->f->id_curso);

    expect($programa->estado)->toBe('BORRADOR')
        ->and($programa->version_programa)->toBe(1)
        ->and($programa->getTipoSyllabus())->toBe($tipo)
        ->and(enColaDeRevision($this->f->id_curso))->toBeFalse();
})->with(['BASICO', 'COMPLETO']);

it('completar el básico y enviar a revisión ocurren sólo desde el visor', function () {
    $curso = $this->f->id_curso;

    ($this->guardar)('BASICO')->assertOk();

    $this->put("/docente/cursos/{$curso}/programa/completar-basico")->assertRedirect();
    expect(programaVigente($curso)->estado)->toBe('BASICO_COMPLETO');

    // Volver a guardar el básico entregado no lo retrocede ni lo adelanta.
    ($this->guardar)('BASICO')->assertOk()->assertJsonPath('programa.estado', 'BASICO_COMPLETO');

    // «Completar syllabus»: guardar las secciones del COMPLETO tampoco lo envía.
    ($this->guardar)('COMPLETO')->assertOk()->assertJsonPath('programa.estado', 'BASICO_COMPLETO');
    expect(enColaDeRevision($curso))->toBeFalse();

    $this->put("/docente/cursos/{$curso}/programa/enviar")->assertRedirect();

    $programa = programaVigente($curso);
    expect($programa->estado)->toBe('COMPLETO')
        ->and($programa->version_programa)->toBe(3)
        ->and(enColaDeRevision($curso))->toBeTrue();
});

it('el docente de un componente sin permiso para crear recibe 403', function () {
    $curso = $this->f->id_curso;

    $docente = DB::selectOne("
        SELECT d.id_docente, d.id_usuario
        FROM usuario.docente d
        JOIN usuario.usuario_rol_asignacion ura ON ura.id_usuario = d.id_usuario
        JOIN usuario.rol r ON r.id_rol = ura.id_rol
        WHERE ura.esta_activo AND NOT ura.fue_eliminado
          AND r.nombre IN ('Docente Titular', 'Docente Titular Restringido', 'Docente Componente')
          AND d.id_usuario <> ?
        ORDER BY d.id_docente
        LIMIT 1
    ", [$this->f->id_usuario]);

    if (!$docente) {
        $this->markTestSkipped('La base no tiene otro docente con rol docente.');
    }

    $componente = DB::table('curso.componente')->where('id_curso', $curso)->min('id_componente');

    if (!$componente) {
        $this->markTestSkipped('El curso del fixture no tiene componentes.');
    }

    DB::table('curso.docente_componente')->insert([
        'es_titular' => false,
        'id_docente' => $docente->id_docente,
        'id_componente' => $componente,
    ]);

    $usuario = Usuario::findOrFail($docente->id_usuario);
    $usuario->fecha_cambio_passhash = now();
    $usuario->save();

    expect($usuario->hasPermissionFor(\App\Support\Permissions::CURSOS_PROGRAMAS_AGREGAR, Curso::findOrFail($curso)))
        ->toBeFalse();

    $this->actingAs($usuario)
        ->get("/docente/cursos/{$curso}/programa/editar?tipo=BASICO")
        ->assertForbidden();

    $this->actingAs($usuario)
        ->postJson("/docente/cursos/{$curso}/programa", [
            'syllabus_type' => 'simplified',
            'secciones' => seccionesMinimas('BASICO', $this->f->asignatura),
        ])
        ->assertForbidden();

    expect(programaVigente($curso))->toBeNull();

    // Con el borrador del titular ya guardado, tampoco lo entrega ni lo envía.
    ($this->guardar)('BASICO')->assertOk();

    $this->actingAs($usuario)->put("/docente/cursos/{$curso}/programa/completar-basico")->assertForbidden();
    $this->actingAs($usuario)->put("/docente/cursos/{$curso}/programa/enviar")->assertForbidden();

    expect(programaVigente($curso)->estado)->toBe('BORRADOR');
});
