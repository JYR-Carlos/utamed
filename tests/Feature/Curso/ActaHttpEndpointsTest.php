<?php

use App\Contracts\Intranet\ActaExternaStatusChecker;
use App\Contracts\Intranet\ActaExternaWriter;
use App\DTOs\Intranet\EstadoActaExterna;
use App\DTOs\Intranet\PayloadEnvioActaExterna;
use App\DTOs\Intranet\ResultadoEnvioActaExterna;
use App\Enums\Curso\EstadoActa;
use App\Enums\Curso\EstadoCurso;
use App\Enums\DB\TipoActividad;
use App\Exceptions\Intranet\OracleActaUnavailableException;
use App\Jobs\Curso\RecalcularPreActaCursoJob;
use App\Models\Administrativo\AsignacionPlan;
use App\Models\Administrativo\Asignatura;
use App\Models\Administrativo\Carrera;
use App\Models\Administrativo\Departamento;
use App\Models\Administrativo\Facultad;
use App\Models\Administrativo\Plan;
use App\Models\Agenda\Actividad;
use App\Models\Agenda\IntegranteGrupo;
use App\Models\Curso\Acta;
use App\Models\Curso\ActaEnvio;
use App\Models\Curso\Componente;
use App\Models\Curso\Curso;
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
use App\Services\Agenda\GrupoIndividualService;
use App\Services\Authorization\GlobalContextService;
use App\Services\Authorization\PermissionCache;
use App\Services\CursoService;
use App\Services\IntranetService;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

uses(DatabaseTransactions::class);

function actaHttpUsuario(string $rut, string $username, string $nombre = 'ActaHttp'): Usuario
{
    $usuario = Usuario::firstOrCreate(
        ['rut' => $rut],
        [
            'username'    => $username,
            'passhash'    => bcrypt('password'),
            'nombre1'     => $nombre,
            'apellido1'   => $username,
            'esta_activo' => true,
        ]
    );
    $usuario->forceFill(['fecha_cambio_passhash' => now()])->save();

    return $usuario;
}

function actaHttpDarPermiso(Usuario $user, Permissions $permiso, int $idContexto): void
{
    $p = Permiso::firstOrCreate(
        ['slug' => $permiso->value],
        ['nombre' => $permiso->name, 'descripcion' => $permiso->value]
    );

    UsuarioPermisoEspecial::updateOrCreate(
        [
            'id_usuario'  => $user->id_usuario,
            'id_permiso'  => $p->id_permiso,
            'id_contexto' => $idContexto,
        ],
        [
            'esta_permitido'           => true,
            'puede_delegar'            => false,
            'esta_activo'              => true,
            'fue_borrado'              => false,
            'fecha_inicio_planificada' => now()->subMinute(),
            'fecha_fin_planificada'    => now()->addYears(100),
            'fecha_fin_real'           => null,
            'creado_por'               => $user->id_usuario,
        ]
    );

    app(PermissionCache::class)->olvidarUsuario((int) $user->id_usuario);
}

function actaHttpCrearCurso($test, int $idDocenteTitular): Curso
{
    return app(CursoService::class)->create([
        'id_asignatura'                => $test->asignatura->id_asignatura,
        'id_plan'                      => $test->plan->id_plan,
        'agno_real'                    => 2026,
        'semestre_real'                => 1,
        'fecha_inicio'                 => '2026-03-02',
        'id_docente_sugerido'          => $idDocenteTitular,
        'id_tipo_componente_principal' => $test->tipoCatedra->id_tipo_componente,
        'tipos_componente_ids'         => [],
    ]);
}

function actaHttpInscribir(Curso $curso, Estudiante $estudiante, string $codInscripcion = '777001'): InscripcionCurso
{
    $ins = InscripcionCurso::create([
        'id_curso'            => $curso->id_curso,
        'id_estudiante'       => $estudiante->id_estudiante,
        'cod_inscripcion_uta' => $codInscripcion,
        'num_intento'         => 1,
        'fecha_inscripcion'   => now()->toDateString(),
        'estado_inscripcion'  => 'INSCRITO',
    ]);

    $compPrincipal = $curso->componentes()->where('genera_acta', true)->first();
    if ($compPrincipal !== null) {
        InscripcionComponente::firstOrCreate(
            [
                'id_componente' => $compPrincipal->id_componente,
                'id_estudiante' => $estudiante->id_estudiante,
            ],
            [
                'cod_inscripcion_curso_uta' => $codInscripcion,
                'fecha_inscripcion'         => now()->toDateString(),
                'estado_inscripcion'        => 'INSCRITO',
            ]
        );
    }

    return $ins;
}

