<?php

namespace Tests\Feature\Permissions;

use App\Http\Middleware\ForcePasswordChange;
use App\Models\Administrativo\AsignacionPlan;
use App\Models\Agenda\Actividad;
use App\Models\Curso\Componente;
use App\Models\Curso\Curso;
use App\Models\Curso\DocenteComponente;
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
use App\Services\Docente\AccesoPortalDocente;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Fase 2 de permisos (PERM-09): lo que se otorga se usa sin ficha docente, en
 * el portal docente acotado a esos cursos, y nadie gestiona un curso en el que
 * está inscrito como alumno.
 */
class PortalDocenteSinFichaTest extends TestCase
{
    use DatabaseTransactions;

    private Usuario $titular;
    private Docente $docenteTitular;

    private Curso $cursoA;
    private Componente $componenteA;
    private Actividad $actividadA;

    private Curso $cursoB;
    private Componente $componenteB;

    private Rol $rolAyudante;
    private Rol $rolEstudiante;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->withoutMiddleware(ForcePasswordChange::class);

        $this->titular = $this->usuario();
        $this->docenteTitular = Docente::factory()->create(['id_usuario' => $this->titular->id_usuario]);

        $this->rolAyudante = Rol::where('nombre', 'Ayudante')->firstOrFail();
        $this->rolEstudiante = Rol::where('nombre', 'Estudiante')->firstOrFail();
        $rolTitular = Rol::where('nombre', 'Docente Titular')->firstOrFail();

        [$this->cursoA, $this->componenteA] = $this->cursoConComponente('Curso A Fase 2');
        [$this->cursoB, $this->componenteB] = $this->cursoConComponente('Curso B Fase 2');
        $this->asignarRol($this->titular, $rolTitular, $this->cursoA->id_contexto);
        $this->asignarRol($this->titular, $rolTitular, $this->cursoB->id_contexto);

