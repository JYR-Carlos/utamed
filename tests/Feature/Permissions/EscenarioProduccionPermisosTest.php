<?php

namespace Tests\Feature\Permissions;

use App\Enums\DB\TipoMensaje;
use App\Http\Middleware\IsDocente;
use App\Models\Agenda\Actividad;
use App\Models\Agenda\ActividadAsignadaGrupo;
use App\Models\Agenda\IntegranteGrupo;
use App\Models\Curso\Componente;
use App\Models\Curso\Curso;
use App\Models\Curso\Programa;
use App\Models\Usuario\Estudiante;
use App\Models\Usuario\Permiso;
use App\Models\Usuario\Rol;
use App\Models\Usuario\Usuario;
use App\Models\Usuario\UsuarioPermisoEspecial;
use App\Models\Usuario\UsuarioRolAsignacion;
use App\Services\Authorization\PermissionValidator;
use App\Services\Authorization\RolesPermissionsConfigSyncService;
use App\Services\UserCoursesService;
use App\Support\CoursePermissionGraph;
use App\Support\Permissions;
use Database\Seeders\EscenarioProduccionPermisosSeeder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Escenario espejo de producción (auditoría de permisos del 2026-12-01).
 *
 * setUp() arma, con {@see EscenarioProduccionPermisosSeeder::construir()} y un
 * sufijo propio, la topología tal como estaba en producción ANTES de la
 * migración 25 (los perfiles están descritos en el seeder). Además el rol
 * Colegiado arrastra un permiso de más que la sincronización debe podar; eso
 * va sólo aquí porque toca el rol de todos.
 *
 * Cada test aplica la migración 25 real (sincronización + backfill) dentro de
 * la transacción y vacía la caché, igual que el runbook de despliegue.
 */
class EscenarioProduccionPermisosTest extends TestCase
{
    use DatabaseTransactions;

    private Usuario $superAdmin;
    private Usuario $titularGlobal;
    private Usuario $dobleRol;
    private Usuario $otroComponente;
    private Usuario $colegiadoPuro;
    private Usuario $ayudante;

    private Curso $cursoA;
    private Curso $cursoB;
    private Componente $catedraA;
    private Componente $labA;
    private Componente $catedraB;
    private Componente $labB;

    private Actividad $actCatedraA;
    private Actividad $actLabA;
    private Actividad $actCatedraB;
    private Actividad $actLabB;
    private ActividadAsignadaGrupo $grupoLabB;
    private IntegranteGrupo $integranteLabB;

    private int $idContextoGlobal;

    /** Payload BASICO con el que se creó el programa vigente del Curso A. */
    private array $seccionesProgramaA;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $e = app(EscenarioProduccionPermisosSeeder::class)->construir('_' . Str::lower(Str::random(6)));
        foreach ($e as $propiedad => $valor) {
            $this->{$propiedad} = $valor;
        }

        // El Colegiado traía un permiso de más (delegable) que la sincronización poda.
        DB::table('usuario.asignacion_rol_permiso')->updateOrInsert(
            [
                'id_rol'     => Rol::where('nombre', 'Docente Componente Colegiado')->value('id_rol'),
                'id_permiso' => $this->idPermiso(Permissions::ACTIVIDADES_EVALUAR),
            ],
            ['puede_delegar_permiso' => true]
        );

        Cache::flush();
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 1. Antes y después de la migración 25: integridad
    // ═══════════════════════════════════════════════════════════════════════

