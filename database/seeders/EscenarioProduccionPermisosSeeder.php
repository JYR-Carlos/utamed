<?php

namespace Database\Seeders;

use App\Models\Administrativo\AsignacionPlan;
use App\Models\Administrativo\Asignatura;
use App\Models\Administrativo\Carrera;
use App\Models\Administrativo\Departamento;
use App\Models\Administrativo\Facultad;
use App\Models\Administrativo\Plan;
use App\Models\Agenda\Actividad;
use App\Models\Agenda\ActividadAsignadaGrupo;
use App\Models\Agenda\IntegranteGrupo;
use App\Models\Curso\Componente;
use App\Models\Curso\Curso;
use App\Models\Curso\DocenteComponente;
use App\Models\Curso\InscripcionComponente;
use App\Models\Curso\InscripcionCurso;
use App\Models\Curso\Programa;
use App\Models\Curso\TipoComponente;
use App\Models\Curso\Unidad;
use App\Models\Usuario\Docente;
use App\Models\Usuario\Estudiante;
use App\Models\Usuario\Permiso;
use App\Models\Usuario\Rol;
use App\Models\Usuario\Usuario;
use App\Models\Usuario\UsuarioPermisoEspecial;
use App\Models\Usuario\UsuarioRolAsignacion;
use App\Services\Authorization\GlobalContextService;
use App\Services\Authorization\PermissionCache;
use App\Services\ProgramaService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Escenario espejo de producción para probar permisos a mano (auditoría del
 * 2026-12-01). Deja la topología tal como estaba ANTES de la migración 25, sin
 * datos reales:
 *
 * - prodsim_superadmin: SuperAdmin sin ficha docente.
 * - prodsim_titular_global: `Docente Titular` en global y titular del Curso B
 *   sin el rol en el curso (el caso del curso 25).
 * - prodsim_doble_rol: `Docente Titular` del Curso A; en el Curso B sólo dicta
 *   la Cátedra.
 * - prodsim_otro_componente: titular de la Cátedra A, nada en el Laboratorio A.
 * - prodsim_colegiado_puro: sólo acompaña el Laboratorio B (es_titular = false).
 * - prodsim_ayudante: `Ayudante` del Curso A, sin ficha docente.
 * - Dos estudiantes inscritos, una actividad con grupo por componente y un
 *   programa vigente en el Curso A.
 *
 * Ningún docente_componente tiene su rol de componente: es el desfase que
 * rellena la migración 25. Al volver a correrlo, el escenario vuelve a ese
 * estado (quita roles de componente, permisos individuales y la
 * regularización del titular global), así se puede repetir el antes y después.
 *
 * NO está en DatabaseSeeder. Sólo a mano, nunca en producción:
 *
 *     php artisan db:seed --class=EscenarioProduccionPermisosSeeder
 *
 * tests/Feature/Permissions/EscenarioProduccionPermisosTest usa construir()
 * con un sufijo para tener su propia copia aislada dentro de la transacción.
 */
class EscenarioProduccionPermisosSeeder extends Seeder
{
    public const CLAVE = 'prodsim2026';

    /** Cuerpo de RUT fijo por perfil (el DV se calcula). */
    private const RUTS = [
        'superadmin'      => 77900001,
        'titular_global'  => 77900002,
        'doble_rol'       => 77900003,
        'otro_componente' => 77900004,
        'colegiado_puro'  => 77900005,
        'ayudante'        => 77900006,
        'est1'            => 77900007,
        'est2'            => 77900008,
    ];

    private const ROLES_COMPONENTE = ['Docente Componente', 'Docente Componente Colegiado'];

    /** null = nombres fijos (uso manual); texto = sufijo para aislar (tests). */
    private ?string $sufijo = null;

    private int $idContextoGlobal;

    private Usuario $superAdmin;

