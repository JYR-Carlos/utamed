<?php

use App\Models\Curso\Bibliografia;
use App\Models\Curso\Curso;
use App\Models\Curso\InscripcionCurso;
use App\Models\Curso\Programa;
use App\Models\Curso\Unidad;
use App\Models\Usuario\Docente;
use App\Models\Usuario\Rol;
use App\Models\Usuario\Usuario;
use App\Models\Usuario\UsuarioRolAsignacion;
use App\Services\ProgramaService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(DatabaseTransactions::class);

function crearSuperAdminBiblioteca(): Usuario
{
    $user = Usuario::factory()->create([
        'esta_activo' => true,
        'fecha_cambio_passhash' => now(),
        'fecha_verificacion_email' => now(),
    ]);

    Docente::create([
        'id_usuario' => $user->id_usuario,
        'grado' => 'Doctor',
        'titulo' => 'Profesor',
        'cargo' => 'Jornada Completa',
    ]);

    $rolSuperAdmin = Rol::firstOrCreate(
        ['nombre' => 'SuperAdmin'],
        ['creado_por' => $user->id_usuario]
    );

    UsuarioRolAsignacion::firstOrCreate(
        ['id_usuario' => $user->id_usuario, 'id_rol' => $rolSuperAdmin->id_rol, 'id_contexto' => 1],
        [
            'asignado_por' => $user->id_usuario,
            'fecha_inicio_planificada' => now()->subMinute(),
            'fecha_fin_planificada' => now()->addYears(100),
            'esta_activo' => true,
            'fue_eliminado' => false,
            'creado_por' => $user->id_usuario,
        ]
    );

    return $user->fresh();
}

test('biblioteca docente lee bibliografias desde la tabla bibliografia', function () {
    $programa = Programa::where('es_actual', true)->first();
    if (!$programa) {
        $this->markTestSkipped('No hay programas vigentes en la base de datos.');
    }

    $user = crearSuperAdminBiblioteca();
    $this->actingAs($user);

    $bib = Bibliografia::create([
        'uuid_bibliografia' => (string) Str::uuid(),
        'id_programa' => $programa->id_programa,
        'titulo' => 'Libro Desde Tabla Test',
        'autor' => 'Autor Tabla',
        'agno' => 2025,
        'es_bibliografia_uta' => false,
        'url' => 'https://example.com/libro',
        'agregado_por' => $user->id_usuario,
    ]);

    $response = $this->get(route('docente.cursos.biblioteca', $programa->id_curso));

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->component('docente/Biblioteca')
        ->where('bibliografias', fn ($items) => collect($items)->contains('uuid_bibliografia', $bib->uuid_bibliografia))
    );
});

test('docente autorizado puede agregar bibliografia desde biblioteca y sincroniza data_syllabus', function () {
    $programa = Programa::where('es_actual', true)->first();
    if (!$programa) {
        $this->markTestSkipped('No hay programas vigentes en la base de datos.');
    }

    $user = crearSuperAdminBiblioteca();
    $this->actingAs($user);

    $unidad = Unidad::where('id_curso', $programa->id_curso)->orderBy('num_unidad')->first();

    $response = $this->post(route('docente.cursos.biblioteca.store', $programa->id_curso), [
        'titulo' => 'Nueva Bibliografia Sincronizada',
        'autor' => 'Autor Nuevo',
        'editorial' => 'Editorial Test',
        'anio' => 2026,
        'es_bibliografia_uta' => false,
        'url' => 'https://example.com/recurso-nuevo',
        'id_unidad' => $unidad?->num_unidad,
    ]);

    $response->assertRedirect();
    $response->assertSessionHasNoErrors();

    $creada = Bibliografia::where('id_programa', $programa->id_programa)
        ->where('titulo', 'Nueva Bibliografia Sincronizada')
        ->first();

    expect($creada)->not->toBeNull();
    expect($creada->id_unidad)->toBe($unidad?->id_unidad);

    $programa->refresh();
    $raw = is_array($programa->data_syllabus)
        ? $programa->data_syllabus
        : json_decode((string) $programa->data_syllabus, true);

    $enSyllabus = collect($raw['secciones']['VIII']['contenido']['bibliografias'] ?? [])
        ->firstWhere('id_bibliografia', $creada->uuid_bibliografia);

    expect($enSyllabus)->not->toBeNull();
    expect($enSyllabus['titulo'])->toBe('Nueva Bibliografia Sincronizada');
    expect($enSyllabus['id_unidad'])->toBe($unidad?->num_unidad);
});

