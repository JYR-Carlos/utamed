<?php

namespace Tests\Feature\Permissions;

use App\Http\Middleware\ForcePasswordChange;
use App\Models\Administrativo\AsignacionPlan;
use App\Models\Agenda\Actividad;
use App\Models\Curso\Componente;
use App\Models\Curso\Curso;
use App\Models\Curso\DocenteComponente;
use App\Models\Curso\InscripcionComponente;
use App\Models\Curso\InscripcionCurso;
use App\Models\Curso\TipoComponente;
use App\Models\Curso\Unidad;
use App\Models\Usuario\Docente;
use App\Models\Usuario\Estudiante;
use App\Models\Usuario\Permiso;
use App\Models\Usuario\Rol;
use App\Models\Usuario\Usuario;
use App\Models\Usuario\UsuarioPermisoEspecial;
use App\Models\Usuario\UsuarioRolAsignacion;
use App\Services\Authorization\RolesPermissionsConfigSyncService;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * PERM-10: el curso es una casa y cada sección una habitación. Un permiso en
 * el curso deja entrar, pero sólo a las secciones (y a los datos y botones)
 * que corresponden a ese permiso.
 *
 * Los roles salen del catálogo de scripts/roles_config.php (el que deja la
 * migración 25), no de lo que tenga la base local.
 */
class SeccionesCursoTest extends TestCase
{
    use DatabaseTransactions;

    private Usuario $titular;
    private Docente $docenteTitular;

    private Curso $curso;
    private Componente $componente;
    private Actividad $actividad;
    private Estudiante $alumno;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->withoutMiddleware(ForcePasswordChange::class);
        app(RolesPermissionsConfigSyncService::class)
            ->syncAll(['Docente Titular', 'Docente Componente', 'Docente Componente Colegiado', 'Ayudante']);

        $this->titular = $this->usuario();
        $this->docenteTitular = Docente::factory()->create(['id_usuario' => $this->titular->id_usuario]);

        $this->curso = Curso::create([
            'id_asignacion_plan' => AsignacionPlan::firstOrFail()->id_asignacion_plan,
            'id_docente_titular' => $this->docenteTitular->id_docente,
            'cod_curso' => random_int(800000, 899999),
            'nombre' => 'Curso Secciones',
            'fecha_inicio' => now()->toDateString(),
            'fecha_fin' => now()->addMonths(6)->toDateString(),
            'semestre_real' => 1,
            'agno_real' => 2099,
            'indice_grupo' => 1,
            'estado_interno' => 'ABIERTO',
            'es_plantilla' => false,
        ]);
        $this->curso->refresh();

        $this->componente = Componente::create([
            'id_curso' => $this->curso->id_curso,
            'id_tipo_componente' => TipoComponente::firstOrCreate(['tipo' => 'Cátedra'])->id_tipo_componente,
            'total_alumnos' => 30,
            'genera_acta' => true,
            'porcentaje_aprobacion' => 100,
            'aprobacion_obligatoria' => true,
            'porcentaje_asistencia_obligatoria' => 75,
        ]);
        $this->componente->refresh();

        DocenteComponente::create([
            'id_componente' => $this->componente->id_componente,
            'id_docente' => $this->docenteTitular->id_docente,
            'es_titular' => true,
        ]);
        // Como la migración 25: titular del curso y, por dictar el componente
        // como su titular, Docente Componente en él.
        $this->asignarRol($this->titular, 'Docente Titular', $this->curso->id_contexto);
        $this->asignarRol($this->titular, 'Docente Componente', $this->componente->id_contexto);

        $unidad = Unidad::create([
            'id_curso' => $this->curso->id_curso,
            'nombre' => 'Unidad Secciones',
            'num_unidad' => 1,
            'es_plantilla' => false,
        ]);
        $this->actividad = Actividad::create([
            'id_componente' => $this->componente->id_componente,
            'id_unidad' => $unidad->id_unidad,
            'nombre' => 'Control Secciones',
            'ponderacion' => 20,
            'tipo_actividad' => 'SUMATIVA',
            'tipo_entrega' => 'SIN_ENTREGA',
            'es_grupal' => false,
            'nro_dias_adicionales_para_bloqueo' => 0,
        ]);
        $this->actividad->refresh();