    public function test_la_migracion_25_rellena_los_roles_de_componente_y_poda_el_colegiado(): void
    {
        // Antes: el colegiado puro no tiene ningún rol, así que /dashboard lo
        // manda a «sin rol» (lo que veía el colegiado real en producción).
        $this->assertFalse($this->tieneRol($this->colegiadoPuro, 'Docente Componente Colegiado', $this->labB));
        $this->actingAs($this->colegiadoPuro)->get('/dashboard')->assertRedirect(route('sin-rol'));

        $this->aplicarMigracion25();

        // Cada docente_componente tiene el rol que le corresponde en su componente.
        $esperados = [
            [$this->otroComponente, $this->catedraA, 'Docente Componente'],
            [$this->dobleRol, $this->catedraA, 'Docente Componente Colegiado'],
            [$this->dobleRol, $this->labA, 'Docente Componente'],
            [$this->dobleRol, $this->catedraB, 'Docente Componente'],
            [$this->titularGlobal, $this->labB, 'Docente Componente'],
            [$this->colegiadoPuro, $this->labB, 'Docente Componente Colegiado'],
        ];
        foreach ($esperados as [$usuario, $componente, $rol]) {
            $this->assertTrue(
                $this->tieneRol($usuario, $rol, $componente),
                "{$usuario->username} debería tener «{$rol}» en el componente {$componente->id_componente}"
            );
        }
        $this->assertFalse($this->tieneRol($this->otroComponente, 'Docente Componente', $this->labA));

        // Ningún rol de componente activo fuera de un contexto de componente.
        $fuera = DB::table('usuario.usuario_rol_asignacion as ura')
            ->join('usuario.rol as r', 'r.id_rol', '=', 'ura.id_rol')
            ->join('usuario.contexto as ctx', 'ctx.id_contexto', '=', 'ura.id_contexto')
            ->join('usuario.tipo_contexto as tc', 'tc.id_tipo_contexto', '=', 'ctx.id_tipo_contexto')
            ->whereIn('r.nombre', ['Docente Componente', 'Docente Componente Colegiado'])
            ->where('ura.esta_activo', true)
            ->where('tc.categoria', '<>', 'componente')
            ->count();
        $this->assertSame(0, $fuera);

        // Sin asignaciones activas duplicadas para los actores del escenario.
        $duplicadas = DB::table('usuario.usuario_rol_asignacion')
            ->select('id_usuario', 'id_rol', 'id_contexto')
            ->whereIn('id_usuario', $this->idsActores())
            ->where('esta_activo', true)
            ->where('fue_eliminado', false)
            ->groupBy('id_usuario', 'id_rol', 'id_contexto')
            ->havingRaw('count(*) > 1')
            ->get()
            ->count();
        $this->assertSame(0, $duplicadas);

        // El Colegiado queda en su piso mínimo, nada delegable.
        $colegiado = DB::table('usuario.asignacion_rol_permiso as arp')
            ->join('usuario.permiso as p', 'p.id_permiso', '=', 'arp.id_permiso')
            ->join('usuario.rol as r', 'r.id_rol', '=', 'arp.id_rol')
            ->where('r.nombre', 'Docente Componente Colegiado')
            ->pluck('arp.puede_delegar_permiso', 'p.slug');
        $this->assertSame(['componentes:ver', 'cursos:ver'], $colegiado->keys()->sort()->values()->all());
        $this->assertTrue($colegiado->every(fn ($delegable) => !$delegable));

        $this->assertTrue(app(RolesPermissionsConfigSyncService::class)->auditDatabaseDrift()['in_sync']);

        // La 25 no regulariza al titular con DT global: eso es un paso manual del runbook.
        $this->assertFalse($this->tieneRolEnContexto($this->titularGlobal, 'Docente Titular', $this->cursoB->id_contexto));

        // Después: el colegiado puro llega a su ambiente.
        $this->actingAs($this->colegiadoPuro)->get('/dashboard')->assertRedirect(route('docente.dashboard'));
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 2. Seguridad (Fase 1.1)
    // ═══════════════════════════════════════════════════════════════════════

    public function test_la_delegabilidad_no_cruza_de_un_curso_a_otro(): void
    {
        $this->aplicarMigracion25();
        $validator = app(PermissionValidator::class);

        $porContexto = $validator->resolveDelegableSlugsByContexts(
            $this->dobleRol,
            [$this->cursoA->id_contexto, $this->cursoB->id_contexto],
            Permissions::cases()
        );
        $this->assertContains(Permissions::CURSOS_PROGRAMAS_AGREGAR->value, $porContexto[$this->cursoA->id_contexto]);
        $this->assertSame([], array_values(array_filter(
            $porContexto[$this->cursoB->id_contexto],
            fn (string $slug) => str_starts_with($slug, 'cursos')
        )));

        // Con `cursos:editar` (no delegable) en el Curso B puede abrir la gestión
        // del equipo, pero lo que se le ofrece delegar ahí no incluye lo que sólo
        // delega como titular del Curso A. Antes se mezclaban todos sus roles.
        $this->otorgar($this->dobleRol, Permissions::CURSOS_EDITAR, $this->cursoB->id_contexto);

        $respuesta = $this->actingAs($this->dobleRol)
            ->getJson(route('docente.cursos.team.permissions', [$this->cursoB, $this->colegiadoPuro]))
            ->assertOk();

        $ofrecidos = collect($respuesta->json('available_permissions') ?? [])->flatten(1)->pluck('slug');

        // Control: en el Curso A, donde sí es titular, se le ofrecen.
        $enCursoA = collect($this->actingAs($this->dobleRol)
            ->getJson(route('docente.cursos.team.permissions', [$this->cursoA, $this->otroComponente]))
            ->assertOk()
            ->json('available_permissions') ?? [])->flatten(1)->pluck('slug');
        $this->assertContains(Permissions::CURSOS_PROGRAMAS_AGREGAR->value, $enCursoA->all());

        $this->assertFalse(
            $ofrecidos->contains(fn ($slug) => str_starts_with((string) $slug, 'cursos/programas')),
            'Se ofrecen permisos del syllabus del Curso A en el Curso B: ' . $ofrecidos->implode(', ')
        );
    }

    public function test_el_ayudante_con_cursos_editar_no_entra_en_la_rama_de_administrador(): void
    {
        $this->aplicarMigracion25();
        $this->otorgar($this->ayudante, Permissions::CURSOS_EDITAR, $this->cursoA->id_contexto);

        // IsDocente lo frenaría antes (no tiene ficha docente); se quita para
        // probar la regla del propio controlador.
        $this->actingAs($this->ayudante)
            ->withoutMiddleware(IsDocente::class)
            ->post(route('docente.cursos.team.store', $this->cursoA), [
                'id_usuario' => $this->colegiadoPuro->id_usuario,
                'role_name'  => 'Docente Titular',
            ])
            ->assertSessionHas('error', 'Como docente solo puedes asignar el rol de Ayudante.');

        $this->assertFalse($this->tieneRolEnContexto($this->colegiadoPuro, 'Docente Titular', $this->cursoA->id_contexto));
    }

    public function test_las_actividades_se_autorizan_por_su_componente(): void
    {
        $this->aplicarMigracion25();

        // Titular de la Cátedra A: ve los grupos de su componente, no los del Laboratorio A.
        $this->actingAs($this->otroComponente)
            ->getJson(route('docente.cursos.actividades.grupos.list', [$this->cursoA, $this->actCatedraA]))
            ->assertOk();
        $this->actingAs($this->otroComponente)
            ->getJson(route('docente.cursos.actividades.grupos.list', [$this->cursoA, $this->actLabA]))
            ->assertForbidden();

        // Las décimas individuales son calificar: `grupos:editar` no alcanza.
        $this->otorgar($this->colegiadoPuro, Permissions::ACTIVIDADES_GRUPOS_EDITAR, $this->labB->id_contexto);
        $ruta = route('docente.cursos.actividades.integrantes.update', [
            $this->cursoB,
            $this->actLabB,
            $this->grupoLabB->id_actividad_asignada_grupo,
            $this->integranteLabB->id_asignado_actividad,
        ]);

        $this->actingAs($this->colegiadoPuro)->put($ruta, ['diferencia_decimas' => 0.5])->assertForbidden();

        $this->otorgar($this->colegiadoPuro, Permissions::ACTIVIDADES_EVALUAR, $this->labB->id_contexto);

        $this->actingAs($this->colegiadoPuro)->put($ruta, ['diferencia_decimas' => 0.5])
            ->assertRedirect()
            ->assertSessionHas('success');
        $this->assertEquals(0.5, (float) $this->integranteLabB->fresh()->diferencia_decimas);
    }

    public function test_curso_permisos_exige_miembro_componente_del_curso_y_respeta_el_deny(): void
    {
        $this->aplicarMigracion25();

        // Syllabus: el destinatario debe ser docente del curso.
        $this->actingAs($this->dobleRol)
            ->postJson(route('docente.cursos.permisos-syllabus.sync', $this->cursoA), [
                'id_usuario' => $this->colegiadoPuro->id_usuario,
                'slug'       => Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_1->value,
                'otorgar'    => true,
            ])
            ->assertForbidden();

        // Componente de otro curso con el {curso} de la URL equivocado.
        $this->actingAs($this->dobleRol)
            ->getJson(route('docente.cursos.componentes.permisos.index', [$this->cursoA, $this->catedraB]))
            ->assertNotFound();

        // El titular de la Cátedra A delega a su colega por RelBAC...
        $sync = fn (string $slug) => $this->actingAs($this->otroComponente)
            ->postJson(route('docente.cursos.componentes.permisos.sync', [$this->cursoA, $this->catedraA]), [
                'id_usuario' => $this->dobleRol->id_usuario,
                'slug'       => $slug,
                'otorgar'    => true,
            ]);

        $sync(Permissions::ACTIVIDADES_EDITAR->value)->assertOk()->assertJson(['ok' => true]);

        // ...y un DENY explícito se lo quita aunque docente_componente diga es_titular.
        $this->otorgar($this->otroComponente, Permissions::ACTIVIDADES_EVALUAR, $this->catedraA->id_contexto, permitido: false);
        $sync(Permissions::ACTIVIDADES_EVALUAR->value)->assertForbidden();
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 3. Flujos (Fase 1.3)
    // ═══════════════════════════════════════════════════════════════════════

    public function test_el_colegiado_puro_llega_a_su_curso(): void
    {
        $this->aplicarMigracion25();

        $this->actingAs($this->colegiadoPuro)->get('/dashboard')->assertRedirect(route('docente.dashboard'));

        $cursos = app(UserCoursesService::class)->getDocenteCourses($this->colegiadoPuro);
        $this->assertContains($this->cursoB->id_curso, array_column($cursos, 'id_curso'));
        $this->assertNotContains($this->cursoA->id_curso, array_column($cursos, 'id_curso'));

        // Con el piso mínimo no ve la nómina (PERM-10): el curso lo lleva a lo
        // que sí abre como profesor del curso, el programa.
        $this->actingAs($this->colegiadoPuro)->get(route('docente.cursos.show', $this->cursoB))
            ->assertRedirect("/docente/cursos/{$this->cursoB->id_curso}/programa");
        $this->actingAs($this->colegiadoPuro)->get(route('docente.cursos.programa.show', $this->cursoB))->assertOk();
        $this->actingAs($this->colegiadoPuro)->get(route('docente.cursos.show', $this->cursoA))->assertForbidden();
    }

    public function test_el_programa_vigente_se_guarda_con_un_solo_modulo(): void
    {
        $this->aplicarMigracion25();

        $cambiarSeccionI = function (string $nombre): array {
            $secciones = $this->seccionesProgramaA;
            $secciones['I']['contenido']['nombre_asignatura'] = $nombre;

            return ['syllabus_type' => 'simplified', 'secciones' => $secciones];
        };

        // Docente con sólo el módulo 1 delegado (sin `agregar`).
        $this->otorgar($this->otroComponente, Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_1, $this->cursoA->id_contexto);

        $this->actingAs($this->otroComponente)
            ->postJson(route('docente.cursos.programa.store', $this->cursoA), $cambiarSeccionI('Editado por el docente'))
            ->assertOk();
        $this->assertSame('Editado por el docente', $this->nombreEnProgramaVigente($this->cursoA));

        // Con el módulo 1 no puede cambiar la sección II.
        $conSeccionII = $cambiarSeccionI('Editado por el docente');
        $conSeccionII['secciones']['II']['contenido']['texto'] = 'Presentación ajena';
        $this->actingAs($this->otroComponente)
            ->postJson(route('docente.cursos.programa.store', $this->cursoA), $conSeccionII)
            ->assertForbidden();

        // El ayudante, por su ruta, con el mismo módulo.
        $this->otorgar($this->ayudante, Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_1, $this->cursoA->id_contexto);

        $this->actingAs($this->ayudante)
            ->postJson(route('ayudante.cursos.programa.update', $this->cursoA), $cambiarSeccionI('Editado por el ayudante'))
            ->assertOk();
        $this->assertSame('Editado por el ayudante', $this->nombreEnProgramaVigente($this->cursoA));
    }

    public function test_evaluacion_y_recordatorios_se_abren_por_permiso(): void
    {
        $this->aplicarMigracion25();

        $evaluacion = fn (Usuario $u, Curso $c, Actividad $a) => $this->actingAs($u)
            ->get(route('docente.cursos.actividades.evaluacion', [$c, $a]));

        // El colegiado no ve la evaluación hasta que se le delega algo de ella...
        $evaluacion($this->colegiadoPuro, $this->cursoB, $this->actLabB)->assertForbidden();

        // ...y para verla no hace falta `evaluar`: basta descargar entregas o ver grupos.
        $this->otorgar($this->colegiadoPuro, Permissions::ACTIVIDADES_DESCARGAR_ENTREGAS, $this->labB->id_contexto);
        $evaluacion($this->colegiadoPuro, $this->cursoB, $this->actLabB)->assertOk();

        $this->otorgar($this->otroComponente, Permissions::ACTIVIDADES_GRUPOS_VER, $this->labA->id_contexto);
        $evaluacion($this->otroComponente, $this->cursoA, $this->actLabA)->assertOk();

        // Recordatorios: el docente de la Cátedra B no es titular del Curso B.
        $this->assertNotSame($this->dobleRol->docente->id_docente, $this->cursoB->id_docente_titular);
        $antes = DB::table('agenda.agenda')
            ->join('agenda.actividad_asignada_grupo as g', 'g.id_actividad_asignada_grupo', '=', 'agenda.agenda.id_actividad_asignada_grupo')
            ->where('g.id_actividad', $this->actCatedraB->id_actividad)
            ->count();

        $this->actingAs($this->dobleRol)
            ->post(route('docente.mensajes.send', [$this->cursoB, $this->actCatedraB]), [
                'mensaje' => 'Recuerden subir el control.',
                'destino' => 'todos',
            ])
            ->assertSessionHas('success');

        $despues = DB::table('agenda.agenda')
            ->join('agenda.actividad_asignada_grupo as g', 'g.id_actividad_asignada_grupo', '=', 'agenda.agenda.id_actividad_asignada_grupo')
            ->where('g.id_actividad', $this->actCatedraB->id_actividad)
            ->count();
        $this->assertSame($antes + 1, $despues);

        // Sin `enviar_recordatorios` en el componente, no.
        $this->actingAs($this->colegiadoPuro)
            ->post(route('docente.mensajes.send', [$this->cursoB, $this->actLabB]), [
                'mensaje' => 'Hola',
                'destino' => 'todos',
            ])
            ->assertForbidden();
    }

    /**
     * La hoja de la actividad y la mensajería del curso dibujan cada acción con
     * la misma regla que su endpoint: lo que `puede` ofrece, el servidor lo acepta.
     */
    public function test_la_vista_solo_ofrece_lo_que_el_servidor_acepta(): void
    {
        $this->aplicarMigracion25();

        // Sólo descargar entregas en el Lab B: abre la hoja, pero no califica,
        // no escribe, no da holgura (ni personal ni a todo el curso).
        $this->otorgar($this->colegiadoPuro, Permissions::ACTIVIDADES_DESCARGAR_ENTREGAS, $this->labB->id_contexto);

        $this->actingAs($this->colegiadoPuro)
            ->get(route('docente.cursos.actividades.evaluacion', [$this->cursoB, $this->actLabB]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('actividad.puede.descargar_entregas', true)
                ->where('actividad.puede.evaluar', false)
                ->where('actividad.puede.dar_feedback', false)
                ->where('actividad.puede.editar_grupos', false)
                ->where('actividad.puede.holgura_curso', false)
                ->where('curso.puede_gestionar_equipo', false)
            );

        $this->actingAs($this->colegiadoPuro)
            ->patch(route('docente.cursos.actividades.holgura.update', [$this->cursoB, $this->actLabB]), [
                'nro_dias_adicionales_para_bloqueo' => 2,
            ])
            ->assertForbidden();

        // El DT (en global) gestiona el Curso B: la holgura general se le ofrece y se le acepta.
        $this->actingAs($this->titularGlobal)
            ->get(route('docente.cursos.actividades.evaluacion', [$this->cursoB, $this->actLabB]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('actividad.puede.holgura_curso', true)
                ->where('actividad.puede.dar_feedback', true)
                ->where('curso.puede_gestionar_equipo', true)
            );

        $this->actingAs($this->titularGlobal)
            ->patch(route('docente.cursos.actividades.holgura.update', [$this->cursoB, $this->actLabB]), [
                'nro_dias_adicionales_para_bloqueo' => 2,
            ])
            ->assertSessionHas('success');

        // La lista ya no le abre «Nueva actividad» al titular por serlo: tras la
        // migración 25 la recibe por el rol de su componente; el colegiado, no.
        $crearEnLabB = fn (Usuario $u) => in_array(
            Permissions::ACTIVIDADES_CREAR->value,
            $this->actingAs($u)
                ->get(route('docente.cursos.actividades.index', $this->cursoB))
                ->assertOk()
                ->viewData('page')['props']['curso']['userPermissionsByComponent'][$this->labB->id_componente] ?? [],
            true
        );
        $this->assertTrue($crearEnLabB($this->titularGlobal));
        $this->assertFalse($crearEnLabB($this->colegiadoPuro));

        // Mensajería del curso: el hilo del Lab B queda en sólo lectura hasta
        // que se delega `dar_feedback`, y entonces el feedback se acepta.
        $estudiante = Estudiante::findOrFail($this->integranteLabB->id_estudiante);
        DB::table('agenda.agenda')->insert([
            'mensaje'                     => 'Profe, una consulta.',
            'id_usuario_emisor'           => $estudiante->id_usuario,
            'id_actividad_asignada_grupo' => $this->grupoLabB->id_actividad_asignada_grupo,
            'tipo_mensaje'                => TipoMensaje::MENSAJE_AL_PROFESOR->value,
            'fecha_envio'                 => now(),
        ]);
        $hilo = fn () => $this->actingAs($this->colegiadoPuro)
            ->getJson(route('docente.cursos.estudiantes.mensajes', [$this->cursoB, $estudiante->id_estudiante]))
            ->assertOk()
            ->json('0');

        $this->assertFalse($hilo()['puede_responder']);
        $this->assertTrue($hilo()['puede_abrir']);

        $this->otorgar($this->colegiadoPuro, Permissions::ACTIVIDADES_DAR_FEEDBACK, $this->labB->id_contexto);
        $this->assertTrue($hilo()['puede_responder']);

        $this->actingAs($this->colegiadoPuro)
            ->post(route('docente.cursos.grupos.feedback', [$this->cursoB, $this->grupoLabB->id_actividad_asignada_grupo]), [
                'mensaje' => 'Respondo por el laboratorio.',
            ])
            ->assertSessionHas('success');
    }

    public function test_la_matriz_delegable_no_expone_permisos_muertos(): void
    {
        $this->aplicarMigracion25();

        $muertos = [
            Permissions::CURSOS_ELIMINAR,
            Permissions::CURSOS_INSCRIPCIONES_VER,
            Permissions::CURSOS_UNIDADES_VER,
            Permissions::CURSOS_UNIDADES_CREAR,
            Permissions::CURSOS_UNIDADES_CREAR_PLANTILLA,
            Permissions::CURSOS_UNIDADES_EDITAR,
            Permissions::CURSOS_UNIDADES_ELIMINAR,
            Permissions::ACTIVIDADES_CREAR_PLANTILLA,
            Permissions::ACTIVIDADES_SUBIR_ENTREGAS,
            // El de componente que el grafo de dependencias todavía traía. La
            // nómina (componentes/inscripciones:ver) sí se delega.
            Permissions::COMPONENTES_EDITAR,
        ];

        foreach ($muertos as $permiso) {
            $this->assertNotContains($permiso->value, CoursePermissionGraph::delegableSlugs());

            // El titular los tiene (varios como delegables) y aun así no se aceptan.
            $this->actingAs($this->dobleRol)
                ->post(route('docente.cursos.delegacion-permisos.toggle', $this->cursoA), [
                    'id_usuario'  => $this->otroComponente->id_usuario,
                    'slug'        => $permiso->value,
                    'otorgar'     => true,
                    'id_contexto' => $this->cursoA->id_contexto,
                ])
                ->assertSessionHasErrors(['slug']);
        }

        $validator = app(PermissionValidator::class);
        $matriz = CoursePermissionGraph::delegableSlugs();
        $this->assertTrue($validator->hasAnyDelegableInCourse($this->dobleRol, $this->cursoB, $matriz));
        $this->assertFalse($validator->hasAnyDelegableInCourse($this->colegiadoPuro, $this->cursoB, $matriz));
    }

    // ═══════════════════════════════════════════════════════════════════════
    // 4. Caché (CACHE_STORE=database en producción)
    // ═══════════════════════════════════════════════════════════════════════

    public function test_un_cambio_directo_en_bd_se_ve_recien_al_vaciar_la_cache(): void
    {
        $this->aplicarMigracion25();
        $validator = app(PermissionValidator::class);

        // El DT en global alcanza a cualquier curso, también al Curso A, que no es suyo.
        $this->assertTrue($validator->validate($this->titularGlobal, Permissions::CURSOS_EDITAR, $this->cursoA));

        // Paso del runbook: mover ese rol al contexto de su curso con un UPDATE
        // directo (como hacen las migraciones, sin eventos de modelo).
        $dtId = Rol::where('nombre', 'Docente Titular')->value('id_rol');
        DB::table('usuario.usuario_rol_asignacion')
            ->where('id_usuario', $this->titularGlobal->id_usuario)
            ->where('id_rol', $dtId)
            ->where('id_contexto', $this->idContextoGlobal)
            ->update(['id_contexto' => $this->cursoB->id_contexto]);

        // Sin vaciar la caché la respuesta sigue siendo la vieja (hasta el TTL):
        // por eso `php artisan cache:clear` es obligatorio tras migrar.
        $this->assertTrue($validator->validate($this->titularGlobal, Permissions::CURSOS_EDITAR, $this->cursoA));

        Cache::flush();

        $this->assertFalse($validator->validate($this->titularGlobal, Permissions::CURSOS_EDITAR, $this->cursoA));
        $this->assertTrue($validator->validate($this->titularGlobal, Permissions::CURSOS_EDITAR, $this->cursoB));
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Helpers
    // ═══════════════════════════════════════════════════════════════════════

    private function aplicarMigracion25(): void
    {
        $migracion = require base_path('database/migrations/25_unificar_dt_y_backfill_roles_componente.php');
        $migracion->up();

        Cache::flush();
    }

    /** Permiso individual (o DENY con $permitido = false); el modelo invalida la caché del usuario. */
    private function otorgar(Usuario $usuario, Permissions $permiso, int $idContexto, bool $permitido = true): void
    {
        UsuarioPermisoEspecial::create([
            'id_usuario'               => $usuario->id_usuario,
            'id_permiso'               => $this->idPermiso($permiso),
            'id_contexto'              => $idContexto,
            'esta_permitido'           => $permitido,
            'puede_delegar'            => false,
            'fecha_inicio_planificada' => now()->subMinute(),
            'fecha_fin_planificada'    => now()->addYear(),
            'creado_por'               => $this->superAdmin->id_usuario,
            'esta_activo'              => true,
            'fue_borrado'              => false,
        ]);
    }

    private function idPermiso(Permissions $permiso): int
    {
        return (int) Permiso::where('slug', $permiso->value)->value('id_permiso');
    }

    private function nombreEnProgramaVigente(Curso $curso): ?string
    {
        return Programa::where('id_curso', $curso->id_curso)
            ->where('es_actual', true)
            ->first()?->data_syllabus['secciones']['I']['contenido']['nombre_asignatura'] ?? null;
    }

    private function tieneRol(Usuario $usuario, string $rol, Componente $componente): bool
    {
        return $this->tieneRolEnContexto($usuario, $rol, $componente->id_contexto);
    }

    private function tieneRolEnContexto(Usuario $usuario, string $rol, int $idContexto): bool
    {
        return UsuarioRolAsignacion::where('id_usuario', $usuario->id_usuario)
            ->where('id_rol', Rol::where('nombre', $rol)->value('id_rol'))
            ->where('id_contexto', $idContexto)
            ->where('esta_activo', true)
            ->where('fue_eliminado', false)
            ->exists();
    }

    /** @return int[] */
    private function idsActores(): array
    {
        return array_map(fn (Usuario $u) => $u->id_usuario, [
            $this->superAdmin,
            $this->titularGlobal,
            $this->dobleRol,
            $this->otroComponente,
            $this->colegiadoPuro,
            $this->ayudante,
        ]);
    }
}