function actaHttpCrearSumativa100(Curso $curso, ?float $notaInicial = null): Actividad
{
    /** @var Componente $componente */
    $componente = $curso->componentes()->where('genera_acta', true)->firstOrFail();

    $unidad = Unidad::create([
        'id_curso'   => $curso->id_curso,
        'num_unidad' => 1,
        'nombre'     => 'Unidad 1',
    ]);

    $actividad = Actividad::create([
        'nombre'         => 'Certamen Único 100%',
        'visible'        => true,
        'ponderacion'    => 100.0,
        'exigencia'      => 60,
        'tipo_actividad' => TipoActividad::SUMATIVA->value,
        'tipo_entrega'   => 'presencial',
        'es_grupal'      => false,
        'id_componente'  => $componente->id_componente,
        'id_unidad'      => $unidad->id_unidad,
    ]);

    app(GrupoIndividualService::class)->asegurarGruposDelCurso($curso, $actividad);

    if ($notaInicial !== null) {
        $integrantes = IntegranteGrupo::whereHas(
            'actividadAsignadaGrupo',
            fn ($q) => $q->where('id_actividad', $actividad->id_actividad)
        )->with('actividadAsignadaGrupo')->get();

        foreach ($integrantes as $integrante) {
            $integrante->nota_individual = $notaInicial;
            $integrante->save();
            if ($integrante->actividadAsignadaGrupo) {
                $integrante->actividadAsignadaGrupo->nota = $notaInicial;
                $integrante->actividadAsignadaGrupo->save();
            }
        }
    }

    return $actividad;
}

function actaHttpInsertarJobPendiente(int $idCurso, string $queue = 'default', ?int $reservedAt = null): int
{
    $job = new RecalcularPreActaCursoJob($idCurso, null);
    $payload = json_encode([
        'uuid'        => (string) Str::uuid(),
        'displayName' => RecalcularPreActaCursoJob::class,
        'job'         => 'Illuminate\\Queue\\CallQueuedHandler@call',
        'data'        => [
            'commandName' => RecalcularPreActaCursoJob::class,
            'command'     => serialize($job),
        ],
    ], JSON_THROW_ON_ERROR);

    return (int) DB::table('jobs')->insertGetId([
        'queue'        => $queue,
        'payload'      => $payload,
        'attempts'     => $reservedAt !== null ? 1 : 0,
        'reserved_at'  => $reservedAt,
        'available_at' => time(),
        'created_at'   => time(),
    ]);
}

function actaHttpInsertarJobFallido(int $idCurso, string $mensajeError = 'Error simulado en recálculo', string $className = RecalcularPreActaCursoJob::class): string
{
    $uuid = (string) Str::uuid();
    $command = $className === RecalcularPreActaCursoJob::class
        ? serialize(new RecalcularPreActaCursoJob($idCurso, null))
        : 'O:8:"stdClass":0:{}';

    $payload = json_encode([
        'uuid'        => $uuid,
        'displayName' => $className,
        'job'         => 'Illuminate\\Queue\\CallQueuedHandler@call',
        'data'        => [
            'commandName' => $className,
            'command'     => $command,
        ],
    ], JSON_THROW_ON_ERROR);

    DB::table('failed_jobs')->insert([
        'uuid'       => $uuid,
        'connection' => 'database',
        'queue'      => 'default',
        'payload'    => $payload,
        'exception'  => "RuntimeException: {$mensajeError}\n#0 /app/test.php(10): fake()",
        'failed_at'  => now(),
    ]);

    return $uuid;
}