    public function run(): void
    {
        if (app()->environment('production')) {
            $this->command?->error('Este escenario es sólo para entornos locales o de prueba.');

            return;
        }

        $e = $this->construir();

        $this->command?->info('Escenario espejo de producción listo (estado previo a la migración 25).');
        $this->command?->table(
            ['Perfil', 'Usuario', 'RUT (login)', 'Clave'],
            collect(['superAdmin', 'titularGlobal', 'dobleRol', 'otroComponente', 'colegiadoPuro', 'ayudante'])
                ->map(fn (string $clave) => [$clave, $e[$clave]->username, $e[$clave]->rut, self::CLAVE])
                ->all()
        );
        $this->command?->table(
            ['', 'id_curso', 'Cátedra', 'Laboratorio'],
            [
                ['Curso A', $e['cursoA']->id_curso, $e['catedraA']->id_componente, $e['labA']->id_componente],
                ['Curso B', $e['cursoB']->id_curso, $e['catedraB']->id_componente, $e['labB']->id_componente],
            ]
        );

        $this->command?->line('Para ver el antes y el después:');
        if (file_exists(base_path('scripts/auditar_permisos_prod.php'))) {
            $this->command?->line("  php artisan tinker --execute=\"require 'scripts/auditar_permisos_prod.php';\"");
        }
        $this->command?->line("  php artisan tinker --execute=\"(require 'database/migrations/25_unificar_dt_y_backfill_roles_componente.php')->up();\"");
        $this->command?->line('  php artisan cache:clear');
    }

    /**
     * Crea (o reutiliza y devuelve al estado previo) el escenario.
     *
     * @return array<string, mixed>
     */
    public function construir(?string $sufijo = null): array
    {
        $this->sufijo = $sufijo;

        // Con la guarda de asignación masiva puesta, como en la aplicación:
        // `db:seed` la quita, y ProgramaService (entre otros) pasa claves que no
        // son columnas y sólo funcionan porque el modelo las descarta.
        $sinGuarda = Model::isUnguarded();
        Model::reguard();

        try {
            return DB::transaction(fn () => $this->armar());
        } finally {
            if ($sinGuarda) {
                Model::unguard();
            }
        }
    }