        // Un alumno en la nómina, para ver qué datos suyos viajan.
        $usuarioAlumno = $this->usuario();
        $this->alumno = Estudiante::factory()->create(['id_usuario' => $usuarioAlumno->id_usuario]);
        InscripcionCurso::create([
            'id_curso' => $this->curso->id_curso,
            'id_estudiante' => $this->alumno->id_estudiante,
            'cod_inscripcion_intranet' => random_int(100000, 999999),
            'estado_inscripcion' => 'INSCRITO',
            'fecha_inscripcion' => now(),
            'es_manual' => true,
        ]);
        InscripcionComponente::firstOrCreate([
            'id_componente' => $this->componente->id_componente,
            'id_estudiante' => $this->alumno->id_estudiante,
        ]);
    }

    public function test_quien_solo_califica_entra_por_actividades_y_no_ve_lo_demas(): void
    {
        $delegado = $this->usuario();
        $this->otorgar($delegado, Permissions::ACTIVIDADES_EVALUAR, $this->componente->id_contexto);

        // La puerta del curso lo lleva a su habitación.
        $this->actingAs($delegado)->get(route('docente.cursos.show', $this->curso))
            ->assertRedirect("/docente/cursos/{$this->curso->id_curso}/actividades");

        // Evaluar también arma grupos (capacidadesEnActividad), así que de
        // Gestión le queda la tarjeta Grupos y nada más.
        $this->actingAs($delegado)->get(route('docente.cursos.actividades.index', $this->curso))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('secciones_curso', ['actividades', 'gestion']));

        $this->actingAs($delegado)
            ->get(route('docente.cursos.actividades.evaluacion', [$this->curso, $this->actividad]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('actividad.puede.evaluar', true));

        $this->actingAs($delegado)->get(route('docente.cursos.gestion', $this->curso))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('curso.puede_grupos', true)
                ->where('curso.puede_gestionar_equipo', false)
                ->where('curso.puede_delegar', false)
                ->where('curso.puede_syllabus', false)
                ->where('programa', null));

        $this->actingAs($delegado)->get(route('docente.cursos.programa.show', $this->curso))->assertForbidden();
        $this->actingAs($delegado)->get(route('docente.cursos.biblioteca', $this->curso))->assertForbidden();
        $this->actingAs($delegado)->get(route('docente.cursos.mensajeria.index', $this->curso))->assertForbidden();
        $this->actingAs($delegado)->getJson($this->urlEvaluacionAlumno())->assertForbidden();

        // Fuera de un curso no hay secciones que compartir.
        $this->actingAs($delegado)->get(route('docente.dashboard'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('secciones_curso', null));
    }

    public function test_quien_solo_tiene_asistencia_ve_el_pase_de_lista_y_no_la_nomina(): void
    {
        $delegado = $this->usuario();
        $this->otorgar($delegado, Permissions::COMPONENTES_ASISTENCIA_VER, $this->componente->id_contexto);
        $this->otorgar($delegado, Permissions::COMPONENTES_ASISTENCIA_REGISTRAR, $this->componente->id_contexto);

        $this->actingAs($delegado)->get(route('docente.cursos.show', $this->curso))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('docente/CursoDetalle')
                ->where('secciones_curso', ['asistencia'])
                ->where('mis_estudiantes', [])
                ->where('mis_componentes.0.puede', ['nomina' => false, 'notas' => false, 'asistencia' => true]));

        $this->actingAs($delegado)
            ->getJson(route('docente.cursos.componentes.asistencia.index', [$this->curso, $this->componente]))
            ->assertOk();

        $this->actingAs($delegado)->get(route('docente.cursos.actividades.index', $this->curso))->assertForbidden();
        $this->actingAs($delegado)->get(route('docente.cursos.programa.show', $this->curso))->assertForbidden();
        $this->actingAs($delegado)->get(route('docente.cursos.gestion', $this->curso))->assertForbidden();
    }

    public function test_la_nomina_sin_permiso_de_notas_no_envia_nota_ni_pendientes(): void
    {
        $delegado = $this->usuario();
        $this->otorgar($delegado, Permissions::COMPONENTES_INSCRIPCIONES_VER, $this->componente->id_contexto);
        $this->otorgar($delegado, Permissions::COMPONENTES_ASISTENCIA_VER, $this->componente->id_contexto);

        $this->actingAs($delegado)->get(route('docente.cursos.show', $this->curso))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('secciones_curso', ['estudiantes', 'asistencia'])
                ->where('mis_estudiantes.0.estudiante.id_estudiante', $this->alumno->id_estudiante)
                ->where('mis_estudiantes.0.asistencia', ['presentes' => 0, 'total' => 0])
                ->missing('mis_estudiantes.0.nota_componente')
                ->missing('mis_estudiantes.0.pendientes'));

        $this->actingAs($delegado)->getJson($this->urlEvaluacionAlumno())->assertForbidden();
    }

    public function test_el_colegiado_lee_el_curso_y_opera_solo_lo_que_le_delegan(): void
    {
        // Colegiado: dicta el componente sin ser su titular, con el piso mínimo.
        $colegiado = $this->usuario();
        $docente = Docente::factory()->create(['id_usuario' => $colegiado->id_usuario]);
        DocenteComponente::create([
            'id_componente' => $this->componente->id_componente,
            'id_docente' => $docente->id_docente,
            'es_titular' => false,
        ]);
        $this->asignarRol($colegiado, 'Docente Componente Colegiado', $this->componente->id_contexto);

        // Como profesor del curso lee el programa y la biblioteca, y tiene su
        // mensajería; nada operativo hasta que se lo deleguen.
        $this->actingAs($colegiado)->get(route('docente.cursos.show', $this->curso))
            ->assertRedirect("/docente/cursos/{$this->curso->id_curso}/programa");
        $this->actingAs($colegiado)->get(route('docente.cursos.biblioteca', $this->curso))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('secciones_curso', ['programa', 'mensajes', 'biblioteca']));
        $this->actingAs($colegiado)->get(route('docente.cursos.programa.show', $this->curso))->assertOk();
        $this->actingAs($colegiado)->get(route('docente.cursos.actividades.index', $this->curso))->assertForbidden();
        $this->actingAs($colegiado)->get(route('docente.cursos.gestion', $this->curso))->assertForbidden();

        // Le delegan calificar: se abre Actividades (y los grupos de Gestión).
        $this->otorgar($colegiado, Permissions::ACTIVIDADES_EVALUAR, $this->componente->id_contexto);
        $this->actingAs($colegiado)->get(route('docente.cursos.actividades.index', $this->curso))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('secciones_curso', ['actividades', 'programa', 'mensajes', 'biblioteca', 'gestion']));
    }

    public function test_quien_no_es_profesor_ni_tiene_permiso_de_programa_no_lo_lee(): void
    {
        // Un ayudante (rol en el componente, sin ficha) evalúa y, desde PERM-14,
        // pasa asistencia, pero no lee el syllabus.
        $ayudante = $this->usuario();
        $this->asignarRol($ayudante, 'Ayudante', $this->componente->id_contexto);

        $this->actingAs($ayudante)->get(route('docente.cursos.show', $this->curso))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('secciones_curso', ['estudiantes', 'asistencia', 'actividades', 'gestion'])
                ->has('mis_estudiantes.0.nota_componente')
                ->has('mis_estudiantes.0.asistencia'));

        $this->actingAs($ayudante)->get(route('docente.cursos.programa.show', $this->curso))->assertForbidden();
        $this->actingAs($ayudante)->get(route('docente.cursos.biblioteca', $this->curso))->assertForbidden();
    }

    public function test_el_titular_sigue_con_su_curso_completo(): void
    {
        $this->actingAs($this->titular)->get(route('docente.cursos.show', $this->curso))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('secciones_curso', ['estudiantes', 'asistencia', 'actividades', 'programa', 'mensajes', 'biblioteca', 'gestion'])
                ->has('mis_estudiantes.0.nota_componente')
                ->has('mis_estudiantes.0.pendientes')
                ->has('mis_estudiantes.0.asistencia'));

        $this->actingAs($this->titular)->get(route('docente.cursos.gestion', $this->curso))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('curso.puede_gestionar_equipo', true)
                ->where('curso.puede_grupos', true)
                ->where('curso.puede_syllabus', true));

        foreach (['docente.cursos.programa.show', 'docente.cursos.biblioteca', 'docente.cursos.mensajeria.index', 'docente.cursos.actividades.index'] as $ruta) {
            $this->actingAs($this->titular)->get(route($ruta, $this->curso))->assertOk();
        }
        $this->actingAs($this->titular)->getJson($this->urlEvaluacionAlumno())->assertOk();
    }

    // ── Apoyo ─────────────────────────────────────────────────────────────────

    private function urlEvaluacionAlumno(): string
    {
        return "/docente/cursos/{$this->curso->id_curso}/componentes/{$this->componente->id_componente}"
            . "/estudiantes/{$this->alumno->id_estudiante}/evaluacion";
    }

    private function usuario(): Usuario
    {
        return Usuario::factory()->create([
            'fecha_cambio_passhash' => now(),
            'fecha_verificacion_email' => now(),
        ]);
    }

    private function asignarRol(Usuario $user, string $rol, int $idContexto): void
    {
        UsuarioRolAsignacion::create([
            'id_usuario' => $user->id_usuario,
            'id_rol' => Rol::where('nombre', $rol)->firstOrFail()->id_rol,
            'id_contexto' => $idContexto,
            'asignado_por' => $this->titular->id_usuario,
            'fecha_inicio_planificada' => now()->subMinute(),
            'fecha_fin_planificada' => now()->addYears(5),
            'esta_activo' => true,
            'creado_por' => $this->titular->id_usuario,
        ]);
    }

    private function otorgar(Usuario $user, Permissions $permiso, int $idContexto): void
    {
        UsuarioPermisoEspecial::create([
            'id_usuario' => $user->id_usuario,
            'id_permiso' => Permiso::where('slug', $permiso->value)->value('id_permiso'),
            'id_contexto' => $idContexto,
            'esta_permitido' => true,
            'puede_delegar' => false,
            'esta_activo' => true,
            'fue_borrado' => false,
            'fecha_inicio_planificada' => now()->subMinute(),
            'fecha_fin_planificada' => now()->addYears(5),
            'creado_por' => $this->titular->id_usuario,
        ]);
    }
}