beforeEach(function () {
    $intranetMock = Mockery::mock(IntranetService::class);
    $intranetMock->shouldReceive('resolverComponentesDesdeParametros')->andReturn(collect());
    app()->instance(IntranetService::class, $intranetMock);

    $this->globalCtx = app(GlobalContextService::class)->getContextId();

    $facultad = Facultad::firstOrCreate(['nombre' => 'ACTHTTP Test Facultad'], ['id_contexto' => $this->globalCtx]);
    $departamento = Departamento::firstOrCreate(
        ['nombre' => 'ACTHTTP Test Depto'],
        ['id_facultad' => $facultad->id_facultad, 'id_contexto' => $this->globalCtx]
    );
    $carrera = Carrera::firstOrCreate(
        ['nombre' => 'ACTHTTP Test Carrera'],
        ['id_departamento' => $departamento->id_departamento, 'id_contexto' => $this->globalCtx]
    );
    $this->plan = Plan::firstOrCreate(
        ['id_carrera' => $carrera->id_carrera, 'agno_plan' => 2026, 'version_plan' => 1],
        ['id_contexto' => $this->globalCtx]
    );
    $this->asignatura = Asignatura::firstOrCreate(
        ['cod_asignatura' => 'AHT-503'],
        [
            'nombre'            => 'Asignatura Acta HTTP Test',
            'creditos_sct'      => 4,
            'horas_catedra'     => 3,
            'horas_taller'      => 0,
            'horas_laboratorio' => 0,
            'horas_dirigidas'   => 0,
            'horas_autonomas'   => 0,
        ]
    );
    AsignacionPlan::firstOrCreate(
        ['id_plan' => $this->plan->id_plan, 'id_asignatura' => $this->asignatura->id_asignatura],
        ['agno_planificado' => 1, 'semestre_planificado' => 1, 'tipo_ramo' => 1]
    );

    $this->tipoCatedra = TipoComponente::firstOrCreate(['tipo' => 'CATEDRA'], ['prioridad' => 1]);

    // SuperAdmin (wildcard `*` en contexto global)
    $this->adminUser = actaHttpUsuario('20111222-3', 'aht_superadmin', 'Admin');
    actaHttpDarPermiso($this->adminUser, Permissions::GLOBAL_WILDCARD, $this->globalCtx);

    // Docente titular firmante (RUT válido)
    $this->titularUser = actaHttpUsuario('11111111-1', 'aht_titular', 'Titular');
    $this->titularDocente = Docente::firstOrCreate(
        ['id_usuario' => $this->titularUser->id_usuario],
        ['grado' => 'Mg.', 'titulo' => 'Ingeniero', 'cargo' => 'Profesor']
    );

    // Docente/Ayudante no firmante (con ficha Docente para pasar is_docente y permiso cursos:editar delegado)
    $this->noFirmanteUser = actaHttpUsuario('12222222-2', 'aht_nofirmante', 'Ayudante');
    Docente::firstOrCreate(
        ['id_usuario' => $this->noFirmanteUser->id_usuario],
        ['grado' => 'Lic.', 'titulo' => 'Licenciado', 'cargo' => 'Ayudante']
    );

    // Docente externo sin permisos en el curso (con CURSOS_VER global ficticio en otro contexto o sin acceso al curso)
    $this->sinAccesoUser = actaHttpUsuario('13333333-3', 'aht_sinacceso', 'Externo');
    Docente::firstOrCreate(
        ['id_usuario' => $this->sinAccesoUser->id_usuario],
        ['grado' => 'Lic.', 'titulo' => 'Licenciado', 'cargo' => 'Externo']
    );

    // Estudiante inscrito
    $estUser = actaHttpUsuario('18555666-7', 'aht_est1', 'Alumno');
    $this->estudiante = Estudiante::firstOrCreate(
        ['id_usuario' => $estUser->id_usuario],
        ['agno_ingreso' => 2025, 'id_carrera' => $carrera->id_carrera]
    );

    $this->curso = actaHttpCrearCurso($this, (int) $this->titularDocente->id_docente);

    // Dar permisos explícitos de curso al titular y al no-firmante
    actaHttpDarPermiso($this->titularUser, Permissions::CURSOS_VER, (int) $this->curso->id_contexto);
    actaHttpDarPermiso($this->titularUser, Permissions::CURSOS_EDITAR, (int) $this->curso->id_contexto);

    actaHttpDarPermiso($this->noFirmanteUser, Permissions::CURSOS_VER, (int) $this->curso->id_contexto);
    actaHttpDarPermiso($this->noFirmanteUser, Permissions::CURSOS_EDITAR, (int) $this->curso->id_contexto);

    // Al externo le damos CURSOS_VER en otro curso distinto para pasar is_docente pero fallar ActaPolicy
    $otroCurso = actaHttpCrearCurso($this, (int) $this->titularDocente->id_docente);
    actaHttpDarPermiso($this->sinAccesoUser, Permissions::CURSOS_VER, (int) $otroCurso->id_contexto);
});