    /** @return array<string, mixed> */
    private function armar(): array
    {
        $this->idContextoGlobal = app(GlobalContextService::class)->getContextId();

        $this->superAdmin = $this->usuario('superadmin');
        foreach (['Docente Titular', 'Docente Componente', 'Docente Componente Colegiado', 'Ayudante'] as $rol) {
            Rol::firstOrCreate(['nombre' => $rol], ['es_administrativo' => false, 'creado_por' => $this->superAdmin->id_usuario]);
        }
        $comodin = Permiso::firstOrCreate(['slug' => '*'], ['nombre' => 'Global Wildcard', 'descripcion' => 'Todo']);
        $this->permisoIndividual($this->superAdmin, $comodin->id_permiso, $this->idContextoGlobal, delegar: true);

        [$titularGlobal, $docTitularGlobal]   = $this->docente('titular_global');
        [$dobleRol, $docDobleRol]             = $this->docente('doble_rol');
        [$otroComponente, $docOtroComponente] = $this->docente('otro_componente');
        [$colegiadoPuro, $docColegiadoPuro]   = $this->docente('colegiado_puro');
        $ayudante = $this->usuario('ayudante');

        // ── Estructura académica ────────────────────────────────────────────
        [$carrera, $asignacionPlan] = $this->asignacionPlan();
        $catedra = TipoComponente::firstOrCreate(['tipo' => 'Cátedra']);
        $laboratorio = TipoComponente::firstOrCreate(['tipo' => 'Laboratorio']);

        $cursoA = $this->curso($asignacionPlan, 'A', 990001, $docDobleRol);
        $cursoB = $this->curso($asignacionPlan, 'B', 990002, $docTitularGlobal);

        $catedraA = $this->componente($cursoA, $catedra);
        $labA     = $this->componente($cursoA, $laboratorio);
        $catedraB = $this->componente($cursoB, $catedra);
        $labB     = $this->componente($cursoB, $laboratorio);

        $this->dicta($catedraA, $docOtroComponente, true);
        $this->dicta($catedraA, $docDobleRol, false);
        $this->dicta($labA, $docDobleRol, true);
        $this->dicta($catedraB, $docDobleRol, true);
        $this->dicta($labB, $docTitularGlobal, true);
        $this->dicta($labB, $docColegiadoPuro, false);

        // ── Roles tal como estaban en producción ───────────────────────────
        $actores = [$titularGlobal, $dobleRol, $otroComponente, $colegiadoPuro, $ayudante];
        $contextosEscenario = [
            $cursoA->id_contexto, $cursoB->id_contexto,
            $catedraA->id_contexto, $labA->id_contexto, $catedraB->id_contexto, $labB->id_contexto,
        ];
        $this->volverAlEstadoPrevio($actores, $contextosEscenario, $titularGlobal, $cursoB);

        $this->rol($titularGlobal, 'Docente Titular', $this->idContextoGlobal);
        $this->rol($dobleRol, 'Docente Titular', $cursoA->id_contexto);
        $this->rol($ayudante, 'Ayudante', $cursoA->id_contexto);

        // ── Estudiantes, actividades, grupos y programa ─────────────────────
        $estudiantes = [
            $this->estudianteInscrito('est1', $carrera, [$cursoA, $cursoB]),
            $this->estudianteInscrito('est2', $carrera, [$cursoA, $cursoB]),
        ];

        $actCatedraA = $this->actividad($catedraA, 'Control Cátedra A');
        $actLabA     = $this->actividad($labA, 'Informe Laboratorio A');
        $actCatedraB = $this->actividad($catedraB, 'Control Cátedra B');
        $actLabB     = $this->actividad($labB, 'Informe Laboratorio B');

        foreach ([$actCatedraA, $actLabA, $actCatedraB] as $actividad) {
            $this->grupo($actividad, $estudiantes);
        }
        [$grupoLabB, $integranteLabB] = $this->grupo($actLabB, $estudiantes);

        $seccionesProgramaA = $this->seccionesBasico('SIM-PROD Programa Curso A');
        if (!Programa::where('id_curso', $cursoA->id_curso)->where('es_actual', true)->exists()) {
            ProgramaService::generateProgramaWithSyllabus($cursoA, $dobleRol, [
                'secciones'              => $seccionesProgramaA,
                'tipo_syllabus'          => 'BASICO',
                'estado'                 => 'BASICO_COMPLETO',
                'syllabus_creation_type' => 'simplified',
            ]);
        }

        foreach ([$this->superAdmin, ...$actores] as $usuario) {
            app(PermissionCache::class)->olvidarUsuario($usuario->id_usuario);
        }

        return [
            'superAdmin'         => $this->superAdmin,
            'titularGlobal'      => $titularGlobal,
            'dobleRol'           => $dobleRol,
            'otroComponente'     => $otroComponente,
            'colegiadoPuro'      => $colegiadoPuro,
            'ayudante'           => $ayudante,
            'cursoA'             => $cursoA,
            'cursoB'             => $cursoB,
            'catedraA'           => $catedraA,
            'labA'               => $labA,
            'catedraB'           => $catedraB,
            'labB'               => $labB,
            'actCatedraA'        => $actCatedraA,
            'actLabA'            => $actLabA,
            'actCatedraB'        => $actCatedraB,
            'actLabB'            => $actLabB,
            'grupoLabB'          => $grupoLabB,
            'integranteLabB'     => $integranteLabB,
            'seccionesProgramaA' => $seccionesProgramaA,
            'idContextoGlobal'   => $this->idContextoGlobal,
        ];
    }

