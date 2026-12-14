<?php

/**
 * Subir un archivo a la Biblioteca del curso: sólo quien puede agregarle
 * recursos (el titular, o quien tenga delegada la sección VIII). El alumno
 * inscrito ve la Biblioteca y abre sus archivos, pero no sube nada; un alumno
 * de otro curso no los abre.
 */

use App\Models\Curso\Bibliografia;
use App\Models\Curso\Curso;
use App\Models\Curso\Programa;
use App\Models\Operaciones\Archivo;
use App\Models\Usuario\Permiso;
use App\Models\Usuario\Rol;
use App\Models\Usuario\Usuario;
use App\Models\Usuario\UsuarioPermisoEspecial;
use App\Models\Usuario\UsuarioRolAsignacion;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

uses(DatabaseTransactions::class);

beforeEach(function () {
    $this->disco = config('files.storage.disk', 'local_archives');
    Storage::fake($this->disco);
});

/** Un curso con titular y un alumno inscrito; si no tiene programa vigente, se le crea uno aprobado. */
function cursoConProgramaTitularYAlumno(): ?array
{
    $row = DB::selectOne("
        SELECT c.id_curso, d.id_usuario AS id_titular, e.id_usuario AS id_alumno
        FROM curso.curso c
        JOIN usuario.docente d ON d.id_docente = c.id_docente_titular
        JOIN curso.inscripcion_curso ic ON ic.id_curso = c.id_curso AND ic.estado_inscripcion = 'INSCRITO'
        JOIN usuario.estudiante e ON e.id_estudiante = ic.id_estudiante
        ORDER BY (SELECT count(*) FROM curso.programa p WHERE p.id_curso = c.id_curso AND p.es_actual) DESC, c.id_curso
        LIMIT 1
    ");

    if (!$row) {
        return null;
    }

    // Sin fecha de cambio de clave, el middleware manda a cambiarla.
    $usuarios = [];
    foreach (['titular' => $row->id_titular, 'alumno' => $row->id_alumno] as $rol => $id) {
        $usuarios[$rol] = Usuario::findOrFail($id);
        $usuarios[$rol]->forceFill(['fecha_cambio_passhash' => now()])->save();
    }

    $idPrograma = DB::table('curso.programa')->where('id_curso', $row->id_curso)->where('es_actual', true)->value('id_programa')
        ?? DB::table('curso.programa')->insertGetId([
            'id_curso'         => $row->id_curso,
            'version_programa' => '1',
            'estado'           => 'APROBADO',
            'data_syllabus'    => '{}',
            'creado_por'       => $row->id_titular,
            'es_actual'        => true,
        ], 'id_programa');

    return $usuarios + [
        'curso'    => Curso::findOrFail($row->id_curso),
        'programa' => Programa::findOrFail($idPrograma),
    ];
}

function pdfDeBiblioteca(string $nombre): UploadedFile
{
    return UploadedFile::fake()->createWithContent(
        $nombre,
        "%PDF-1.4\n1 0 obj<</Type/Catalog/Pages 2 0 R>>endobj 2 0 obj<</Type/Pages/Kids[3 0 R]/Count 1>>endobj "
        . "3 0 obj<</Type/Page/Parent 2 0 R/MediaBox[0 0 200 200]>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n",
    );
}

test('un alumno inscrito no sube archivos a la Biblioteca', function () {
    $f = cursoConProgramaTitularYAlumno() ?? $this->markTestSkipped('No hay un curso con programa y alumnos inscritos.');
    $antes = Archivo::count();

    $this->actingAs($f['alumno'])
        ->postJson('/api/bibliografias/archivo', [
            'archivo'  => pdfDeBiblioteca('del-alumno.pdf'),
            'id_curso' => $f['curso']->id_curso,
        ])
        ->assertForbidden();

    expect(Archivo::count())->toBe($antes)
        ->and(Storage::disk($this->disco)->allFiles())->toBeEmpty();
});

/** El titular sube «lectura.pdf» y lo deja en la Biblioteca del programa; devuelve su uuid. */
function lecturaEnLaBiblioteca($test, array $f): string
{
    $uuid = $test->actingAs($f['titular'])
        ->postJson('/api/bibliografias/archivo', [
            'archivo'     => pdfDeBiblioteca('lectura.pdf'),
            'id_curso'    => $f['curso']->id_curso,
            'id_programa' => $f['programa']->id_programa,
        ])
        ->assertOk()
        ->json('uuid_archivo');

    Bibliografia::create([
        'id_programa'         => $f['programa']->id_programa,
        'titulo'              => 'Lectura de la unidad',
        'autor'               => 'S/A',
        'agno'                => 2026,
        'es_bibliografia_uta' => false,
        'uuid_archivo'        => $uuid,
        'agregado_por'        => $f['titular']->id_usuario,
    ]);

    return $uuid;
}

test('el titular sube el archivo y el alumno inscrito lo abre y lo descarga', function () {
    $f = cursoConProgramaTitularYAlumno() ?? $this->markTestSkipped('No hay un curso con programa y alumnos inscritos.');

    $uuid = lecturaEnLaBiblioteca($this, $f);

    $this->actingAs($f['alumno'])
        ->get("/api/bibliografias/{$uuid}/archivo")
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');

    $this->actingAs($f['alumno'])
        ->get("/api/bibliografias/{$uuid}/descarga")
        ->assertOk()
        ->assertDownload('lectura.pdf');
});

test('un alumno que no está inscrito en el curso no abre ni descarga sus archivos', function () {
    $f = cursoConProgramaTitularYAlumno() ?? $this->markTestSkipped('No hay un curso con programa y alumnos inscritos.');

    $idAjeno = DB::table('usuario.estudiante as e')
        ->whereNotExists(fn ($q) => $q->from('curso.inscripcion_curso as ic')
            ->whereColumn('ic.id_estudiante', 'e.id_estudiante')
            ->where('ic.id_curso', $f['curso']->id_curso)
            ->where('ic.estado_inscripcion', 'INSCRITO'))
        ->whereNotExists(fn ($q) => $q->from('usuario.docente as d')->whereColumn('d.id_usuario', 'e.id_usuario'))
        ->value('e.id_usuario')
        ?? $this->markTestSkipped('No hay un alumno fuera de ese curso.');

    $ajeno = Usuario::findOrFail($idAjeno);
    $ajeno->forceFill(['fecha_cambio_passhash' => now()])->save();

    $uuid = lecturaEnLaBiblioteca($this, $f);

    $this->actingAs($ajeno)->get("/api/bibliografias/{$uuid}/archivo")->assertForbidden();
    $this->actingAs($ajeno)->get("/api/bibliografias/{$uuid}/descarga")->assertForbidden();
});

test('un alumno inscrito sin rol RelBAC en el contexto del curso igual puede abrir y descargar el PDF', function () {
    $f = cursoConProgramaTitularYAlumno() ?? $this->markTestSkipped('No hay un curso con programa y alumnos inscritos.');

    $uuid = $this->actingAs($f['titular'])
        ->postJson('/api/bibliografias/archivo', [
            'archivo'     => pdfDeBiblioteca('guia-inscrito.pdf'),
            'id_curso'    => $f['curso']->id_curso,
            'id_programa' => $f['programa']->id_programa,
        ])
        ->assertOk()
        ->json('uuid_archivo');

    Bibliografia::create([
        'id_programa'         => $f['programa']->id_programa,
        'titulo'              => 'Lectura para inscritos',
        'autor'               => 'S/A',
        'agno'                => 2026,
        'es_bibliografia_uta' => false,
        'uuid_archivo'        => $uuid,
        'agregado_por'        => $f['titular']->id_usuario,
    ]);

    // Revocar roles en contexto del curso/componentes del alumno para simular
    // inscripción sin asignación RelBAC en ese contexto
    $contextos = array_filter([
        $f['curso']->id_contexto,
        ...$f['curso']->componentes()->pluck('id_contexto')->all(),
    ]);
    DB::table('usuario.usuario_rol_asignacion')
        ->where('id_usuario', $f['alumno']->id_usuario)
        ->whereIn('id_contexto', $contextos)
        ->update(['esta_activo' => false]);

    $this->actingAs($f['alumno']->fresh())
        ->get("/api/bibliografias/{$uuid}/archivo")
        ->assertOk()
        ->assertHeader('Content-Type', 'application/pdf');

    $this->actingAs($f['alumno']->fresh())
        ->get("/api/bibliografias/{$uuid}/descarga")
        ->assertOk()
        ->assertDownload('guia-inscrito.pdf');
});

test('un docente colegiado con delegacion de modulo VIII puede subir archivos a la Biblioteca', function () {
    $f = cursoConProgramaTitularYAlumno() ?? $this->markTestSkipped('No hay un curso con programa y alumnos inscritos.');

    $colegiado = Usuario::factory()->create([
        'esta_activo' => true,
        'fecha_cambio_passhash' => now(),
        'fecha_verificacion_email' => now(),
    ]);

    $permisoMod8 = \App\Models\Usuario\Permiso::where('slug', \App\Support\Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_8->value)->first();
    if (!$permisoMod8 || !$f['curso']->id_contexto) {
        $this->markTestSkipped('Permiso modulo_8 o contexto de curso no disponible.');
    }

    \App\Models\Usuario\UsuarioPermisoEspecial::create([
        'id_usuario' => $colegiado->id_usuario,
        'id_permiso' => $permisoMod8->id_permiso,
        'id_contexto' => $f['curso']->id_contexto,
        'esta_permitido' => true,
        'puede_delegar' => false,
        'esta_activo' => true,
        'fue_borrado' => false,
        'asignado_por' => $f['titular']->id_usuario,
        'creado_por' => $f['titular']->id_usuario,
        'fecha_inicio_planificada' => now()->subMinute(),
        'fecha_fin_planificada' => now()->addYear(),
    ]);

    $this->actingAs($colegiado->fresh())
        ->postJson('/api/bibliografias/archivo', [
            'archivo'     => pdfDeBiblioteca('colegiado-mod8.pdf'),
            'id_curso'    => $f['curso']->id_curso,
            'id_programa' => $f['programa']->id_programa,
        ])
        ->assertOk()
        ->assertJsonPath('success', true);
});

/** Un alumno sin ficha docente que no está inscrito en el curso. */
function alumnoDeOtroCurso($test, Curso $curso): Usuario
{
    $id = DB::table('usuario.estudiante as e')
        ->whereNotExists(fn ($q) => $q->from('curso.inscripcion_curso as ic')
            ->whereColumn('ic.id_estudiante', 'e.id_estudiante')
            ->where('ic.id_curso', $curso->id_curso))
        ->whereNotExists(fn ($q) => $q->from('usuario.docente as d')->whereColumn('d.id_usuario', 'e.id_usuario'))
        ->value('e.id_usuario')
        ?? $test->markTestSkipped('No hay un alumno fuera de ese curso.');

    $alumno = Usuario::findOrFail($id);
    $alumno->forceFill(['fecha_cambio_passhash' => now()])->save();

    return $alumno;
}

function otorgarEnCurso(Usuario $user, Permissions $permiso, Curso $curso, int $actor): void
{
    UsuarioPermisoEspecial::create([
        'id_usuario'     => $user->id_usuario,
        'id_permiso'     => Permiso::where('slug', $permiso->value)->value('id_permiso'),
        'id_contexto'    => $curso->id_contexto,
        'esta_permitido' => true,
        'puede_delegar'  => false,
        'esta_activo'    => true,
        'fue_borrado'    => false,
        'fecha_inicio_planificada' => now()->subMinute(),
        'fecha_fin_planificada'    => now()->addYear(),
        'creado_por'     => $actor,
    ]);
}

test('un alumno que colabora en otro curso abre los archivos de su Biblioteca (Fase 2)', function () {
    $f = cursoConProgramaTitularYAlumno() ?? $this->markTestSkipped('No hay un curso con programa y alumnos inscritos.');
    $colaborador = alumnoDeOtroCurso($this, $f['curso']);
    $uuid = lecturaEnLaBiblioteca($this, $f);

    // Sin permisos en el curso, no.
    $this->actingAs($colaborador)->get("/api/bibliografias/{$uuid}/descarga")->assertForbidden();

    // Le delegan calificar (abre el curso en su portal) y leer el programa.
    otorgarEnCurso($colaborador, Permissions::ACTIVIDADES_EVALUAR, $f['curso'], $f['titular']->id_usuario);
    otorgarEnCurso($colaborador, Permissions::CURSOS_PROGRAMAS_VER_ULTIMO, $f['curso'], $f['titular']->id_usuario);

    $this->actingAs($colaborador->fresh())
        ->get("/api/bibliografias/{$uuid}/descarga")
        ->assertOk()
        ->assertDownload('lectura.pdf');
});

test('el rol Estudiante en el contexto global no abre la Biblioteca de cursos ajenos', function () {
    $f = cursoConProgramaTitularYAlumno() ?? $this->markTestSkipped('No hay un curso con programa y alumnos inscritos.');
    $alumno = alumnoDeOtroCurso($this, $f['curso']);
    $uuid = lecturaEnLaBiblioteca($this, $f);

    // Trae cursos:ver y cursos/programas:ver_ultimo en todos los cursos. Los
    // alumnos sembrados suelen tenerlo ya, y uno repetido choca con
    // `uq_no_solapar_roles`: sólo se crea si falta.
    $idRolEstudiante = Rol::where('nombre', 'Estudiante')->value('id_rol');
    $yaLoTiene = UsuarioRolAsignacion::where('id_usuario', $alumno->id_usuario)
        ->where('id_rol', $idRolEstudiante)
        ->where('id_contexto', 1)
        ->where('esta_activo', true)
        ->where('fue_eliminado', false)
        ->exists();

    if (!$yaLoTiene) {
        UsuarioRolAsignacion::create([
            'id_usuario'               => $alumno->id_usuario,
            'id_rol'                   => $idRolEstudiante,
            'id_contexto'              => 1,
            'asignado_por'             => $f['titular']->id_usuario,
            'fecha_inicio_planificada' => now()->subMinute(),
            'fecha_fin_planificada'    => now()->addYear(),
            'esta_activo'              => true,
            'creado_por'               => $f['titular']->id_usuario,
        ]);
    }

    $this->actingAs($alumno->fresh())->get("/api/bibliografias/{$uuid}/archivo")->assertForbidden();
    $this->actingAs($alumno->fresh())->get("/api/bibliografias/{$uuid}/descarga")->assertForbidden();
});
