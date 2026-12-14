<?php

namespace Tests\Feature\Permissions;

use App\Enums\DB\TipoActividad;
use App\Http\Middleware\ForcePasswordChange;
use App\Models\Administrativo\AsignacionPlan;
use App\Models\Agenda\Actividad;
use App\Models\Agenda\ActividadAsignadaGrupo;
use App\Models\Curso\Acta;
use App\Models\Curso\Componente;
use App\Models\Curso\Curso;
use App\Models\Curso\DocenteComponente;
use App\Models\Curso\InscripcionCurso;
use App\Models\Curso\TipoComponente;
use App\Models\Curso\Unidad;
use App\Models\Usuario\Docente;
use App\Models\Usuario\Estudiante;
use App\Models\Usuario\Rol;
use App\Models\Usuario\Usuario;
use App\Models\Usuario\UsuarioRolAsignacion;
use App\Services\Agenda\GrupoIndividualService;
use App\Services\Authorization\RolesPermissionsConfigSyncService;
use App\Services\Curso\ExamenActividadService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * El examen lo califica quien tiene `actividades:evaluar` en su componente,
 * también el ayudante (decisión del usuario del 2026-12-14, que reemplaza la
 * del 2026-12-09). Lo que llega a Intranet sigue en manos del docente: enviar
 * el acta y rellenar con 1.0 quedan para los titulares firmantes del curso
 * (ActaPolicy).
 */
class ExamenLoCalificaQuienEvaluaTest extends TestCase
{
    use DatabaseTransactions;

    private Usuario $titular;
    private Usuario $ayudante;
    private Curso $curso;
    private Componente $catedra;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->withoutMiddleware(ForcePasswordChange::class);
        app(RolesPermissionsConfigSyncService::class)->syncAll(['Docente Titular', 'Docente Componente', 'Ayudante']);

        $this->titular = $this->usuario();
        $docente = Docente::factory()->create(['id_usuario' => $this->titular->id_usuario]);

        $this->curso = Curso::create([
            'id_asignacion_plan' => AsignacionPlan::firstOrFail()->id_asignacion_plan,
            'id_docente_titular' => $docente->id_docente,
            'cod_curso' => random_int(800000, 899999),
            'nombre' => 'Curso Examen del Docente',
            'fecha_inicio' => now()->toDateString(),
            'fecha_fin' => now()->addMonths(6)->toDateString(),
            'semestre_real' => 1,
            'agno_real' => 2099,
            'indice_grupo' => 1,
            'estado_interno' => 'ABIERTO',
            'es_plantilla' => false,
        ])->refresh();
        $this->asignarRol($this->titular, 'Docente Titular', $this->curso->id_contexto);

        $this->catedra = Componente::create([
            'id_curso' => $this->curso->id_curso,
            'id_tipo_componente' => TipoComponente::firstOrCreate(['tipo' => 'Cátedra'])->id_tipo_componente,
            'total_alumnos' => 30,
            'genera_acta' => true,
            'porcentaje_aprobacion' => 100,
            'aprobacion_obligatoria' => true,
            'porcentaje_asistencia_obligatoria' => 75,
        ])->refresh();
        DocenteComponente::create([
            'id_componente' => $this->catedra->id_componente,
            'id_docente' => $docente->id_docente,
            'es_titular' => true,
        ]);
        // Las notas del componente las pone quien tiene «Docente Componente» en él.
        $this->asignarRol($this->titular, 'Docente Componente', $this->catedra->id_contexto);

        // Ayudante del curso completo: el rol trae `actividades:evaluar`.
        $this->ayudante = $this->usuario();
        $this->asignarRol($this->ayudante, 'Ayudante', $this->curso->id_contexto);