    /**
     * Deshace lo que dejan la migración 25 y las pruebas a mano: roles de
     * componente y permisos individuales de los actores en el escenario, y el
     * DT del titular global movido a su curso.
     *
     * @param  Usuario[]  $actores
     * @param  int[]  $contextos
     */
    private function volverAlEstadoPrevio(array $actores, array $contextos, Usuario $titularGlobal, Curso $cursoB): void
    {
        $ids = array_map(fn (Usuario $u) => $u->id_usuario, $actores);
        $baja = ['esta_activo' => false, 'fue_eliminado' => true, 'fecha_fin_real' => now()];

        UsuarioRolAsignacion::whereIn('id_usuario', $ids)
            ->whereIn('id_contexto', $contextos)
            ->whereIn('id_rol', Rol::whereIn('nombre', self::ROLES_COMPONENTE)->pluck('id_rol'))
            ->where('esta_activo', true)
            ->update($baja);

        UsuarioRolAsignacion::where('id_usuario', $titularGlobal->id_usuario)
            ->where('id_contexto', $cursoB->id_contexto)
            ->where('id_rol', Rol::where('nombre', 'Docente Titular')->value('id_rol'))
            ->where('esta_activo', true)
            ->update($baja);

        UsuarioPermisoEspecial::whereIn('id_usuario', $ids)
            ->whereIn('id_contexto', $contextos)
            ->where('fue_borrado', false)
            ->update(['esta_activo' => false, 'fue_borrado' => true]);
    }

    private function usuario(string $alias): Usuario
    {
        $username = 'prodsim_' . $alias . ($this->sufijo ?? '');

        $usuario = Usuario::where('username', $username)->first();
        if ($usuario) {
            // Con la fecha en NULL el login exige cambiar la clave antes de entrar.
            if ($usuario->fecha_cambio_passhash === null) {
                $usuario->forceFill(['fecha_cambio_passhash' => now()])->save();
            }

            return $usuario;
        }

        $atributos = [
            'username'                 => $username,
            'nombre1'                  => 'Prodsim',
            'apellido1'                => str_replace('_', ' ', ucfirst($alias)),
            'passhash'                 => Hash::make(self::CLAVE),
            'fecha_cambio_passhash'    => now(),
            'fecha_verificacion_email' => now(),
            'esta_activo'              => true,
        ];

        // Con nombres fijos, RUT y correo fijos (para entrar con ellos); en los
        // tests, los de la factory (únicos).
        if ($this->sufijo === null) {
            $atributos['rut'] = self::conDv(self::RUTS[$alias]);
            $atributos['email'] = "{$username}@prodsim.invalid";
        }

        return Usuario::factory()->create($atributos);
    }

    /** @return array{0: Usuario, 1: Docente} */
    private function docente(string $alias): array
    {
        $usuario = $this->usuario($alias);
        $docente = Docente::where('id_usuario', $usuario->id_usuario)->first()
            ?? Docente::factory()->create(['id_usuario' => $usuario->id_usuario]);

        return [$usuario->fresh(), $docente];
    }

    /**
     * El id_contexto de estas tablas lo pone la base (triggers).
     *
     * @return array{0: Carrera, 1: AsignacionPlan}
     */
    private function asignacionPlan(): array
    {
        $facultad = Facultad::firstOrCreate(['nombre' => 'SIM-PROD Facultad']);
        $departamento = Departamento::firstOrCreate(
            ['nombre' => 'SIM-PROD Departamento'],
            ['id_facultad' => $facultad->id_facultad]
        );
        $carrera = Carrera::firstOrCreate(
            ['nombre' => 'SIM-PROD Carrera'],
            ['id_departamento' => $departamento->id_departamento]
        );
        $plan = Plan::firstOrCreate(
            ['id_carrera' => $carrera->id_carrera, 'agno_plan' => 2026, 'version_plan' => 1]
        );
        // cod_asignatura es varchar(10).
        $asignatura = Asignatura::firstOrCreate(
            ['cod_asignatura' => 'SIMPROD101'],
            [
                'nombre'            => 'SIM-PROD Asignatura',
                'creditos_sct'      => 4,
                'horas_catedra'     => 2,
                'horas_taller'      => 0,
                'horas_laboratorio' => 2,
                'horas_dirigidas'   => 0,
                'horas_autonomas'   => 0,
            ]
        );

        $asignacionPlan = AsignacionPlan::firstOrCreate(
            ['id_plan' => $plan->id_plan, 'id_asignatura' => $asignatura->id_asignatura],
            ['agno_planificado' => 1, 'semestre_planificado' => 1]
        );

        return [$carrera, $asignacionPlan];
    }

