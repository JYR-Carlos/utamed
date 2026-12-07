<?php

namespace Tests\Feature\Permissions;

use App\Http\Middleware\ForcePasswordChange;
use App\Models\Administrativo\AsignacionPlan;
use App\Models\Curso\Componente;
use App\Models\Curso\Curso;
use App\Models\Curso\DocenteComponente;
use App\Models\Curso\InscripcionCurso;
use App\Models\Curso\TipoComponente;
use App\Models\Usuario\Docente;
use App\Models\Usuario\Estudiante;
use App\Models\Usuario\Permiso;
use App\Models\Usuario\Rol;
use App\Models\Usuario\Usuario;
use App\Models\Usuario\UsuarioPermisoEspecial;
use App\Models\Usuario\UsuarioRolAsignacion;
use App\Services\Authorization\RolesPermissionsConfigSyncService;
use App\Services\Docente\AyudantesCurso;
use App\Services\Docente\PermisosCursoService;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * PERM-14: el docente registra a sus ayudantes y confirma antes la lista de
 * permisos que tendrán.
 *
 * Un ayudante es de un docente y trabaja donde él: el titular del curso, si
 * nadie más es titular de una componente, lo tiene en el curso completo; si
 * no, cada titular de componente lo tiene en las suyas. El titular del curso
 * no puede ponerle un ayudante a la componente de otro docente.
 *
 * El rol Ayudante se sincroniza desde `scripts/roles_config.php` dentro de la
 * transacción: es el contenido que deja la migración 29 (asistencia y grupos).
 */
class RegistroAyudanteTest extends TestCase
{
    use DatabaseTransactions;

    private Usuario $titular;
    private Docente $docenteTitular;
    private Curso $curso;
    private Componente $catedra;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->withoutMiddleware(ForcePasswordChange::class);
        app(RolesPermissionsConfigSyncService::class)
            ->syncAll(['Docente Titular', 'Docente Componente', 'Docente Componente Colegiado', 'Ayudante']);