test('GET cursos/{curso}/acta lista estado completo, precondiciones, cola y permisos para titular y admin, y bloquea 403 a terceros', function () {
    actaHttpInscribir($this->curso, $this->estudiante);
    actaHttpCrearSumativa100($this->curso, null);
    actaHttpInsertarJobPendiente((int) $this->curso->id_curso);
    actaHttpInsertarJobFallido((int) $this->curso->id_curso, 'Timeout Oracle simulado');

    // 1. Titular por /docente
    $respDocente = $this->actingAs($this->titularUser)
        ->getJson(route('docente.cursos.acta.show', $this->curso));

    $respDocente->assertOk()
        ->assertJsonStructure([
            'curso' => ['id_curso', 'estado_interno', 'estado_acta', 'esta_cerrado'],
            'acta',
            'precondiciones' => ['enviable', 'sugiere_relleno_minimas', 'errores'],
            'estudiantes',
            'envios',
            'eventos',
            'cola' => ['tiene_pendientes', 'en_proceso', 'pendientes_count', 'fallidos_count', 'pendientes', 'fallidos'],
            'permisos' => ['puede_recalcular', 'puede_rellenar_minimas', 'puede_enviar', 'puede_verificar_estado'],
        ])
        ->assertJsonPath('curso.id_curso', (int) $this->curso->id_curso)
        ->assertJsonPath('cola.tiene_pendientes', true)
        ->assertJsonPath('cola.pendientes_count', 1)
        ->assertJsonPath('cola.fallidos_count', 1)
        ->assertJsonPath('permisos.puede_recalcular', true)
        ->assertJsonPath('permisos.puede_rellenar_minimas', true)
        ->assertJsonPath('permisos.puede_enviar', true);

    // 2. Admin por /admin
    $this->actingAs($this->adminUser)
        ->getJson(route('admin.cursos.acta.show', $this->curso))
        ->assertOk()
        ->assertJsonPath('permisos.puede_enviar', true);

    // 3. No firmante con cursos:editar ve el acta, pero sus permisos de envío/relleno vienen en false
    $this->actingAs($this->noFirmanteUser)
        ->getJson(route('docente.cursos.acta.show', $this->curso))
        ->assertOk()
        ->assertJsonPath('permisos.puede_recalcular', true)
        ->assertJsonPath('permisos.puede_rellenar_minimas', false)
        ->assertJsonPath('permisos.puede_enviar', false);

    // 4. Tercero sin permiso sobre el curso recibe 403
    $this->actingAs($this->sinAccesoUser)
        ->getJson(route('docente.cursos.acta.show', $this->curso))
        ->assertForbidden();
});

test('POST cursos/{curso}/acta/recalcular encola RecalcularPreActaCursoJob (202) y bloquea 423 en curso cerrado', function () {
    Queue::fake();

    $this->actingAs($this->titularUser)
        ->postJson(route('docente.cursos.acta.recalcular', $this->curso))
        ->assertStatus(202)
        ->assertJsonPath('encolado', true)
        ->assertJsonPath('id_curso', (int) $this->curso->id_curso);

    Queue::assertPushed(
        RecalcularPreActaCursoJob::class,
        fn (RecalcularPreActaCursoJob $job): bool => $job->idCurso === (int) $this->curso->id_curso
            && $job->idActor === (int) $this->titularUser->id_usuario
    );

    // Cerrar curso -> 423 Locked en POST recalcular, pero GET show sigue 200 solo lectura
    $this->curso->cerrarPorFirmaExterna($this->adminUser);
    $this->curso->refresh();

    $this->actingAs($this->titularUser)
        ->postJson(route('docente.cursos.acta.recalcular', $this->curso))
        ->assertStatus(423)
        ->assertJsonPath('code', 'CURSO_CERRADO');

    $this->actingAs($this->titularUser)
        ->getJson(route('docente.cursos.acta.show', $this->curso))
        ->assertOk()
        ->assertJsonPath('curso.esta_cerrado', true)
        ->assertJsonPath('permisos.puede_recalcular', false)
        ->assertJsonPath('permisos.puede_enviar', false)
        ->assertJsonPath('permisos.puede_verificar_estado', true);
});