    private function curso(AsignacionPlan $asignacionPlan, string $letra, int $codFijo, Docente $titular): Curso
    {
        $nombre = "SIM-PROD Curso {$letra}" . ($this->sufijo ?? '');

        $curso = Curso::where('nombre', $nombre)->where('es_plantilla', false)->first()
            ?? Curso::create([
                'id_asignacion_plan' => $asignacionPlan->id_asignacion_plan,
                'id_docente_titular' => $titular->id_docente,
                'cod_curso'          => $this->sufijo === null ? $codFijo : random_int(900000, 949999),
                'nombre'             => $nombre,
                'fecha_inicio'       => now()->toDateString(),
                'fecha_fin'          => now()->addMonths(6)->toDateString(),
                'semestre_real'      => 1,
                'agno_real'          => 2026,
                'indice_grupo'       => 1,
                'estado_interno'     => 'ABIERTO',
                'es_plantilla'       => false,
            ]);

        return $curso->refresh();
    }

    private function componente(Curso $curso, TipoComponente $tipo): Componente
    {
        $componente = Componente::firstOrCreate(
            ['id_curso' => $curso->id_curso, 'id_tipo_componente' => $tipo->id_tipo_componente],
            [
                'genera_acta'                       => true,
                'porcentaje_aprobacion'             => 50,
                'aprobacion_obligatoria'            => true,
                'porcentaje_asistencia_obligatoria' => 0,
            ]
        );

        return $componente->refresh();
    }

    private function dicta(Componente $componente, Docente $docente, bool $esTitular): void
    {
        DocenteComponente::firstOrCreate(
            ['id_componente' => $componente->id_componente, 'id_docente' => $docente->id_docente],
            ['es_titular' => $esTitular]
        );
    }

    private function rol(Usuario $usuario, string $rol, int $idContexto): void
    {
        $idRol = Rol::where('nombre', $rol)->value('id_rol');

        $activa = UsuarioRolAsignacion::where('id_usuario', $usuario->id_usuario)
            ->where('id_rol', $idRol)
            ->where('id_contexto', $idContexto)
            ->where('esta_activo', true)
            ->where('fue_eliminado', false)
            ->exists();

        if (!$activa) {
            UsuarioRolAsignacion::create([
                'id_usuario'               => $usuario->id_usuario,
                'id_rol'                   => $idRol,
                'id_contexto'              => $idContexto,
                'asignado_por'             => $this->superAdmin->id_usuario,
                'creado_por'               => $this->superAdmin->id_usuario,
                'fecha_inicio_planificada' => now()->subMinute(),
                'fecha_fin_planificada'    => now()->addYears(5),
                'esta_activo'              => true,
                'fue_eliminado'            => false,
            ]);
        }
    }

    private function permisoIndividual(Usuario $usuario, int $idPermiso, int $idContexto, bool $delegar = false): void
    {
        UsuarioPermisoEspecial::firstOrCreate(
            [
                'id_usuario'     => $usuario->id_usuario,
                'id_permiso'     => $idPermiso,
                'id_contexto'    => $idContexto,
                'esta_activo'    => true,
                'fue_borrado'    => false,
            ],
            [
                'esta_permitido'           => true,
                'puede_delegar'            => $delegar,
                'fecha_inicio_planificada' => now()->subMinute(),
                'fecha_fin_planificada'    => now()->addYear(),
                'creado_por'               => $usuario->id_usuario,
            ]
        );
    }