test('usuario sin permiso de edicion recibe 403 al agregar bibliografia', function () {
    $programa = Programa::where('es_actual', true)->first();
    if (!$programa) {
        $this->markTestSkipped('No hay programas vigentes en la base de datos.');
    }

    $sinPermiso = Usuario::factory()->create([
        'esta_activo' => true,
        'fecha_cambio_passhash' => now(),
        'fecha_verificacion_email' => now(),
    ]);
    Docente::create([
        'id_usuario' => $sinPermiso->id_usuario,
        'grado' => 'Magister',
        'titulo' => 'Profesor',
        'cargo' => 'Honorarios',
    ]);

    $curso = Curso::findOrFail($programa->id_curso);
    $permisoVer = \App\Models\Usuario\Permiso::where('slug', \App\Support\Permissions::CURSOS_VER->value)->firstOrFail();
    \App\Models\Usuario\UsuarioPermisoEspecial::create([
        'id_usuario' => $sinPermiso->id_usuario,
        'id_permiso' => $permisoVer->id_permiso,
        'id_contexto' => $curso->id_contexto,
        'esta_permitido' => true,
        'puede_delegar' => false,
        'esta_activo' => true,
        'fue_borrado' => false,
        'asignado_por' => $sinPermiso->id_usuario,
        'creado_por' => $sinPermiso->id_usuario,
        'fecha_inicio_planificada' => now()->subMinute(),
        'fecha_fin_planificada' => now()->addYear(),
    ]);
    $this->actingAs($sinPermiso->fresh());

    $response = $this->post(route('docente.cursos.biblioteca.store', $programa->id_curso), [
        'titulo' => 'Intento No Autorizado',
        'anio' => 2026,
        'es_bibliografia_uta' => true,
    ]);

    $response->assertForbidden();
});