test('POST cursos/{curso}/acta/rellenar-minimas permite titular y admin, bloquea 403 a no-firmante con cursos:editar y 423 si cerrado', function () {
    actaHttpInscribir($this->curso, $this->estudiante);
    actaHttpCrearSumativa100($this->curso, null);

    // No firmante con cursos:editar delegado -> 403 Forbidden
    $this->actingAs($this->noFirmanteUser)
        ->postJson(route('docente.cursos.acta.rellenarMinimas', $this->curso), ['motivo' => 'Intento no autorizado'])
        ->assertForbidden();

    // Titular firmante -> 200 OK y rellena 1 sumativa con 1.0
    $this->actingAs($this->titularUser)
        ->postJson(route('docente.cursos.acta.rellenarMinimas', $this->curso), ['motivo' => 'Cierre de semestre'])
        ->assertOk()
        ->assertJsonPath('resumen.sumativas_rellenadas', 1)
        ->assertJsonPath('resumen.total_rellenadas', 1)
        ->assertJsonPath('resumen.ejecutado_por_admin', false);

    // Admin en representación (idempotente: ya no hay notas faltantes) -> 200 OK
    $this->actingAs($this->adminUser)
        ->postJson(route('admin.cursos.acta.rellenarMinimas', $this->curso))
        ->assertOk()
        ->assertJsonPath('resumen.total_rellenadas', 0)
        ->assertJsonPath('resumen.ejecutado_por_admin', true);

    // Curso cerrado -> 423 Locked incluso para SuperAdmin
    $this->curso->cerrarPorFirmaExterna($this->adminUser);
    $this->curso->refresh();

    $this->actingAs($this->adminUser)
        ->postJson(route('admin.cursos.acta.rellenarMinimas', $this->curso))
        ->assertStatus(423)
        ->assertJsonPath('code', 'CURSO_CERRADO');
});

test('POST cursos/{curso}/acta/enviar retorna 422 si faltan notas, 403 a no-firmante, 200 con writer fake y 503 si Oracle falla', function () {
    actaHttpInscribir($this->curso, $this->estudiante);
    $actividad = actaHttpCrearSumativa100($this->curso, null);

    // Status checker fake: abierta en Oracle
    app()->instance(ActaExternaStatusChecker::class, new class implements ActaExternaStatusChecker
    {
        public function consultarEstado(Curso $curso, ?Acta $acta = null): EstadoActaExterna
        {
            return EstadoActaExterna::noEncontrada(curCodigoOracle: 900123);
        }
    });

    // Writer fake exitoso
    app()->instance(ActaExternaWriter::class, new class implements ActaExternaWriter
    {
        public function enviar(PayloadEnvioActaExterna $payload): ResultadoEnvioActaExterna
        {
            return new ResultadoEnvioActaExterna(
                cbaIdOracle: 55501,
                esCreacion: $payload->esPrimerEnvio(),
                cabeceraOracleSnapshot: ['CBA_ID' => 55501],
            );
        }
    });

    // 1. No firmante -> 403 Forbidden
    $this->actingAs($this->noFirmanteUser)
        ->postJson(route('docente.cursos.acta.enviar', $this->curso))
        ->assertForbidden();

    // 2. Titular con nota faltante -> 422 ActaNoEnviableException con sugiere_relleno_minimas = true
    $this->actingAs($this->titularUser)
        ->postJson(route('docente.cursos.acta.enviar', $this->curso))
        ->assertStatus(422)
        ->assertJsonPath('code', 'ACTA_NO_ENVIABLE')
        ->assertJsonPath('sugiere_relleno_minimas', true);

    // 3. Poner nota 5.5 -> envío exitoso 200 OK (v1)
    $integrante = IntegranteGrupo::whereHas(
        'actividadAsignadaGrupo',
        fn ($q) => $q->where('id_actividad', $actividad->id_actividad)
    )->with('actividadAsignadaGrupo')->firstOrFail();
    $integrante->nota_individual = 5.5;
    $integrante->save();
    $integrante->actividadAsignadaGrupo->nota = 5.5;
    $integrante->actividadAsignadaGrupo->save();

    $this->actingAs($this->titularUser)
        ->postJson(route('docente.cursos.acta.enviar', $this->curso))
        ->assertOk()
        ->assertJsonPath('estado_acta', EstadoActa::ENVIADO->value)
        ->assertJsonPath('version_actual', 1)
        ->assertJsonPath('envio.estado_envio', ActaEnvio::ESTADO_ENVIADO)
        ->assertJsonPath('envio.cba_id_oracle', 55501);

    // 4. Oracle no disponible -> 503 Service Unavailable
    app()->instance(ActaExternaStatusChecker::class, new class implements ActaExternaStatusChecker
    {
        public function consultarEstado(Curso $curso, ?Acta $acta = null): EstadoActaExterna
        {
            throw new OracleActaUnavailableException(
                idCurso: (int) $curso->id_curso,
                message: 'Oracle caído en prueba HTTP',
            );
        }
    });

    $this->actingAs($this->adminUser)
        ->postJson(route('admin.cursos.acta.enviar', $this->curso))
        ->assertStatus(503)
        ->assertJsonPath('code', 'ORACLE_ACTA_UNAVAILABLE');
});