        [$this->titular, $this->docenteTitular] = $this->docente();
        $this->curso = $this->crearCurso($this->docenteTitular);
        $this->asignarRol($this->titular, 'Docente Titular', $this->curso->id_contexto);
        $this->catedra = $this->componente('Cátedra', $this->docenteTitular);
    }

    public function test_el_titular_sin_otros_titulares_lo_registra_en_el_curso_completo(): void
    {
        $ayudante = $this->usuario();

        $this->actingAs($this->titular)
            ->post($this->rutaDocente(), ['id_usuario' => $ayudante->id_usuario])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertSame([(int) $this->curso->id_contexto], $this->contextosAyudante($ayudante));
        // El rol ampliado: pasa asistencia y arma grupos en la componente.
        $this->assertTrue($ayudante->fresh()->hasPermission(Permissions::COMPONENTES_ASISTENCIA_REGISTRAR, $this->catedra->id_contexto));
        $this->assertTrue($ayudante->fresh()->hasPermission(Permissions::ACTIVIDADES_GRUPOS_CREAR, $this->catedra->id_contexto));
        $this->assertTrue($ayudante->fresh()->hasPermission(Permissions::ACTIVIDADES_EVALUAR, $this->catedra->id_contexto));
    }

    public function test_si_otro_docente_es_titular_de_una_componente_el_titular_solo_lo_pone_en_las_suyas(): void
    {
        [, $docenteLab] = $this->docente();
        $laboratorio = $this->componente('Laboratorio', $docenteLab);
        $ayudante = $this->usuario();

        $this->actingAs($this->titular)
            ->post($this->rutaDocente(), ['id_usuario' => $ayudante->id_usuario])
            ->assertSessionHasNoErrors();

        $this->assertSame([(int) $this->catedra->id_contexto], $this->contextosAyudante($ayudante));
        $this->assertTrue($ayudante->fresh()->hasPermission(Permissions::ACTIVIDADES_EVALUAR, $this->catedra->id_contexto));
        $this->assertFalse($ayudante->fresh()->hasPermission(Permissions::ACTIVIDADES_EVALUAR, $laboratorio->id_contexto));
    }

    public function test_el_titular_de_una_componente_registra_a_su_ayudante_en_ella(): void
    {
        [$usuarioLab, $docenteLab] = $this->docente();
        $laboratorio = $this->componente('Laboratorio', $docenteLab);
        $this->asignarRol($usuarioLab, 'Docente Componente', $laboratorio->id_contexto);
        $ayudante = $this->usuario();

        $this->actingAs($usuarioLab)
            ->get(route('docente.cursos.ayudantes.index', $this->curso))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('docente/AyudantesCurso')
                ->where('alcance.nivel', 'componentes')
                ->where('alcance.componentes', ['Laboratorio']));

        $this->actingAs($usuarioLab)
            ->post($this->rutaDocente(), ['id_usuario' => $ayudante->id_usuario])
            ->assertSessionHasNoErrors();

        $this->assertSame([(int) $laboratorio->id_contexto], $this->contextosAyudante($ayudante));
    }

    public function test_el_titular_del_curso_no_registra_si_todas_las_componentes_son_de_otros(): void
    {
        [, $otro] = $this->docente();
        DocenteComponente::where('id_componente', $this->catedra->id_componente)->update(['id_docente' => $otro->id_docente]);
        $ayudante = $this->usuario();

        // Ve la página (gestiona el equipo), pero sin poder registrar.
        $this->actingAs($this->titular)
            ->get(route('docente.cursos.ayudantes.index', $this->curso))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('alcance', null));

        $this->actingAs($this->titular)
            ->post($this->rutaDocente(), ['id_usuario' => $ayudante->id_usuario])
            ->assertForbidden();

        $this->assertSame([], $this->contextosAyudante($ayudante));
    }

    public function test_lo_que_se_desmarca_queda_revocado_con_lo_que_depende_de_ello(): void
    {
        $ayudante = $this->usuario();

        $this->actingAs($this->titular)
            ->post($this->rutaDocente(), [
                'id_usuario' => $ayudante->id_usuario,
                'quitados' => [Permissions::COMPONENTES_ASISTENCIA_VER->value],
            ])
            ->assertSessionHasNoErrors();

        $ayudante = $ayudante->fresh();
        // Sin ver la asistencia tampoco la pasa ni la corrige.
        $this->assertFalse($ayudante->hasPermission(Permissions::COMPONENTES_ASISTENCIA_VER, $this->catedra->id_contexto));
        $this->assertFalse($ayudante->hasPermission(Permissions::COMPONENTES_ASISTENCIA_REGISTRAR, $this->catedra->id_contexto));
        $this->assertFalse($ayudante->hasPermission(Permissions::COMPONENTES_ASISTENCIA_EDITAR, $this->catedra->id_contexto));
        $this->assertTrue($ayudante->hasPermission(Permissions::ACTIVIDADES_EVALUAR, $this->catedra->id_contexto));
    }

    public function test_no_se_quita_ver_la_componente_ni_algo_que_el_rol_no_da(): void
    {
        foreach ([Permissions::COMPONENTES_VER, Permissions::CURSOS_EDITAR] as $permiso) {
            $ayudante = $this->usuario();

            $this->actingAs($this->titular)
                ->post($this->rutaDocente(), ['id_usuario' => $ayudante->id_usuario, 'quitados' => [$permiso->value]])
                ->assertSessionHasErrors('quitados');

            $this->assertSame([], $this->contextosAyudante($ayudante));
        }
    }

    public function test_ni_un_docente_ni_un_alumno_del_curso_pueden_ser_su_ayudante(): void
    {
        [$usuarioLab, $docenteLab] = $this->docente();
        $this->componente('Laboratorio', $docenteLab);

        $alumno = $this->usuario();
        $estudiante = Estudiante::factory()->create(['id_usuario' => $alumno->id_usuario]);
        InscripcionCurso::create([
            'id_curso' => $this->curso->id_curso,
            'id_estudiante' => $estudiante->id_estudiante,
            'cod_inscripcion_intranet' => random_int(100000, 999999),
            'estado_inscripcion' => 'INSCRITO',
            'fecha_inscripcion' => now(),
            'es_manual' => true,
        ]);

        foreach ([$usuarioLab, $alumno] as $persona) {
            $this->actingAs($this->titular)
                ->post($this->rutaDocente(), ['id_usuario' => $persona->id_usuario])
                ->assertSessionHasErrors('id_usuario');

            $this->assertSame([], $this->contextosAyudante($persona));
        }

        // Tampoco los ofrece la búsqueda.
        $encontrados = $this->actingAs($this->titular)
            ->getJson(route('docente.cursos.ayudantes.buscar', $this->curso) . '?search=' . urlencode($alumno->apellido1))
            ->assertOk()
            ->json('*.id_usuario');
        $this->assertNotContains($alumno->id_usuario, $encontrados);
    }

    public function test_el_admin_elige_de_que_docente_es_el_ayudante(): void
    {
        [, $docenteLab] = $this->docente();
        $laboratorio = $this->componente('Laboratorio', $docenteLab);
        $ayudante = $this->usuario();

        $this->actingAs($this->administrador())
            ->post("/admin/cursos/{$this->curso->id_curso}/team", [
                'id_usuario' => $ayudante->id_usuario,
                'role_name' => 'Ayudante',
                'id_docente_dueno' => $docenteLab->id_docente,
                'quitados' => [Permissions::ACTIVIDADES_GRUPOS_ELIMINAR->value],
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertSame([(int) $laboratorio->id_contexto], $this->contextosAyudante($ayudante));
        $this->assertFalse($ayudante->fresh()->hasPermission(Permissions::ACTIVIDADES_GRUPOS_ELIMINAR, $laboratorio->id_contexto));
        $this->assertTrue($ayudante->fresh()->hasPermission(Permissions::ACTIVIDADES_GRUPOS_CREAR, $laboratorio->id_contexto));
    }

    public function test_cada_docente_quita_solo_a_los_suyos_y_se_va_con_lo_delegado(): void
    {
        [$usuarioLab, $docenteLab] = $this->docente();
        $laboratorio = $this->componente('Laboratorio', $docenteLab);
        $this->asignarRol($usuarioLab, 'Docente Componente', $laboratorio->id_contexto);
        $ayudante = $this->usuario();

        $this->actingAs($this->titular)
            ->post($this->rutaDocente(), ['id_usuario' => $ayudante->id_usuario])
            ->assertSessionHasNoErrors();
        $this->otorgar($ayudante, Permissions::ACTIVIDADES_CREAR, $this->catedra->id_contexto);

        // El del Laboratorio no puede quitar al ayudante de la Cátedra.
        $this->actingAs($usuarioLab)
            ->delete(route('docente.cursos.ayudantes.destroy', [$this->curso, $ayudante]))
            ->assertSessionHasErrors('id_usuario');
        $this->assertSame([(int) $this->catedra->id_contexto], $this->contextosAyudante($ayudante));

        $this->actingAs($this->titular)
            ->delete(route('docente.cursos.ayudantes.destroy', [$this->curso, $ayudante]))
            ->assertSessionHasNoErrors();

        $this->assertSame([], $this->contextosAyudante($ayudante));
        $this->assertFalse($ayudante->fresh()->hasPermission(Permissions::ACTIVIDADES_CREAR, $this->catedra->id_contexto));
    }

    public function test_el_ayudante_de_una_componente_cuenta_como_ayudante_del_curso(): void
    {
        [, $docenteLab] = $this->docente();
        $this->componente('Laboratorio', $docenteLab);
        $ayudante = $this->usuario();

        $this->actingAs($this->titular)
            ->post($this->rutaDocente(), ['id_usuario' => $ayudante->id_usuario])
            ->assertSessionHasNoErrors();

        $servicio = app(AyudantesCurso::class);
        $this->assertTrue($servicio->esAyudanteDe($ayudante, $this->curso));
        $this->assertContains((int) $this->curso->id_curso, $servicio->idsCursosDe($ayudante));

        // Y la matriz de delegación lo ofrece como integrante.
        $miembros = app(PermisosCursoService::class)->miembrosDelCurso($this->curso);
        $this->assertTrue($miembros->contains(fn ($m) => $m['id_usuario'] === (int) $ayudante->id_usuario && $m['es_ayudante']));
    }

    // ── Piezas ───────────────────────────────────────────────────────────────

    private function rutaDocente(): string
    {
        return route('docente.cursos.ayudantes.store', $this->curso);
    }

    /** @return int[] */
    private function contextosAyudante(Usuario $user): array
    {
        return UsuarioRolAsignacion::where('id_usuario', $user->id_usuario)
            ->where('id_rol', Rol::where('nombre', 'Ayudante')->value('id_rol'))
            ->where('esta_activo', true)
            ->where('fue_eliminado', false)
            ->orderBy('id_contexto')
            ->pluck('id_contexto')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    private function usuario(): Usuario
    {
        return Usuario::factory()->create([
            'fecha_cambio_passhash' => now(),
            'fecha_verificacion_email' => now(),
        ]);
    }

    /** @return array{0: Usuario, 1: Docente} */
    private function docente(): array
    {
        $user = $this->usuario();

        return [$user, Docente::factory()->create(['id_usuario' => $user->id_usuario])];
    }

    private function administrador(): Usuario
    {
        $admin = Usuario::where('username', 'superadmin')->firstOrFail();
        $admin->fecha_cambio_passhash = now();
        $admin->fecha_verificacion_email = now();
        $admin->save();

        return $admin;
    }

    private function crearCurso(Docente $titular): Curso
    {
        $curso = Curso::create([
            'id_asignacion_plan' => AsignacionPlan::firstOrFail()->id_asignacion_plan,
            'id_docente_titular' => $titular->id_docente,
            'cod_curso' => random_int(800000, 899999),
            'nombre' => 'Curso Registro Ayudantes',
            'fecha_inicio' => now()->toDateString(),
            'fecha_fin' => now()->addMonths(6)->toDateString(),
            'semestre_real' => 1,
            'agno_real' => 2099,
            'indice_grupo' => 1,
            'estado_interno' => 'ABIERTO',
            'es_plantilla' => false,
        ]);

        return $curso->refresh();
    }

    private function componente(string $tipo, Docente $titular): Componente
    {
        $componente = Componente::create([
            'id_curso' => $this->curso->id_curso,
            'id_tipo_componente' => TipoComponente::firstOrCreate(['tipo' => $tipo])->id_tipo_componente,
            'total_alumnos' => 30,
            'genera_acta' => true,
            'porcentaje_aprobacion' => 100,
            'aprobacion_obligatoria' => true,
            'porcentaje_asistencia_obligatoria' => 75,
        ]);
        $componente->refresh();

        DocenteComponente::create([
            'id_componente' => $componente->id_componente,
            'id_docente' => $titular->id_docente,
            'es_titular' => true,
        ]);

        return $componente;
    }

    private function asignarRol(Usuario $user, string $rol, int $idContexto): void
    {
        UsuarioRolAsignacion::create([
            'id_usuario' => $user->id_usuario,
            'id_rol' => Rol::where('nombre', $rol)->firstOrFail()->id_rol,
            'id_contexto' => $idContexto,
            'asignado_por' => $user->id_usuario,
            'fecha_inicio_planificada' => now()->subMinute(),
            'fecha_fin_planificada' => now()->addYears(5),
            'esta_activo' => true,
            'creado_por' => $user->id_usuario,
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
