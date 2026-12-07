<?php

namespace Tests\Feature\Permissions;

use App\Http\Middleware\ForcePasswordChange;
use App\Models\Administrativo\AsignacionPlan;
use App\Models\Curso\Componente;
use App\Models\Curso\Curso;
use App\Models\Curso\DocenteComponente;
use App\Models\Curso\TipoComponente;
use App\Models\Usuario\Docente;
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
 * NAV-04: el atajo «Crear programa» del menú lateral.
 *
 * El menú lo dibuja cuando el curso no tiene programa y la persona tiene
 * `cursos/programas:agregar` en él (`CourseListNav.svelte`), y lleva al visor
 * del programa, que es donde se elige BÁSICO o COMPLETO. Estas pruebas cubren
 * las dos mitades del lado del servidor: el permiso viaja en los cursos del
 * menú sólo a quien puede crear, y el destino del enlace ofrece crear.
 */
class AtajoCrearProgramaTest extends TestCase
{
    use DatabaseTransactions;

    private Usuario $titular;
    private Curso $curso;
    private Componente $componente;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->withoutMiddleware(ForcePasswordChange::class);
        app(RolesPermissionsConfigSyncService::class)
            ->syncAll(['Docente Titular', 'Docente Componente', 'Ayudante']);

        $this->titular = $this->usuario();
        $docenteTitular = Docente::factory()->create(['id_usuario' => $this->titular->id_usuario]);

        $this->curso = Curso::create([
            'id_asignacion_plan' => AsignacionPlan::firstOrFail()->id_asignacion_plan,
            'id_docente_titular' => $docenteTitular->id_docente,
            'cod_curso' => random_int(800000, 899999),
            'nombre' => 'Curso Atajo Programa',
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
            'id_docente' => $docenteTitular->id_docente,
            'es_titular' => true,
        ]);
        $this->asignarRol($this->titular, 'Docente Titular', $this->curso->id_contexto);
        $this->asignarRol($this->titular, 'Docente Componente', $this->componente->id_contexto);
    }

    public function test_el_titular_sin_programa_ve_el_atajo_y_el_visor_le_ofrece_crear(): void
    {
        $this->actingAs($this->titular)
            ->get('/docente/dashboard')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('auth.docente_courses', fn ($cursos) => $this->atajoVisible($cursos)));

        $this->actingAs($this->titular)
            ->get("/docente/cursos/{$this->curso->id_curso}/programa")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('docente/Programa')
                ->where('canCreate', true));
    }

    public function test_el_docente_de_componente_sin_agregar_no_ve_el_atajo(): void
    {
        $docenteComponente = $this->usuario();
        $docente = Docente::factory()->create(['id_usuario' => $docenteComponente->id_usuario]);
        DocenteComponente::create([
            'id_componente' => $this->componente->id_componente,
            'id_docente' => $docente->id_docente,
            'es_titular' => false,
        ]);
        $this->asignarRol($docenteComponente, 'Docente Componente', $this->componente->id_contexto);

        $this->actingAs($docenteComponente)
            ->get('/docente/dashboard')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('auth.docente_courses', function ($cursos) {
                    $curso = collect($cursos)->firstWhere('id_curso', $this->curso->id_curso);

                    // El curso está en su menú, pero sin el atajo.
                    return $curso !== null
                        && ! in_array(Permissions::CURSOS_PROGRAMAS_AGREGAR->value, $curso['permisos'], true);
                }));
    }

    public function test_el_ayudante_con_agregar_delegado_ve_el_atajo_y_llega_al_asistente(): void
    {
        $ayudante = $this->usuario();
        $this->asignarRol($ayudante, 'Ayudante', $this->curso->id_contexto);
        $this->otorgar($ayudante, Permissions::CURSOS_PROGRAMAS_AGREGAR, $this->curso->id_contexto);

        $this->actingAs($ayudante)
            ->get('/ayudante/dashboard')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('auth.ayudante_courses', fn ($cursos) => $this->atajoVisible($cursos)));

        // El visor del ayudante decide «puede crear» con los permisos que
        // recibe. Antes pedía `ver_todos` y quien sólo tenía `agregar` (un
        // permiso especial puesto por un admin) rebotaba del destino del atajo.
        $this->actingAs($ayudante)
            ->get("/ayudante/cursos/{$this->curso->id_curso}/programa")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('docente/Programa')
                ->where('userPermissions', fn ($permisos) => collect($permisos)
                    ->pluck('slug')
                    ->contains(Permissions::CURSOS_PROGRAMAS_AGREGAR->value)));

        // Y el botón «Crear syllabus BÁSICO» del visor abre el asistente.
        $this->actingAs($ayudante)
            ->get("/ayudante/cursos/{$this->curso->id_curso}/programa/editar?tipo=BASICO")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('docente/SyllabusWizard')
                ->where('tipoSyllabus', 'BASICO'));
    }

    public function test_el_visor_del_ayudante_lee_con_el_criterio_de_la_seccion_programa(): void
    {
        app(RolesPermissionsConfigSyncService::class)->syncAll(['Ayudante Visualizar Curso']);

        // «Ayudante Visualizar Curso» trae `ver_ultimo`, no `ver_todos`: rebotaba.
        $lector = $this->usuario();
        $this->asignarRol($lector, 'Ayudante', $this->curso->id_contexto);
        $this->asignarRol($lector, 'Ayudante Visualizar Curso', $this->curso->id_contexto);

        $this->actingAs($lector)
            ->get("/ayudante/cursos/{$this->curso->id_curso}/programa")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->component('docente/Programa'));

        // El rol Ayudante solo (calificar) no abre el programa.
        $soloCalifica = $this->usuario();
        $this->asignarRol($soloCalifica, 'Ayudante', $this->curso->id_contexto);

        $this->actingAs($soloCalifica)
            ->get("/ayudante/cursos/{$this->curso->id_curso}/programa")
            ->assertRedirect(route('ayudante.cursos.index'));
    }

    // ── Apoyo ─────────────────────────────────────────────────────────────────

    /** El curso viaja en el menú sin programa y con el permiso que enciende el atajo. */
    private function atajoVisible($cursos): bool
    {
        $curso = collect($cursos)->firstWhere('id_curso', $this->curso->id_curso);

        return $curso !== null
            && $curso['tiene_programa'] === false
            && in_array(Permissions::CURSOS_PROGRAMAS_AGREGAR->value, $curso['permisos'], true);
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