test('POST cursos/{curso}/acta/verificar-estado cierra el curso al detectar firma y sigue siendo idempotente (200) cuando ya esta cerrado', function () {
    app()->instance(ActaExternaStatusChecker::class, new class implements ActaExternaStatusChecker
    {
        public function consultarEstado(Curso $curso, ?Acta $acta = null): EstadoActaExterna
        {
            return new EstadoActaExterna(
                existeEnOracle: true,
                cbaIdOracle: 88901,
                curCodigoOracle: 900123,
                firmadaEnIntranet: true,
                enviadaARegistraduria: false,
                fechaFirmaExterna: now(),
                fechaEnvioRegistraduria: null,
                cabeceraRaw: ['CBA_ID' => 88901],
            );
        }
    });

    // Primera llamada: cierra el curso
    $this->actingAs($this->titularUser)
        ->postJson(route('docente.cursos.acta.verificarEstado', $this->curso))
        ->assertOk()
        ->assertJsonPath('estado_externo.cerrada_oficialmente', true)
        ->assertJsonPath('estado_local.estado_interno', EstadoCurso::CERRADO->value)
        ->assertJsonPath('estado_local.estado_acta', EstadoActa::FIRMADO_INTRANET->value)
        ->assertJsonPath('estado_local.esta_cerrado', true);

    // Segunda llamada ya cerrado: NO debe devolver 423 gracias a EnsureCursoAbierto::RUTAS_EXENTAS
    $this->actingAs($this->titularUser)
        ->postJson(route('docente.cursos.acta.verificarEstado', $this->curso))
        ->assertOk()
        ->assertJsonPath('estado_local.esta_cerrado', true);

    $this->actingAs($this->adminUser)
        ->postJson(route('admin.cursos.acta.verificarEstado', $this->curso))
        ->assertOk()
        ->assertJsonPath('estado_local.esta_cerrado', true);
});