    /** @param  Curso[]  $cursos */
    private function estudianteInscrito(string $alias, Carrera $carrera, array $cursos): Estudiante
    {
        $usuario = $this->usuario($alias);
        $estudiante = Estudiante::where('id_usuario', $usuario->id_usuario)->first()
            ?? Estudiante::factory()->create(['id_usuario' => $usuario->id_usuario, 'id_carrera' => $carrera->id_carrera]);

        foreach ($cursos as $curso) {
            InscripcionCurso::firstOrCreate(
                ['id_curso' => $curso->id_curso, 'id_estudiante' => $estudiante->id_estudiante],
                [
                    'estado_inscripcion'       => 'INSCRITO',
                    'fecha_inscripcion'        => now(),
                ]
            );

            foreach ($curso->componentes()->get() as $componente) {
                InscripcionComponente::firstOrCreate([
                    'id_estudiante' => $estudiante->id_estudiante,
                    'id_componente' => $componente->id_componente,
                ]);
            }
        }

        return $estudiante;
    }

    private function actividad(Componente $componente, string $nombre): Actividad
    {
        $unidad = Unidad::firstOrCreate(
            ['id_curso' => $componente->id_curso, 'num_unidad' => 1],
            ['nombre' => 'Unidad 1']
        );

        return Actividad::firstOrCreate(
            ['id_componente' => $componente->id_componente, 'nombre' => $nombre],
            [
                'id_unidad'                         => $unidad->id_unidad,
                'ponderacion'                       => 20,
                'tipo_actividad'                    => 'SUMATIVA',
                'tipo_entrega'                      => 'SIN_ENTREGA',
                'es_grupal'                         => true,
                'nro_dias_adicionales_para_bloqueo' => 0,
            ]
        );
    }

    /**
     * @param  Estudiante[]  $estudiantes
     * @return array{0: ActividadAsignadaGrupo, 1: IntegranteGrupo}
     */
    private function grupo(Actividad $actividad, array $estudiantes): array
    {
        $grupo = ActividadAsignadaGrupo::firstOrCreate(
            ['id_actividad' => $actividad->id_actividad, 'nombre_grupo' => 'Grupo 1'],
            ['estado_actividad_asignada' => 'PLANIFICADA', 'nota' => 5.0]
        );

        $integrantes = array_map(fn (Estudiante $e) => IntegranteGrupo::firstOrCreate(
            ['id_actividad_asignada_grupo' => $grupo->id_actividad_asignada_grupo, 'id_estudiante' => $e->id_estudiante],
            ['nota_individual' => 5.0]
        ), $estudiantes);

        return [$grupo, $integrantes[0]];
    }

    /** Programa BASICO mínimo válido para SyllabusRules. */
    private function seccionesBasico(string $nombre): array
    {
        return [
            'I' => ['contenido' => [
                'nombre_asignatura' => $nombre,
                'codigo'            => 'SIMPROD101',
                'creditos_sct'      => 4,
                'horas'             => ['catedra' => 2, 'taller' => 0, 'laboratorio' => 2],
                'categoria'         => 'Obligatorio',
            ]],
            'II'   => ['contenido' => ['texto' => 'Presentación del curso.']],
            'VI'   => ['contenido' => ['unidades' => []]],
            'VII'  => ['contenido' => ['actividades' => []]],
            'VIII' => ['contenido' => ['bibliografias' => []]],
        ];
    }

    private static function conDv(int $cuerpo): string
    {
        $suma = 0;
        $factor = 2;
        foreach (array_reverse(str_split((string) $cuerpo)) as $digito) {
            $suma += (int) $digito * $factor;
            $factor = $factor === 7 ? 2 : $factor + 1;
        }

        $dv = 11 - ($suma % 11);

        return $cuerpo . '-' . match ($dv) {
            11      => '0',
            10      => 'K',
            default => (string) $dv,
        };
    }
}