test('docente sube PDF con tildes y tanto docente como alumno inscrito pueden verlo y descargarlo', function () {
    $disk = config('files.storage.disk', 'local_archives');
    Storage::fake($disk);

    $row = \Illuminate\Support\Facades\DB::selectOne("
        SELECT c.id_curso, ic.id_estudiante
        FROM curso.curso c
        JOIN curso.inscripcion_curso ic ON ic.id_curso = c.id_curso AND ic.estado_inscripcion = 'INSCRITO'
        ORDER BY (SELECT count(*) FROM curso.programa p WHERE p.id_curso = c.id_curso AND p.es_actual) DESC, c.id_curso
        LIMIT 1
    ");

    if (!$row) {
        $this->markTestSkipped('No hay cursos con alumnos inscritos.');
    }

    $docenteUser = crearSuperAdminBiblioteca();
    $this->actingAs($docenteUser);

    $programa = Programa::where('id_curso', $row->id_curso)->where('es_actual', true)->first();
    if (!$programa) {
        $idPrograma = \Illuminate\Support\Facades\DB::table('curso.programa')->insertGetId([
            'id_curso' => $row->id_curso,
            'version_programa' => '1',
            'estado' => 'APROBADO',
            'data_syllabus' => json_encode(['secciones' => ['VIII' => ['contenido' => ['bibliografias' => []]]]]),
            'creado_por' => $docenteUser->id_usuario,
            'es_actual' => true,
        ], 'id_programa');
        $programa = Programa::findOrFail($idPrograma);
    }

    $pdf = UploadedFile::fake()->createWithContent(
        'Guía Clínica Diseño.pdf',
        "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj\n%%EOF\n"
    );

    $upload = $this->postJson('/api/bibliografias/archivo', [
        'archivo' => $pdf,
        'id_curso' => $programa->id_curso,
        'id_programa' => $programa->id_programa,
    ])->assertOk();

    $uuidArchivo = $upload->json('uuid_archivo');

    $this->post(route('docente.cursos.biblioteca.store', $programa->id_curso), [
        'titulo' => 'Guía Clínica de Diseño',
        'autor' => 'Dr. Rodrigo',
        'anio' => 2026,
        'es_bibliografia_uta' => false,
        'uuid_archivo' => $uuidArchivo,
    ])->assertRedirect()->assertSessionHasNoErrors();

    $creada = Bibliografia::where('id_programa', $programa->id_programa)
        ->where('uuid_archivo', $uuidArchivo)
        ->first();

    expect($creada)->not->toBeNull()
        ->and($creada->uuid_bibliografia)->not->toBeNull();

    $programa->refresh();
    $raw = is_array($programa->data_syllabus)
        ? $programa->data_syllabus
        : json_decode((string) $programa->data_syllabus, true);
    $enSyllabus = collect($raw['secciones']['VIII']['contenido']['bibliografias'] ?? [])
        ->firstWhere('id_bibliografia', $creada->uuid_bibliografia);

    expect($enSyllabus)->not->toBeNull()
        ->and($enSyllabus['uuid_archivo'])->toBe($uuidArchivo);

    // Docente abre y descarga por uuid_bibliografia
    $respDocente = $this->actingAs($docenteUser)
        ->get("/api/bibliografias/{$creada->uuid_bibliografia}/archivo")
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    expect($respDocente->headers->get('Content-Disposition'))
        ->toContain('inline;')
        ->toContain('Guia Clinica Diseno.pdf');

    // Alumno inscrito abre y descarga por uuid_archivo (como lo enlaza ParsesSyllabus)
    $insc = InscripcionCurso::where('id_curso', $programa->id_curso)
        ->where('estado_inscripcion', 'INSCRITO')
        ->with('estudiante.usuario')
        ->firstOrFail();
    $alumno = $insc->estudiante->usuario;
    $alumno->forceFill(['fecha_cambio_passhash' => now()])->save();

    $this->actingAs($alumno)
        ->get("/api/bibliografias/{$uuidArchivo}/archivo")
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf')
        ->assertHeader('X-Content-Type-Options', 'nosniff');

    $this->actingAs($alumno)
        ->get("/api/bibliografias/{$uuidArchivo}/descarga")
        ->assertOk()
        ->assertHeader('X-Content-Type-Options', 'nosniff');
});

test('syncBibliografias elimina bibliografias retiradas incluso cuando se agregan nuevas', function () {
    $programa = Programa::where('es_actual', true)->first();
    if (!$programa) {
        $this->markTestSkipped('No hay programas vigentes en la base de datos.');
    }

    $user = crearSuperAdminBiblioteca();
    $this->actingAs($user);

    $antigua = Bibliografia::create([
        'id_programa' => $programa->id_programa,
        'titulo' => 'Bibliografia A Retirar',
        'autor' => 'Autor Viejo',
        'agno' => 2020,
        'es_bibliografia_uta' => true,
        'agregado_por' => $user->id_usuario,
    ]);

    expect($antigua->uuid_bibliografia)->not->toBeNull();

    ProgramaService::syncBibliografias($programa, [
        [
            'titulo' => 'Bibliografia Nueva Unica',
            'autor' => 'Autor Nuevo',
            'anio' => 2026,
            'es_bibliografia_uta' => true,
        ],
    ]);

    expect(Bibliografia::find($antigua->uuid_bibliografia))->toBeNull()
        ->and(Bibliografia::where('id_programa', $programa->id_programa)->where('titulo', 'Bibliografia Nueva Unica')->exists())->toBeTrue();
});