test('Monitor de cola /admin/actas/cola filtra solo actas por defecto, admite solo_actas=0, reintenta y descarta fallidos, y bloquea a no-admin', function () {
    // Limpiar jobs previos dentro de la transacción de prueba para aserciones exactas
    DB::table('jobs')->delete();
    DB::table('failed_jobs')->delete();

    actaHttpInsertarJobPendiente((int) $this->curso->id_curso, 'default', null);
    actaHttpInsertarJobPendiente((int) $this->curso->id_curso, 'low', time());
    $uuidActa = actaHttpInsertarJobFallido((int) $this->curso->id_curso, 'Fallo acta curso');
    $uuidOtro = actaHttpInsertarJobFallido((int) $this->curso->id_curso, 'Fallo otro job', 'App\\Jobs\\OtroJobCualquiera');

    // 1. Por defecto (solo_actas=1): solo muestra jobs de actas (2 pendientes, 1 fallido)
    $this->actingAs($this->adminUser)
        ->getJson(route('admin.actas.cola.index'))
        ->assertOk()
        ->assertJsonPath('solo_actas', true)
        ->assertJsonPath('resumen.pendientes', 2)
        ->assertJsonPath('resumen.procesando', 1)
        ->assertJsonPath('resumen.fallidos', 1)
        ->assertJsonPath('fallidos.0.uuid', $uuidActa)
        ->assertJsonPath('fallidos.0.curso.id_curso', (int) $this->curso->id_curso);

    // 2. Con ?solo_actas=0: incluye también trabajos ajenos a actas (2 fallidos)
    $this->actingAs($this->adminUser)
        ->getJson(route('admin.actas.cola.index', ['solo_actas' => 0]))
        ->assertOk()
        ->assertJsonPath('solo_actas', false)
        ->assertJsonPath('resumen.fallidos', 2);

    // 3. Reintentar fallido existente -> 200 y desaparece de failed_jobs
    $this->actingAs($this->adminUser)
        ->postJson(route('admin.actas.cola.reintentar', $uuidActa))
        ->assertOk()
        ->assertJsonPath('reencolado', true);

    expect(DB::table('failed_jobs')->where('uuid', $uuidActa)->exists())->toBeFalse();

    // 4. Descartar fallido existente -> 200 y desaparece de failed_jobs
    $this->actingAs($this->adminUser)
        ->deleteJson(route('admin.actas.cola.descartar', $uuidOtro))
        ->assertOk()
        ->assertJsonPath('descartado', true);

    expect(DB::table('failed_jobs')->where('uuid', $uuidOtro)->exists())->toBeFalse();

    // 5. UUID inexistente -> 404
    $this->actingAs($this->adminUser)
        ->postJson(route('admin.actas.cola.reintentar', (string) Str::uuid()))
        ->assertNotFound();

    $this->actingAs($this->adminUser)
        ->deleteJson(route('admin.actas.cola.descartar', (string) Str::uuid()))
        ->assertNotFound();

    // 6. Usuario docente (no admin global) es redirigido por is_admin
    $this->actingAs($this->titularUser)
        ->getJson(route('admin.actas.cola.index'))
        ->assertRedirect(route('dashboard'));
});

test('Gestion docente expone resumen de acta segun ActaPolicy::view y oculta a quien solo tiene cursos:ver', function () {
    // 1. Titular recibe la prop acta en docente/Gestion
    $this->actingAs($this->titularUser)
        ->get(route('docente.cursos.gestion', $this->curso))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('docente/Gestion')
            ->where('curso.id_curso', (int) $this->curso->id_curso)
            ->where('acta.estado_acta', EstadoActa::NO_ENVIADO->value)
            ->where('acta.version_actual', 0)
            ->where('acta.esta_cerrado', false)
        );

    // 2. Docente no firmante con cursos:editar tambien ve la tarjeta de acta en Gestion
    $this->actingAs($this->noFirmanteUser)
        ->get(route('docente.cursos.gestion', $this->curso))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('docente/Gestion')
            ->where('acta.estado_acta', EstadoActa::NO_ENVIADO->value)
        );

    // 3. Docente que solo tiene cursos:ver entra a Gestion, pero recibe acta = null
    $soloLecturaUser = actaHttpUsuario('14444444-4', 'aht_solo_ver', 'Lector');
    Docente::firstOrCreate(
        ['id_usuario' => $soloLecturaUser->id_usuario],
        ['grado' => 'Lic.', 'titulo' => 'Licenciado', 'cargo' => 'Visitante']
    );
    actaHttpDarPermiso($soloLecturaUser, Permissions::CURSOS_VER, (int) $this->curso->id_contexto);

    $this->actingAs($soloLecturaUser)
        ->get(route('docente.cursos.gestion', $this->curso))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('docente/Gestion')
            ->where('acta', null)
        );
});

