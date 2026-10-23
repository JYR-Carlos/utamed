<?php

use App\Models\Curso\Curso;
use App\Models\Curso\Programa;
use App\Models\Usuario\Permiso;
use App\Models\Usuario\Rol;
use App\Models\Usuario\Usuario;
use App\Models\Usuario\UsuarioPermisoEspecial;
use App\Models\Usuario\UsuarioRolAsignacion;
use App\Services\ProgramaService;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * SEC-01 — Un syllabus aprobado está sellado: no se edita, no se versiona, no
 * se rechaza ni se elimina, sea cual sea el rol (decisión 2026-10-21). PUBLICADO
 * cuenta igual que APROBADO.
 *
 * Antes el titular podía reabrirlo con una versión nueva que volvía a revisión,
 * y el administrador y la jefatura podían «revocar la aprobación» devolviéndolo
 * a BORRADOR. Los intentos forzados responden 422 con el motivo.
 */
uses(DatabaseTransactions::class);

/** El programa del fixture, ya sellado (los seeders lo siembran así). */
function programaSellado(object $f, Usuario $autor, string $estado = 'APROBADO'): Programa
{
    return ProgramaService::generateProgramaWithSyllabus(
        Curso::findOrFail($f->id_curso),
        $autor,
        [
            'tipo_syllabus' => 'COMPLETO',
            'secciones' => seccionesMinimas('COMPLETO', $f->asignatura),
            'estado' => $estado,
        ],
    );
}

function esElMismoPrograma(Programa $sellado): void
{
    $vigente = programaVigente($sellado->id_curso);

    expect($vigente->id_programa)->toBe($sellado->id_programa)
        ->and($vigente->estado)->toBe($sellado->estado)
        ->and($vigente->version_programa)->toBe(1);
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

    $this->superadmin = Usuario::where('username', 'superadmin')->firstOrFail();
    $this->superadmin->fecha_cambio_passhash = now();
    $this->superadmin->save();
});

it('el titular no reabre, no versiona ni elimina un syllabus sellado', function (string $estado) {
    $programa = programaSellado($this->f, $this->titular, $estado);
    $curso = $this->f->id_curso;

    $this->actingAs($this->titular)
        ->get("/docente/cursos/{$curso}/programa/editar")
        ->assertRedirect(route('docente.cursos.programa.show', $curso))
        ->assertSessionHas('error', Programa::MENSAJE_SELLADO);

    $this->actingAs($this->titular)
        ->postJson("/docente/cursos/{$curso}/programa", [
            'syllabus_type' => 'complete',
            'secciones' => seccionesMinimas('COMPLETO', $this->f->asignatura),
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['programa' => Programa::MENSAJE_SELLADO]);

    $this->actingAs($this->titular)
        ->delete("/docente/cursos/{$curso}/programa")
        ->assertForbidden();

    $this->actingAs($this->titular)
        ->get("/docente/cursos/{$curso}/programa")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('canEdit', false)
            ->where('canDelete', false)
        );

    esElMismoPrograma($programa);
})->with(['APROBADO', 'PUBLICADO']);