        $unidad = Unidad::create([
            'id_curso' => $this->cursoA->id_curso,
            'nombre' => 'Unidad Fase 2',
            'num_unidad' => 1,
            'es_plantilla' => false,
        ]);
        $this->actividadA = Actividad::create([
            'id_componente' => $this->componenteA->id_componente,
            'id_unidad' => $unidad->id_unidad,
            'nombre' => 'Control Fase 2',
            'ponderacion' => 20,
            'tipo_actividad' => 'SUMATIVA',
            'tipo_entrega' => 'SIN_ENTREGA',
            'es_grupal' => false,
            'nro_dias_adicionales_para_bloqueo' => 0,
        ]);
        $this->actividadA->refresh();
    }

    // ── Ayudante del equipo, sin ficha ────────────────────────────────────────

    public function test_ayudante_sin_ficha_entra_al_portal_ve_su_curso_y_califica(): void
    {
        $ayudante = $this->usuario();
        $this->asignarRol($ayudante, $this->rolAyudante, $this->componenteA->id_contexto);

        $this->assertNull($ayudante->docente);

        $this->actingAs($ayudante)->get(route('docente.dashboard'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('docente/Dashboard')
                ->where('docente', null)
                ->where('cursosDelegados', fn ($cursos) => collect($cursos)->pluck('id_curso')->all() === [$this->cursoA->id_curso]));

        $this->assertSame([$this->cursoA->id_curso], $this->idsCursosListados($ayudante));

        $this->actingAs($ayudante)->get(route('docente.cursos.show', $this->cursoA))->assertOk();
        $this->actingAs($ayudante)->get(route('docente.cursos.show', $this->cursoB))->assertForbidden();

        $this->actingAs($ayudante)
            ->get(route('docente.cursos.actividades.evaluacion', [$this->cursoA, $this->actividadA]))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('actividad.puede.evaluar', true));

        // Las demás pantallas generales del portal tampoco dependen de la ficha.
        $this->actingAs($ayudante)->get(route('docente.calendario.index'))->assertOk();
        $this->actingAs($ayudante)->get(route('docente.perfil'))->assertOk();
        $this->actingAs($ayudante)->get(route('docente.asistencia.centro'))->assertOk();

        $this->actingAs($ayudante)->get(route('docente.calificaciones.centro'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where(
                'cursos',
                fn ($cursos) => collect($cursos)->pluck('id_curso')->all() === [$this->cursoA->id_curso]
            ));
    }

    public function test_el_menu_lateral_marca_el_curso_como_delegado(): void
    {
        $ayudante = $this->usuario();
        $this->asignarRol($ayudante, $this->rolAyudante, $this->componenteA->id_contexto);

        $this->actingAs($ayudante)->get(route('docente.dashboard'))
            ->assertInertia(fn (AssertableInertia $page) => $page->where(
                'auth.docente_courses',
                fn ($cursos) => collect($cursos)->map(fn ($c) => [$c['id_curso'], $c['es_delegado']])->all()
                    === [[$this->cursoA->id_curso, true]]
            ));
    }

    // ── Permiso especial otorgado por un admin ─────────────────────────────────

    public function test_permiso_especial_de_asistencia_sin_ficha_abre_solo_ese_curso(): void
    {
        $delegado = $this->usuario();
        $this->otorgar($delegado, Permissions::COMPONENTES_ASISTENCIA_VER, $this->componenteB->id_contexto);
        $this->otorgar($delegado, Permissions::COMPONENTES_ASISTENCIA_REGISTRAR, $this->componenteB->id_contexto);

        $this->assertSame([$this->cursoB->id_curso], $this->idsCursosListados($delegado));

        $this->actingAs($delegado)->get(route('docente.asistencia.centro'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where(
                'cursos',
                fn ($cursos) => collect($cursos)->pluck('id_curso')->all() === [$this->cursoB->id_curso]
            ));

        $this->actingAs($delegado)->get(route('docente.cursos.show', $this->cursoA))->assertForbidden();
    }

    // ── Alumno: nunca en su propio curso ──────────────────────────────────────

    public function test_alumno_comun_sigue_sin_entrar_al_portal(): void
    {
        $alumno = $this->alumnoInscritoEn($this->cursoA);
        $this->asignarRol($alumno, $this->rolEstudiante, $this->cursoA->id_contexto);

        // Igual que antes de la Fase 2: el rol Estudiante trae `cursos:ver`, la
        // puerta lo manda al panel de perfil incompleto y éste, sin rol
        // docente, de vuelta a su inicio.
        $this->actingAs($alumno)->get(route('docente.dashboard'))
            ->assertRedirect(route('docente.perfil-incompleto'));
        $this->actingAs($alumno)->get(route('docente.cursos.show', $this->cursoA))
            ->assertRedirect(route('docente.perfil-incompleto'));
        $this->actingAs($alumno)->get(route('docente.perfil-incompleto'))->assertRedirect('/dashboard');
    }

    public function test_alumno_ayudante_en_otro_curso_trabaja_ahi_y_no_en_el_suyo(): void
    {
        $alumno = $this->alumnoInscritoEn($this->cursoA);
        $this->asignarRol($alumno, $this->rolEstudiante, $this->cursoA->id_contexto);
        $this->asignarRol($alumno, $this->rolAyudante, $this->componenteB->id_contexto);

        $this->assertSame([$this->cursoB->id_curso], $this->idsCursosListados($alumno));
        $this->actingAs($alumno)->get(route('docente.cursos.show', $this->cursoB))->assertOk();
        $this->actingAs($alumno)->get(route('docente.cursos.show', $this->cursoA))->assertForbidden();
    }

    public function test_si_la_inscripcion_llega_despues_el_permiso_queda_sin_efecto(): void
    {
        // El rol se otorga antes de que la persona sea alumna del curso.
        $persona = $this->usuario();
        $this->asignarRol($persona, $this->rolAyudante, $this->componenteA->id_contexto);
        $this->assertSame([$this->cursoA->id_curso], app(AccesoPortalDocente::class)->idsCursos($persona));

        $this->inscribir($persona, $this->cursoA);

        // Petición nueva: ya no tiene cursos en el portal y no llega a calificar.
        $this->actingAs($persona)->get(route('docente.dashboard'))
            ->assertRedirect(route('docente.perfil-incompleto'));
        $this->actingAs($persona)
            ->get(route('docente.cursos.actividades.evaluacion', [$this->cursoA, $this->actividadA]))
            ->assertRedirect(route('docente.perfil-incompleto'));
    }

    public function test_el_curso_inscrito_se_corta_aunque_tenga_otro_curso_en_el_portal(): void
    {
        $persona = $this->usuario();
        $this->asignarRol($persona, $this->rolAyudante, $this->componenteA->id_contexto);
        $this->asignarRol($persona, $this->rolAyudante, $this->componenteB->id_contexto);
        $this->inscribir($persona, $this->cursoA);

        $this->actingAs($persona)
            ->get(route('docente.cursos.actividades.evaluacion', [$this->cursoA, $this->actividadA]))
            ->assertForbidden();
        $this->actingAs($persona)->get(route('docente.cursos.show', $this->cursoB))->assertOk();
    }

    public function test_no_se_otorga_un_rol_de_gestion_en_el_curso_que_cursa(): void
    {
        $alumno = $this->alumnoInscritoEn($this->cursoA);

        $this->expectException(ValidationException::class);
        $this->asignarRol($alumno, $this->rolAyudante, $this->componenteA->id_contexto);
    }

    public function test_no_se_otorga_un_permiso_de_gestion_en_el_curso_que_cursa(): void
    {
        $alumno = $this->alumnoInscritoEn($this->cursoA);

        $this->expectException(ValidationException::class);
        $this->otorgar($alumno, Permissions::ACTIVIDADES_EVALUAR, $this->actividadA->id_contexto);
    }

    public function test_al_alumno_si_se_le_otorgan_lectura_deny_y_gestion_en_otro_curso(): void
    {
        $alumno = $this->alumnoInscritoEn($this->cursoA);

        // Rol de lectura en su curso, un DENY en su curso y gestión en otro curso: todo pasa.
        $this->asignarRol($alumno, $this->rolEstudiante, $this->cursoA->id_contexto);
        $this->otorgar($alumno, Permissions::ACTIVIDADES_EVALUAR, $this->componenteA->id_contexto, false);
        $this->asignarRol($alumno, $this->rolAyudante, $this->componenteB->id_contexto);

        $this->assertDatabaseHas('usuario.usuario_rol_asignacion', [
            'id_usuario' => $alumno->id_usuario,
            'id_rol' => $this->rolAyudante->id_rol,
            'id_contexto' => $this->componenteB->id_contexto,
        ]);
    }

    // ── Docente con ficha: sin cambios ────────────────────────────────────────

    public function test_titular_con_ficha_sigue_viendo_sus_cursos_como_titular(): void
    {
        $this->actingAs($this->titular)->get(route('docente.cursos.index'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where(
                'cursosSemestre1',
                fn ($cursos) => collect($cursos)
                    ->whereIn('id_curso', [$this->cursoA->id_curso, $this->cursoB->id_curso])
                    ->every(fn ($c) => $c['es_titular_curso'] === true && $c['es_delegado'] === false)
            ));

        $this->actingAs($this->titular)->get(route('docente.dashboard'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('docente.id_docente', $this->docenteTitular->id_docente)
                ->where('cursosDelegados', []));
    }

    // ── Apoyo ─────────────────────────────────────────────────────────────────

    /** @return int[] */
    private function idsCursosListados(Usuario $user): array
    {
        $ids = [];
        $this->actingAs($user)->get(route('docente.cursos.index'))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use (&$ids) {
                $props = $page->toArray()['props'];
                $ids = collect($props['cursosSemestre1'] ?? [])
                    ->merge($props['cursosSemestre2'] ?? [])
                    ->pluck('id_curso')
                    ->map(fn ($id) => (int) $id)
                    ->sort()
                    ->values()
                    ->all();
            });

        return $ids;
    }

    private function usuario(): Usuario
    {
        return Usuario::factory()->create([
            'fecha_cambio_passhash' => now(),
            'fecha_verificacion_email' => now(),
        ]);
    }

    /** @return array{0: Curso, 1: Componente} */
    private function cursoConComponente(string $nombre): array
    {
        $asignacionPlan = AsignacionPlan::firstOrFail();

        $curso = Curso::create([
            'id_asignacion_plan' => $asignacionPlan->id_asignacion_plan,
            'id_docente_titular' => $this->docenteTitular->id_docente,
            'cod_curso' => random_int(800000, 899999),
            'nombre' => $nombre,
            'fecha_inicio' => now()->toDateString(),
            'fecha_fin' => now()->addMonths(6)->toDateString(),
            // El dashboard muestra el período más reciente del sistema: uno
            // lejano deja estos cursos como vigentes sea cual sea la base.
            'semestre_real' => 1,
            'agno_real' => 2099,
            'indice_grupo' => 1,
            'estado_interno' => 'ABIERTO',
            'es_plantilla' => false,
        ]);
        $curso->refresh();

        $componente = Componente::create([
            'id_curso' => $curso->id_curso,
            'id_tipo_componente' => TipoComponente::firstOrCreate(['tipo' => 'Cátedra'])->id_tipo_componente,
            'total_alumnos' => 30,
            'genera_acta' => true,
            'porcentaje_aprobacion' => 100,
            'aprobacion_obligatoria' => true,
            'porcentaje_asistencia_obligatoria' => 75,
        ]);
        $componente->refresh();

        DocenteComponente::create([
            'id_componente' => $componente->id_componente,
            'id_docente' => $this->docenteTitular->id_docente,
            'es_titular' => true,
        ]);

        return [$curso, $componente];
    }

    private function alumnoInscritoEn(Curso $curso): Usuario
    {
        $alumno = $this->usuario();
        $this->inscribir($alumno, $curso);

        return $alumno;
    }

    private function inscribir(Usuario $user, Curso $curso): void
    {
        $estudiante = $user->estudiante
            ?? Estudiante::factory()->create(['id_usuario' => $user->id_usuario]);

        InscripcionCurso::create([
            'id_curso' => $curso->id_curso,
            'id_estudiante' => $estudiante->id_estudiante,
            'cod_inscripcion_intranet' => random_int(100000, 999999),
            'estado_inscripcion' => 'INSCRITO',
            'fecha_inscripcion' => now(),
            'es_manual' => true,
        ]);
        $user->unsetRelation('estudiante');
    }

    private function asignarRol(Usuario $user, Rol $rol, int $idContexto): void
    {
        UsuarioRolAsignacion::create([
            'id_usuario' => $user->id_usuario,
            'id_rol' => $rol->id_rol,
            'id_contexto' => $idContexto,
            'asignado_por' => $this->titular->id_usuario,
            'fecha_inicio_planificada' => now()->subMinute(),
            'fecha_fin_planificada' => now()->addYears(5),
            'esta_activo' => true,
            'creado_por' => $this->titular->id_usuario,
        ]);
    }

    private function otorgar(Usuario $user, Permissions $permiso, int $idContexto, bool $permitido = true): void
    {
        UsuarioPermisoEspecial::create([
            'id_usuario' => $user->id_usuario,
            'id_permiso' => Permiso::where('slug', $permiso->value)->value('id_permiso'),
            'id_contexto' => $idContexto,
            'esta_permitido' => $permitido,
            'puede_delegar' => false,
            'esta_activo' => true,
            'fue_borrado' => false,
            'fecha_inicio_planificada' => now()->subMinute(),
            'fecha_fin_planificada' => now()->addYears(5),
            'creado_por' => $this->titular->id_usuario,
        ]);
    }
}