test('GET /docente/cursos/{curso}/acta renderiza Inertia docente/Acta en navegacion web y conserva JSON en getJson', function () {
    actaHttpInscribir($this->curso, $this->estudiante);
    actaHttpCrearSumativa100($this->curso, 6.2);

    // 1. Visita web/Inertia -> componente docente/Acta con props completas
    $this->actingAs($this->titularUser)
        ->get(route('docente.cursos.acta.show', $this->curso))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('docente/Acta')
            ->where('curso.id_curso', (int) $this->curso->id_curso)
            ->has('curso.etiqueta')
            ->has('precondiciones')
            ->has('estudiantes', 1)
            ->has('cola')
            ->where('permisos.puede_enviar', true)
        );

    // 2. No firmante recibe vista docente/Acta en modo consulta (puede_enviar = false)
    $this->actingAs($this->noFirmanteUser)
        ->get(route('docente.cursos.acta.show', $this->curso))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('docente/Acta')
            ->where('permisos.puede_recalcular', true)
            ->where('permisos.puede_rellenar_minimas', false)
            ->where('permisos.puede_enviar', false)
        );

    // 3. Peticion JSON pura (polling) sigue devolviendo JsonResponse
    $this->actingAs($this->titularUser)
        ->getJson(route('docente.cursos.acta.show', $this->curso))
        ->assertOk()
        ->assertJsonPath('curso.id_curso', (int) $this->curso->id_curso)
        ->assertJsonPath('precondiciones.titulares_firmantes.0.id_usuario', (int) $this->titularUser->id_usuario)
        ->assertJsonPath('precondiciones.titulares_firmantes.0.es_principal', true)
        ->assertJsonPath('es_admin_representacion', false)
        ->assertJsonPath('permisos.puede_enviar', true);
});

test('GET /admin/cursos/{curso}/acta y /admin/actas/cola renderizan Inertia admin/Acta y admin/ActaCola y autorizan rol Admin global', function () {
    actaHttpInscribir($this->curso, $this->estudiante);
    actaHttpCrearSumativa100($this->curso, 6.0);
    actaHttpInsertarJobPendiente((int) $this->curso->id_curso);
    actaHttpInsertarJobFallido((int) $this->curso->id_curso, 'Fallo cola test');

    // Admin global con rol 'Admin' (sin wildcard `*`)
    $rolAdminUser = actaHttpUsuario('20222333-4', 'aht_rol_admin', 'Gestor');
    $rolAdmin = Rol::firstOrCreate(['nombre' => 'Admin'], ['creado_por' => $this->adminUser->id_usuario]);
    UsuarioRolAsignacion::create([
        'id_usuario'               => $rolAdminUser->id_usuario,
        'id_rol'                   => $rolAdmin->id_rol,
        'id_contexto'              => $this->globalCtx,
        'asignado_por'             => $this->adminUser->id_usuario,
        'creado_por'               => $this->adminUser->id_usuario,
        'fecha_inicio_planificada' => now()->subMinute(),
        'fecha_fin_planificada'    => now()->addYears(10),
        'esta_activo'              => true,
        'fue_borrado'              => false,
    ]);
    app(PermissionCache::class)->olvidarUsuario((int) $rolAdminUser->id_usuario);

    // 1. Pre-Acta Admin via Inertia
    $this->actingAs($rolAdminUser)
        ->get(route('admin.cursos.acta.show', $this->curso))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/Acta')
            ->where('curso.id_curso', (int) $this->curso->id_curso)
            ->where('es_admin_representacion', true)
            ->where('permisos.puede_enviar', true)
            ->where('permisos.puede_rellenar_minimas', true)
            ->has('precondiciones.titulares_firmantes', 1)
        );

    // 2. Pre-Acta Admin JSON
    $this->actingAs($rolAdminUser)
        ->getJson(route('admin.cursos.acta.show', $this->curso))
        ->assertOk()
        ->assertJsonPath('es_admin_representacion', true)
        ->assertJsonPath('permisos.puede_enviar', true);

    // 3. Monitor de Cola via Inertia
    $this->actingAs($rolAdminUser)
        ->get(route('admin.actas.cola.index'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('admin/ActaCola')
            ->where('solo_actas', true)
            ->where('resumen.pendientes', 1)
            ->where('resumen.fallidos', 1)
            ->has('pendientes', 1)
            ->has('fallidos', 1)
        );

    // 4. Monitor de Cola JSON sigue funcionando igual
    $this->actingAs($rolAdminUser)
        ->getJson(route('admin.actas.cola.index'))
        ->assertOk()
        ->assertJsonPath('resumen.pendientes', 1)
        ->assertJsonPath('resumen.fallidos', 1);
});