it('tampoco el superadmin: ni editar, ni guardar, ni rechazar, ni aprobar, ni instanciar', function () {
    $programa = programaSellado($this->f, $this->titular);
    $curso = $this->f->id_curso;
    $admin = $this->superadmin;

    foreach (['update', 'delete', 'approve', 'reject'] as $accion) {
        expect($admin->can($accion, $programa))->toBeFalse("superadmin puede '{$accion}'");
    }

    $this->actingAs($admin)
        ->get("/admin/cursos/{$curso}/programa/editar")
        ->assertRedirect(route('admin.cursos.programa.revisar', $curso))
        ->assertSessionHas('error', Programa::MENSAJE_SELLADO);

    $this->actingAs($admin)
        ->postJson("/admin/cursos/{$curso}/programa", [
            'syllabus_type' => 'complete',
            'secciones' => seccionesMinimas('COMPLETO', $this->f->asignatura),
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('programa');

    $this->actingAs($admin)
        ->putJson("/admin/cursos/{$curso}/programa/rechazar", ['razon_rechazo' => 'Intento forzado'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['programa' => Programa::MENSAJE_SELLADO]);

    $this->actingAs($admin)
        ->putJson("/admin/cursos/{$curso}/programa/aprobar")
        ->assertForbidden();

    $this->actingAs($admin)
        ->post("/admin/cursos/{$curso}/programa/instanciar", ['tipo_syllabus' => 'BASICO'])
        ->assertSessionHasErrors(['error' => Programa::MENSAJE_SELLADO]);

    $this->actingAs($admin)
        ->get("/admin/cursos/{$curso}/programa/revisar")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('canEdit', false)
            ->where('canApprove', false)
            ->where('canDelete', false)
        );

    esElMismoPrograma($programa);
});

it('la jefatura de carrera no devuelve a borrador un syllabus aprobado', function () {
    $programa = programaSellado($this->f, $this->titular);

    // El titular pasa a ser también Jefe de Carrera de la carrera del curso.
    $carrera = DB::selectOne("
        SELECT ca.id_contexto
        FROM curso.curso c
        JOIN administrativo.asignacion_plan ap ON ap.id_asignacion_plan = c.id_asignacion_plan
        JOIN administrativo.plan p ON p.id_plan = ap.id_plan
        JOIN administrativo.carrera ca ON ca.id_carrera = p.id_carrera
        WHERE c.id_curso = ?
    ", [$this->f->id_curso]);

    UsuarioRolAsignacion::create([
        'id_usuario' => $this->titular->id_usuario,
        'id_contexto' => $carrera->id_contexto,
        'id_rol' => Rol::where('nombre', 'Jefe de Carrera')->value('id_rol'),
        'asignado_por' => $this->superadmin->id_usuario,
        'creado_por' => $this->superadmin->id_usuario,
        // Postgres congela NOW() al inicio de la transacción del test.
        'fecha_inicio_planificada' => now()->subMinute(),
        'fecha_fin_planificada' => now()->addYear(),
        'esta_activo' => true,
        'fue_eliminado' => false,
    ]);

    $this->actingAs($this->titular)
        ->postJson("/docente/jefe-carrera/programas/{$programa->id_programa}/rechazar", ['notas' => 'Intento forzado'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['programa' => Programa::MENSAJE_SELLADO]);

    esElMismoPrograma($programa);
});

it('el servicio no versiona, no instancia ni cambia el estado de un sellado', function () {
    $programa = programaSellado($this->f, $this->titular);
    $curso = Curso::findOrFail($this->f->id_curso);

    expect(fn () => ProgramaService::generateProgramaWithSyllabus($curso, $this->titular, ['tipo_syllabus' => 'COMPLETO']))
        ->toThrow(ValidationException::class, Programa::MENSAJE_SELLADO);
    expect(fn () => ProgramaService::instantiate($curso, $this->superadmin, 'BASICO'))
        ->toThrow(ValidationException::class, Programa::MENSAJE_SELLADO);
    expect(fn () => ProgramaService::changeStatus($programa, 'BORRADOR'))
        ->toThrow(ValidationException::class, Programa::MENSAJE_SELLADO);

    esElMismoPrograma($programa);
});

it('quien sólo tiene un módulo delegado tampoco reabre un syllabus aprobado', function () {
    // Desde la fase 2 de permisos, `update` acepta a cualquiera con un módulo
    // del syllabus delegado en el curso, y guardar con programa vigente sólo
    // pide `update`: sin el sello, un colaborador reabría el aprobado.
    $curso = Curso::findOrFail($this->f->id_curso);
    $programa = ProgramaService::generateProgramaWithSyllabus($curso, $this->titular, [
        'tipo_syllabus' => 'COMPLETO',
        'secciones' => seccionesMinimas('COMPLETO', $this->f->asignatura),
        'estado' => 'BORRADOR',
    ]);

    $delegado = Usuario::factory()->create([
        'esta_activo' => true,
        'fecha_cambio_passhash' => now(),
        'fecha_verificacion_email' => now(),
    ]);
    UsuarioPermisoEspecial::create([
        'id_usuario' => $delegado->id_usuario,
        'id_permiso' => Permiso::where('slug', Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_1->value)->value('id_permiso'),
        'id_contexto' => $curso->id_contexto,
        'esta_permitido' => true,
        'puede_delegar' => false,
        'esta_activo' => true,
        'fue_borrado' => false,
        'asignado_por' => $this->titular->id_usuario,
        'creado_por' => $this->titular->id_usuario,
        'fecha_inicio_planificada' => now()->subMinute(),
        'fecha_fin_planificada' => now()->addYear(),
    ]);
    $delegado = $delegado->fresh();

    // Control: con el programa abierto, el módulo delegado basta para escribir.
    expect($delegado->can('update', $programa))->toBeTrue();

    $programa->update(['estado' => 'APROBADO']);
    $programa = $programa->fresh();

    expect($delegado->can('update', $programa))->toBeFalse();

    $this->actingAs($delegado)
        ->get("/docente/cursos/{$curso->id_curso}/programa/editar")
        ->assertRedirect(route('docente.cursos.programa.show', $curso->id_curso))
        ->assertSessionHas('error', Programa::MENSAJE_SELLADO);

    $this->actingAs($delegado)
        ->postJson("/docente/cursos/{$curso->id_curso}/programa", [
            'syllabus_type' => 'complete',
            'secciones' => ['I' => seccionesMinimas('COMPLETO', $this->f->asignatura)['I']],
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['programa' => Programa::MENSAJE_SELLADO]);

    esElMismoPrograma($programa);
});
