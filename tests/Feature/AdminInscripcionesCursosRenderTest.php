<?php

/**
 * Un administrador que además tiene ficha docente usa la administración de
 * inscripciones igual que cualquier administrador. Antes la ficha lo desviaba
 * a páginas de docente que no existen (`docente/Inscripciones`,
 * `docente/CreateInscripcion`) y le recortaba la exportación a sus cursos.
 */

use App\Models\Curso\InscripcionCurso;
use App\Models\Usuario\Docente;
use App\Models\Usuario\Usuario;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Inertia\Testing\AssertableInertia as Assert;

uses(DatabaseTransactions::class);

function superadminConPerfilDocente(): Usuario
{
    $admin = Usuario::where('username', 'superadmin')->first();
    expect($admin)->not->toBeNull();

    $admin->fecha_cambio_passhash = now();
    $admin->fecha_verificacion_email = now();
    $admin->save();

    Docente::firstOrCreate(
        ['id_usuario' => $admin->id_usuario],
        ['grado' => 'Magíster', 'titulo' => 'Ingeniero', 'cargo' => 'Docente']
    );

    return $admin->fresh(['docente']);
}

test('admin con perfil docente renderiza admin/InscripcionesCursos en el listado de inscripciones', function () {
    $admin = superadminConPerfilDocente();

    expect($admin->docente)->not->toBeNull();

    $this->actingAs($admin)
        ->get('/admin/inscripciones_cursos')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/InscripcionesCursos')
            ->has('cursos.data')
            ->has('carreras')
        );
});

test('admin con perfil docente exporta la nómina completa de un curso que no dicta', function () {
    $admin = superadminConPerfilDocente();
    $idDocente = $admin->docente->id_docente;

    // Antes la ficha recortaba la exportación a los cursos del admin como
    // docente: de un curso ajeno salía un CSV sólo con el encabezado.
    $idCurso = InscripcionCurso::query()
        ->whereHas('curso', fn ($q) => $q
            ->where(fn ($t) => $t->whereNull('id_docente_titular')->orWhere('id_docente_titular', '!=', $idDocente))
            ->whereDoesntHave('componentes.docenteComponentes', fn ($d) => $d->where('id_docente', $idDocente)))
        ->value('id_curso') ?? test()->markTestSkipped('La BD no tiene inscripciones en cursos ajenos.');

    $csv = $this->actingAs($admin)
        ->get("/admin/inscripciones_cursos/export/csv?id_curso={$idCurso}")
        ->assertOk()
        ->streamedContent();

    $flujo = fopen('php://memory', 'r+');
    fwrite($flujo, $csv);
    rewind($flujo);
    $filas = 0;
    while (fgetcsv($flujo) !== false) {
        $filas++;
    }
    fclose($flujo);

    expect($filas - 1)->toBe(InscripcionCurso::where('id_curso', $idCurso)->count());
});

test('admin con perfil docente renderiza admin/CreateInscripcionCurso al crear inscripción', function () {
    $admin = superadminConPerfilDocente();

    expect($admin->docente)->not->toBeNull();

    $this->actingAs($admin)
        ->get('/admin/inscripciones_cursos/create')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/CreateInscripcionCurso')
            ->has('cursos')
            ->has('estudiantes')
        );
});