        $alumno = $this->usuario();
        InscripcionCurso::create([
            'id_curso' => $this->curso->id_curso,
            'id_estudiante' => Estudiante::factory()->create(['id_usuario' => $alumno->id_usuario])->id_estudiante,
            'estado_inscripcion' => 'INSCRITO',
            'fecha_inscripcion' => now()->toDateString(),
        ]);
    }

    public function test_el_ayudante_pone_la_nota_del_examen(): void
    {
        [$examen, $grupo] = $this->examenVisible();

        $this->actingAs($this->ayudante)
            ->post($this->rutaEvaluacion($examen, $grupo), ['nota' => 5.0, 'mensaje' => 'Examen'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertSame(5.0, (float) $grupo->fresh()->nota);
    }

    public function test_la_hoja_del_examen_le_ofrece_calificar_al_ayudante(): void
    {
        [$examen] = $this->examenVisible();
        $ruta = route('docente.cursos.actividades.evaluacion', [$this->curso, $examen]);

        $this->actingAs($this->ayudante)->get($ruta)->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('actividad.puede.evaluar', true));
    }

    public function test_el_ayudante_no_envia_el_acta_ni_rellena_con_la_minima(): void
    {
        $this->assertFalse($this->ayudante->can('enviar', [Acta::class, $this->curso]));
        $this->assertFalse($this->ayudante->can('rellenarMinimas', [Acta::class, $this->curso]));

        $this->assertTrue($this->titular->can('enviar', [Acta::class, $this->curso]));
        $this->assertTrue($this->titular->can('rellenarMinimas', [Acta::class, $this->curso]));
    }

    public function test_el_docente_titular_pone_la_nota_del_examen(): void
    {
        [$examen, $grupo] = $this->examenVisible();

        $this->actingAs($this->titular)
            ->post($this->rutaEvaluacion($examen, $grupo), ['nota' => 5.5, 'mensaje' => 'Examen'])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertSame(5.5, (float) $grupo->fresh()->nota);
    }

    /** @return array{0: Actividad, 1: ActividadAsignadaGrupo} */
    private function examenVisible(): array
    {
        $examen = app(ExamenActividadService::class)->asegurarExamenParaComponente($this->catedra);
        $examen->update(['visible' => true]);

        return [$examen, $this->grupoDe($examen)];
    }

    /** @return array{0: Actividad, 1: ActividadAsignadaGrupo} */
    private function formativaVisible(): array
    {
        $unidad = Unidad::create(['id_curso' => $this->curso->id_curso, 'num_unidad' => 1, 'nombre' => 'Unidad 1']);
        $formativa = Actividad::create([
            'nombre' => 'Avance 1',
            'fecha_limite' => now()->addWeek()->toDateString(),
            'visible' => true,
            'ponderacion' => 0,
            'exigencia' => 60,
            'tipo_actividad' => TipoActividad::FORMATIVA->value,
            'tipo_entrega' => 'presencial',
            'es_grupal' => false,
            'max_integrantes' => 1,
            'es_plantilla' => false,
            'id_componente' => $this->catedra->id_componente,
            'id_unidad' => $unidad->id_unidad,
        ]);

        return [$formativa, $this->grupoDe($formativa)];
    }

    private function grupoDe(Actividad $actividad): ActividadAsignadaGrupo
    {
        (new GrupoIndividualService)->asegurarGruposDelCurso($this->curso, $actividad);

        return ActividadAsignadaGrupo::where('id_actividad', $actividad->id_actividad)->firstOrFail();
    }

    private function rutaEvaluacion(Actividad $actividad, ActividadAsignadaGrupo $grupo): string
    {
        return route('docente.cursos.actividades.grupos.evaluacion', [
            $this->curso,
            $actividad,
            $grupo->id_actividad_asignada_grupo,
        ]);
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
            'asignado_por' => $user->id_usuario,
            'fecha_inicio_planificada' => now()->subMinute(),
            'fecha_fin_planificada' => now()->addYears(5),
            'esta_activo' => true,
            'creado_por' => $user->id_usuario,
        ]);
    }
}
