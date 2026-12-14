<?php

use App\Contracts\Intranet\ActaExternaStatusChecker;
use App\Contracts\Intranet\ActaExternaWriter;
use App\DTOs\Intranet\EstadoActaExterna;
use App\DTOs\Intranet\PayloadEnvioActaExterna;
use App\DTOs\Intranet\ResultadoEnvioActaExterna;
use App\Enums\Curso\EstadoActa;
use App\Enums\Curso\EstadoCurso;
use App\Enums\Curso\SituacionActa;
use App\Enums\DB\TipoActividad;
use App\Exceptions\ActaNoEnviableException;
use App\Exceptions\CursoCerradoException;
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
use App\Models\Curso\ActaEventoLog;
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
use App\Services\Agenda\GrupoIndividualService;
use App\Services\Authorization\GlobalContextService;
use App\Services\Authorization\PermissionCache;
use App\Services\Curso\ActaEnvioService;
use App\Services\Curso\CalculoActaCursoService;
use App\Services\Curso\ExamenActividadService;
use App\Services\CursoService;
use App\Services\Intranet\UnconfiguredActaExternaWriter;
use App\Services\IntranetService;
use App\Support\Permissions;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;

uses(DatabaseTransactions::class);

function cierreUsuario(string $rut, string $username, string $nombre1 = 'Acta', ?string $apellido1 = null): Usuario
{
    $usuario = Usuario::firstOrCreate(
        ['rut' => $rut],
        [
            'username'    => $username,
            'passhash'    => bcrypt('password'),
            'nombre1'     => $nombre1,
            'apellido1'   => $apellido1 ?? $username,
            'esta_activo' => true,
        ]
    );
    $usuario->forceFill(['fecha_cambio_passhash' => now()])->save();

    return $usuario;
}

function cierreCrearCurso($test, ?int $idDocenteTitular = null, array $extras = []): Curso
{
    return app(CursoService::class)->create([
        'id_asignatura'                => $test->asignatura->id_asignatura,
        'id_plan'                      => $test->plan->id_plan,
        'agno_real'                    => 2026,
        'semestre_real'                => 1,
        'fecha_inicio'                 => '2026-03-02',
        'id_docente_sugerido'          => $idDocenteTitular ?? $test->docenteTitular1->id_docente,
        'id_tipo_componente_principal' => $test->tipoCatedra->id_tipo_componente,
        'tipos_componente_ids'         => $extras['tipos_componente_ids'] ?? [$test->tipoTaller->id_tipo_componente],
    ]);
}

function cierreInscribir(Curso $curso, Estudiante $estudiante, string $codInscripcion = '987001', string $estado = 'INSCRITO'): InscripcionCurso
{
    $ins = InscripcionCurso::create([
        'id_curso'            => $curso->id_curso,
        'id_estudiante'       => $estudiante->id_estudiante,
        'cod_inscripcion_uta' => $codInscripcion,
        'num_intento'         => 1,
        'fecha_inscripcion'   => now()->toDateString(),
        'estado_inscripcion'  => $estado,
    ]);

    $compPrincipal = $curso->componentes()->where('genera_acta', true)->first();
    if ($compPrincipal !== null && $estado === 'INSCRITO') {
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

function cierreCrearSumativa(Curso $curso, Componente $componente, Unidad $unidad, string $nombre, float $ponderacion, bool $visible = true, TipoActividad $tipo = TipoActividad::SUMATIVA): Actividad
{
    $actividad = Actividad::create([
        'nombre'         => $nombre,
        'visible'        => $visible,
        'ponderacion'    => $ponderacion,
        'exigencia'      => 60,
        'tipo_actividad' => $tipo->value,
        'tipo_entrega'   => 'presencial',
        'es_grupal'      => false,
        'id_componente'  => $componente->id_componente,
        'id_unidad'      => $unidad->id_unidad,
    ]);

    app(GrupoIndividualService::class)->asegurarGruposDelCurso($curso, $actividad);

    return $actividad;
}

function cierrePonerNota(Estudiante $estudiante, Actividad $actividad, float $nota): void
{
    IntegranteGrupo::where('id_estudiante', $estudiante->id_estudiante)
        ->whereHas('actividadAsignadaGrupo', fn ($q) => $q->where('id_actividad', $actividad->id_actividad))
        ->update(['nota_individual' => $nota]);
}

function cierrePonerNotaExamen(Curso $curso, Estudiante $estudiante, float $nota): void
{
    $compCatedra = $curso->componentes()->where('genera_acta', true)->firstOrFail();
    $examen = app(ExamenActividadService::class)->asegurarExamenParaComponente($compCatedra);
    app(GrupoIndividualService::class)->asegurarGrupo($examen, (int) $estudiante->id_estudiante);
    cierrePonerNota($estudiante, $examen, $nota);
}

function cierreCrearFakeStatusChecker(): object
{
    return new class implements ActaExternaStatusChecker
    {
        public int $llamadas = 0;
        public bool $existeAbierta = false;
        public bool $firmada = false;
        public bool $enviadaRegistraduria = false;
        public ?int $cbaIdOracle = null;
        public ?Carbon $fechaFirma = null;

        public function consultarEstado(Curso $curso, ?Acta $acta = null): EstadoActaExterna
        {
            $this->llamadas++;

            if ($this->firmada || $this->enviadaRegistraduria || $this->existeAbierta) {
                $cerrada = $this->firmada || $this->enviadaRegistraduria;

                return new EstadoActaExterna(
                    existeEnOracle: true,
                    cbaIdOracle: $this->cbaIdOracle ?? ($acta?->cba_id_oracle ?? 900001),
                    curCodigoOracle: $acta?->cur_codigo_oracle ?? 55001,
                    firmadaEnIntranet: $this->firmada,
                    enviadaARegistraduria: $this->enviadaRegistraduria,
                    fechaFirmaExterna: $this->firmada ? ($this->fechaFirma ?? now()->subMinutes(5)) : null,
                    fechaEnvioRegistraduria: $this->enviadaRegistraduria ? now()->subMinutes(2) : null,
                    cabeceraRaw: [
                        'CBA_ID'           => $this->cbaIdOracle ?? 900001,
                        'CBA_FECHA_CIERRE' => $cerrada ? now()->toDateTimeString() : null,
                    ],
                );
            }

            return EstadoActaExterna::noEncontrada(
                curCodigoOracle: $acta?->cur_codigo_oracle,
                cbaIdOracle: $acta?->cba_id_oracle,
            );
        }
    };
}

function cierreCrearFakeWriter(): object
{
    return new class implements ActaExternaWriter
    {
        /** @var array<int, PayloadEnvioActaExterna> */
        public array $payloadsRecibidos = [];
        public int $siguienteCbaId = 900001;
        public bool $simularFalloUnaVez = false;
        public ?int $forzarCbaIdInvalido = null;

        public function enviar(PayloadEnvioActaExterna $payload): ResultadoEnvioActaExterna
        {
            $this->payloadsRecibidos[] = $payload;

            if ($this->simularFalloUnaVez) {
                $this->simularFalloUnaVez = false;
                throw new RuntimeException('Timeout Oracle simulado al escribir REG_CAB_ACTA');
            }

            if ($this->forzarCbaIdInvalido !== null) {
                return new ResultadoEnvioActaExterna(
                    cbaIdOracle: $this->forzarCbaIdInvalido,
                    esCreacion: $payload->esPrimerEnvio(),
                );
            }

            $esCreacion = $payload->esPrimerEnvio();
            $cbaId = $esCreacion ? $this->siguienteCbaId : (int) $payload->cbaIdOracle;

            return new ResultadoEnvioActaExterna(
                cbaIdOracle: $cbaId,
                esCreacion: $esCreacion,
                cabeceraOracleSnapshot: [
                    'CBA_ID'         => $cbaId,
                    'CBA_USUARIO'    => $payload->rutTitularSinDv(),
                    'CBA_FECHA_CIERRE' => null,
                ],
                metadata: [
                    'version' => $payload->version,
                    'modo'    => $esCreacion ? 'INSERT' : 'UPDATE',
                ],
            );
        }
    };
}

beforeEach(function () {
    $intranetMock = Mockery::mock(IntranetService::class);
    $intranetMock->shouldReceive('resolverComponentesDesdeParametros')->andReturn(collect());
    app()->instance(IntranetService::class, $intranetMock);

    $this->statusCheckerFake = cierreCrearFakeStatusChecker();
    $this->writerFake = cierreCrearFakeWriter();
    app()->instance(ActaExternaStatusChecker::class, $this->statusCheckerFake);
    app()->instance(ActaExternaWriter::class, $this->writerFake);

    $facultad = Facultad::firstOrCreate(['nombre' => 'ACT Test Facultad'], ['id_contexto' => 1]);
    $departamento = Departamento::firstOrCreate(
        ['nombre' => 'ACT Test Departamento'],
        ['id_facultad' => $facultad->id_facultad, 'id_contexto' => 1]
    );
    $this->carrera = Carrera::firstOrCreate(
        ['nombre' => 'ACT Test Carrera'],
        ['id_departamento' => $departamento->id_departamento, 'id_contexto' => 1]
    );
    $this->plan = Plan::firstOrCreate(
        ['id_carrera' => $this->carrera->id_carrera, 'agno_plan' => 2026, 'version_plan' => 1],
        ['id_contexto' => 1]
    );
    $this->asignatura = Asignatura::firstOrCreate(
        ['cod_asignatura' => 'ACT-401'],
        [
            'nombre'            => 'Asignatura Actas Cierre Test',
            'creditos_sct'      => 4,
            'horas_catedra'     => 3,
            'horas_taller'      => 2,
            'horas_laboratorio' => 0,
            'horas_dirigidas'   => 0,
            'horas_autonomas'   => 0,
        ]
    );
    AsignacionPlan::firstOrCreate(
        ['id_plan' => $this->plan->id_plan, 'id_asignatura' => $this->asignatura->id_asignatura],
        ['tipo_ramo' => 1, 'agno_planificado' => 1, 'semestre_planificado' => 1]
    );

    $this->tipoCatedra = TipoComponente::firstOrCreate(['tipo' => 'Cátedra']);
    $this->tipoTaller = TipoComponente::firstOrCreate(['tipo' => 'Taller']);

    // SuperAdmin (wildcard '*')
    $this->adminUser = cierreUsuario('19444001-1', 'act_superadmin', 'Admin', 'Sistema');
    $permisoWildcard = Permiso::firstOrCreate(
        ['slug' => Permissions::GLOBAL_WILDCARD->value],
        ['nombre' => 'SuperAdmin Wildcard', 'descripcion' => 'Acceso total del sistema']
    );
    UsuarioPermisoEspecial::updateOrCreate(
        [
            'id_usuario'  => $this->adminUser->id_usuario,
            'id_permiso'  => $permisoWildcard->id_permiso,
            'id_contexto' => app(GlobalContextService::class)->getContextId(),
        ],
        [
            'esta_permitido'           => true,
            'puede_delegar'            => true,
            'esta_activo'              => true,
            'fue_borrado'              => false,
            'fecha_inicio_planificada' => now()->subMinute(),
            'fecha_fin_planificada'    => now()->addYears(100),
            'fecha_fin_real'           => null,
            'creado_por'               => $this->adminUser->id_usuario,
        ]
    );
    app(PermissionCache::class)->olvidarUsuario((int) $this->adminUser->id_usuario);

    // Docente titular 1
    $this->docenteUser1 = cierreUsuario('18444002-2', 'act_titular_1', 'Carlos', 'Titular');
    $this->docenteTitular1 = Docente::firstOrCreate(
        ['id_usuario' => $this->docenteUser1->id_usuario],
        ['grado' => 'Magister', 'titulo' => 'Profesor', 'cargo' => 'Titular']
    );

    // Docente titular 2 (colegiado)
    $this->docenteUser2 = cierreUsuario('18444003-3', 'act_titular_2', 'Ana', 'Colegiada');
    $this->docenteTitular2 = Docente::firstOrCreate(
        ['id_usuario' => $this->docenteUser2->id_usuario],
        ['grado' => 'Magister', 'titulo' => 'Profesora', 'cargo' => 'Titular']
    );

    // Docente colaborador
    $this->colabUser = cierreUsuario('18444004-4', 'act_colaborador', 'Luis', 'Colab');
    $this->docenteColab = Docente::firstOrCreate(
        ['id_usuario' => $this->colabUser->id_usuario],
        ['grado' => 'Licenciado', 'titulo' => 'Docente', 'cargo' => 'Colaborador']
    );

    // Estudiantes
    $this->estudiantes = collect([1, 2, 3])->map(function (int $i) {
        $u = cierreUsuario("2144400{$i}-{$i}", "act_est_{$i}", "Estudiante{$i}", "Apellido{$i}");

        return Estudiante::firstOrCreate(
            ['id_usuario' => $u->id_usuario],
            ['id_carrera' => $this->carrera->id_carrera, 'agno_ingreso' => 2025]
        );
    })->all();
});

it('1. rechaza sumativas visibles != 100% y acepta con tolerancia de punto flotante', function () {
    $curso = cierreCrearCurso($this);
    $compCatedra = $curso->componentes()->where('genera_acta', true)->firstOrFail();
    $compTaller = $curso->componentes()->where('genera_acta', false)->firstOrFail();
    $unidad = Unidad::create(['id_curso' => $curso->id_curso, 'num_unidad' => 1, 'nombre' => 'U1']);

    cierreInscribir($curso, $this->estudiantes[0], '987101');

    // Sumativas visibles suman 80%, pero hay una formativa (20%) y una sumativa oculta (20%) que deben ignorarse
    $s1 = cierreCrearSumativa($curso, $compCatedra, $unidad, 'Certamen 1', 50.0, true);
    $s2 = cierreCrearSumativa($curso, $compCatedra, $unidad, 'Certamen 2', 30.0, true);
    cierreCrearSumativa($curso, $compCatedra, $unidad, 'Sumativa Oculta', 20.0, false);
    cierreCrearSumativa($curso, $compCatedra, $unidad, 'Formativa', 20.0, true, TipoActividad::FORMATIVA);
    app(ExamenActividadService::class)->asegurarExamenParaComponente($compCatedra);

    cierrePonerNota($this->estudiantes[0], $s1, 5.5);
    cierrePonerNota($this->estudiantes[0], $s2, 5.5);

    // Programa con peso 20% en Taller pero 0 sumativas visibles en Taller
    Programa::create([
        'id_curso'         => $curso->id_curso,
        'version_programa' => 1,
        'estado'           => 'APROBADO',
        'es_actual'        => true,
        'creado_por'       => $this->docenteUser1->id_usuario,
        'data_syllabus'    => [
            'secciones' => [
                'IX' => [
                    'contenido' => [
                        'tabla_componentes' => [
                            ['componente' => 'Cátedra', 'porcentaje' => 80, 'genera_acta' => true],
                            ['componente' => 'Taller', 'porcentaje' => 20, 'genera_acta' => false],
                        ],
                    ],
                ],
            ],
        ],
    ]);

    $service = app(ActaEnvioService::class);

    try {
        $service->enviar($curso, $this->docenteUser1);
        $this->fail('Se esperaba ActaNoEnviableException por ponderación != 100%.');
    } catch (ActaNoEnviableException $e) {
        expect($e->getStatusCode())->toBe(422)
            ->and($e->errores)->toHaveKey('sumativas_ponderacion')
            ->and($e->errores['sumativas_ponderacion'])->toHaveCount(2);
    }

    expect($this->writerFake->payloadsRecibidos)->toBeEmpty();

    // Ajustar Cátedra a 100% (40 + 30 + 30) y Taller a 100%
    $s1->update(['ponderacion' => 40]);
    $s2->update(['ponderacion' => 30]);
    $s3 = cierreCrearSumativa($curso, $compCatedra, $unidad, 'Certamen 3', 30, true);
    cierrePonerNota($this->estudiantes[0], $s3, 5.5);

    $t1 = cierreCrearSumativa($curso, $compTaller, $unidad, 'Taller 1', 100.0, true);
    cierrePonerNota($this->estudiantes[0], $t1, 6.0);

    $envio = $service->enviar($curso, $this->docenteUser1);

    expect($envio->estado_envio)->toBe(ActaEnvio::ESTADO_ENVIADO)
        ->and($envio->version)->toBe(1)
        ->and($this->writerFake->payloadsRecibidos)->toHaveCount(1);
});

it('2. rechaza notas sumativas faltantes o A_EXAMEN sin nota y permite enviar tras rellenarNotasFaltantesConMinima()', function () {
    $curso = cierreCrearCurso($this);
    $compCatedra = $curso->componentes()->where('genera_acta', true)->firstOrFail();
    $unidad = Unidad::create(['id_curso' => $curso->id_curso, 'num_unidad' => 1, 'nombre' => 'U1']);

    $est1 = $this->estudiantes[0];
    $est2 = $this->estudiantes[1];
    cierreInscribir($curso, $est1, '987201');
    cierreInscribir($curso, $est2, '987202');

    $s1 = cierreCrearSumativa($curso, $compCatedra, $unidad, 'Prueba 1', 50.0, true);
    $s2 = cierreCrearSumativa($curso, $compCatedra, $unidad, 'Prueba 2', 50.0, true);
    app(ExamenActividadService::class)->asegurarExamenParaComponente($compCatedra);

    // est1: falta s2 (INCOMPLETO; al rellenar con 1.0 queda 1.0 -> REPROBADO_NOTA). est2: promedio 3.9 -> A_EXAMEN sin nota de examen
    cierrePonerNota($est1, $s1, 1.0);
    cierrePonerNota($est2, $s1, 3.8);
    cierrePonerNota($est2, $s2, 4.0);

    $service = app(ActaEnvioService::class);

    try {
        $service->enviar($curso, $this->docenteUser1);
        $this->fail('Se esperaba ActaNoEnviableException.');
    } catch (ActaNoEnviableException $e) {
        expect($e->getStatusCode())->toBe(422)
            ->and($e->sugiereRellenoMinimas())->toBeTrue()
            ->and($e->errores)->toHaveKeys(['notas_sumativas_faltantes', 'examenes_pendientes'])
            ->and($e->getMessage())->toContain('rellenarNotasFaltantesConMinima');
    }

    expect($this->writerFake->payloadsRecibidos)->toBeEmpty();

    // Relleno institucional con 1.0
    $curso->rellenarNotasFaltantesConMinima($this->adminUser, 'Cierre de prueba');

    $envio = $service->enviar($curso, $this->docenteUser1);

    $insEst2 = InscripcionCurso::where('id_curso', $curso->id_curso)
        ->where('id_estudiante', $est2->id_estudiante)
        ->firstOrFail();

    expect($envio->estado_envio)->toBe(ActaEnvio::ESTADO_ENVIADO)
        ->and($insEst2->situacion_acta)->toBe(SituacionActa::REPROBADO_EXAMEN->value)
        ->and((float) $insEst2->nota_examen)->toBe(1.0)
        ->and($insEst2->notas_pendientes_count)->toBe(0);
});

it('3. rechaza curso sin inscritos o sin docente titular con RUT válido', function () {
    $curso = cierreCrearCurso($this);
    $compCatedra = $curso->componentes()->where('genera_acta', true)->firstOrFail();
    $unidad = Unidad::create(['id_curso' => $curso->id_curso, 'num_unidad' => 1, 'nombre' => 'U1']);
    cierreCrearSumativa($curso, $compCatedra, $unidad, 'Única', 100.0, true);

    // Quitar RUT válido al titular (poner texto inválido para validar Rut::normalizarSiValido)
    DB::table('usuario.usuario')
        ->where('id_usuario', $this->docenteUser1->id_usuario)
        ->update(['rut' => 'SIN_RUT_VALIDO']);

    $service = app(ActaEnvioService::class);

    try {
        $service->enviar($curso, $this->adminUser);
        $this->fail('Se esperaba ActaNoEnviableException.');
    } catch (ActaNoEnviableException $e) {
        expect($e->errores)->toHaveKeys(['sin_inscritos', 'titular_firmante']);
    }

    expect(ActaEnvio::where('id_curso', $curso->id_curso)->count())->toBe(0)
        ->and($this->writerFake->payloadsRecibidos)->toBeEmpty();
});

it('4. ciclo completo v1 -> edición -> DESACTUALIZADO -> reversión -> ENVIADO -> edición -> v2 sobre mismo cba_id_oracle', function () {
    $curso = cierreCrearCurso($this);
    $compCatedra = $curso->componentes()->where('genera_acta', true)->firstOrFail();
    $unidad = Unidad::create(['id_curso' => $curso->id_curso, 'num_unidad' => 1, 'nombre' => 'U1']);
    $est1 = $this->estudiantes[0];
    cierreInscribir($curso, $est1, '987401');

    $s1 = cierreCrearSumativa($curso, $compCatedra, $unidad, 'Certamen Único', 100.0, true);
    cierrePonerNota($est1, $s1, 5.5);

    $service = app(ActaEnvioService::class);
    $calculoService = app(CalculoActaCursoService::class);

    // 1) Envío v1
    $envioV1 = $service->enviar($curso, $this->docenteUser1);
    $acta = Acta::where('id_curso', $curso->id_curso)->firstOrFail();

    expect($envioV1->version)->toBe(1)
        ->and($envioV1->cba_id_oracle)->toBe(900001)
        ->and($envioV1->enviado_por_admin)->toBeFalse()
        ->and($acta->version_actual)->toBe(1)
        ->and($acta->estado_acta)->toBe(EstadoActa::ENVIADO->value)
        ->and($acta->hash_ultimo_envio)->toBe($acta->hash_preacta_actual)
        ->and($acta->fecha_primer_envio)->not->toBeNull()
        ->and(ActaEventoLog::where('id_curso', $curso->id_curso)->where('tipo_evento', 'ACTA_ENVIADA')->exists())->toBeTrue();

    $fechaPrimerEnvio = $acta->fecha_primer_envio->toIso8601String();

    // 2) Modificar nota -> DESACTUALIZADO
    cierrePonerNota($est1, $s1, 6.2);
    $resDesact = $calculoService->recalcularParaCurso($curso, $this->docenteUser1);
    expect($resDesact->estadoNuevo)->toBe(EstadoActa::DESACTUALIZADO);

    // 3) Revertir nota -> restaura ENVIADO automáticamente
    cierrePonerNota($est1, $s1, 5.5);
    $resRest = $calculoService->recalcularParaCurso($curso, $this->docenteUser1);
    expect($resRest->estadoNuevo)->toBe(EstadoActa::ENVIADO);

    // 4) Nueva edición y envío v2 reutilizando mismo cba_id_oracle
    cierrePonerNota($est1, $s1, 6.5);
    $envioV2 = $service->enviar($curso, $this->docenteUser1);
    $acta->refresh();

    expect($envioV2->version)->toBe(2)
        ->and($envioV2->cba_id_oracle)->toBe(900001)
        ->and($this->writerFake->payloadsRecibidos[1]->esPrimerEnvio())->toBeFalse()
        ->and($this->writerFake->payloadsRecibidos[1]->cbaIdOracle)->toBe(900001)
        ->and($acta->version_actual)->toBe(2)
        ->and($acta->fecha_primer_envio->toIso8601String())->toBe($fechaPrimerEnvio)
        ->and(ActaEnvio::exitosos()->where('id_acta', $acta->id_acta)->count())->toBe(2)
        ->and(ActaEnvio::where('id_acta', $acta->id_acta)->where('version', 1)->firstOrFail()->snapshot_alumnos[0]['promedio_final'])->toBe(5.5)
        ->and($envioV2->snapshot_alumnos[0]['promedio_final'])->toBe(6.5)
        ->and(ActaEventoLog::where('id_curso', $curso->id_curso)->where('tipo_evento', 'ACTA_REENVIADA')->exists())->toBeTrue();
});

it('5. registra representación legal administrativa en curso colegiado con múltiples titulares', function () {
    $curso = cierreCrearCurso($this);
    $compCatedra = $curso->componentes()->where('genera_acta', true)->firstOrFail();
    $compTaller = $curso->componentes()->where('genera_acta', false)->firstOrFail();
    $unidad = Unidad::create(['id_curso' => $curso->id_curso, 'num_unidad' => 1, 'nombre' => 'U1']);

    DocenteComponente::create([
        'id_docente'    => $this->docenteTitular2->id_docente,
        'id_componente' => $compTaller->id_componente,
        'es_titular'    => true,
    ]);
    DocenteComponente::create([
        'id_docente'    => $this->docenteColab->id_docente,
        'id_componente' => $compTaller->id_componente,
        'es_titular'    => false,
    ]);

    cierreInscribir($curso, $this->estudiantes[0], '987501');
    $s1 = cierreCrearSumativa($curso, $compCatedra, $unidad, 'Certamen', 100.0, true);
    cierrePonerNota($this->estudiantes[0], $s1, 5.0);

    $service = app(ActaEnvioService::class);
    $envio = $service->enviar($curso, $this->adminUser, '10.20.30.40');

    $esperados = collect([
        (int) $this->docenteUser1->id_usuario,
        (int) $this->docenteUser2->id_usuario,
    ])->sort()->values()->all();

    $payload = $this->writerFake->payloadsRecibidos[0];
    $log = ActaEventoLog::where('id_curso', $curso->id_curso)
        ->where('tipo_evento', 'ACTA_ENVIADA')
        ->firstOrFail();

    expect($payload->rutTitularPrincipal)->toBe('18444002-2')
        ->and($payload->rutTitularSinDv())->toBe('18444002')
        ->and($payload->titularesFirmantesIds)->toBe($esperados)
        ->and($payload->idUsuarioActor)->toBe((int) $this->adminUser->id_usuario)
        ->and($payload->enviadoPorAdmin)->toBeTrue()
        ->and($envio->titulares_firmantes_ids)->toBe($esperados)
        ->and($envio->id_usuario_actor)->toBe((int) $this->adminUser->id_usuario)
        ->and($envio->enviado_por_admin)->toBeTrue()
        ->and($envio->ip_emisor)->toBe('10.20.30.40')
        ->and($log->titulares_firmantes_ids)->toBe($esperados)
        ->and($log->ejecutado_por_admin)->toBeTrue();

    // Si docenteTitular1 además tiene rol Administrador y envía él mismo -> enviado_por_admin = false
    $rolAdmin = Rol::firstOrCreate(['nombre' => 'Administrador'], ['creado_por' => $this->adminUser->id_usuario]);
    UsuarioRolAsignacion::firstOrCreate(
        ['id_usuario' => $this->docenteUser1->id_usuario, 'id_rol' => $rolAdmin->id_rol, 'id_contexto' => 1],
        [
            'asignado_por'             => $this->adminUser->id_usuario,
            'fecha_inicio_planificada' => now()->subMinute(),
            'fecha_fin_planificada'    => now()->addYears(100),
            'esta_activo'              => true,
            'fue_eliminado'            => false,
            'creado_por'               => $this->adminUser->id_usuario,
        ]
    );

    $envioTitular = $service->enviar($curso, $this->docenteUser1, '10.20.30.41');
    expect($envioTitular->enviado_por_admin)->toBeFalse();
});

it('6. maneja fallo transitorio del writer y reintento limpio sin colisión de uq_acta_envio_version', function () {
    $curso = cierreCrearCurso($this);
    $compCatedra = $curso->componentes()->where('genera_acta', true)->firstOrFail();
    $unidad = Unidad::create(['id_curso' => $curso->id_curso, 'num_unidad' => 1, 'nombre' => 'U1']);

    cierreInscribir($curso, $this->estudiantes[0], '987601');
    $s1 = cierreCrearSumativa($curso, $compCatedra, $unidad, 'Certamen', 100.0, true);
    cierrePonerNota($this->estudiantes[0], $s1, 5.0);

    $this->writerFake->simularFalloUnaVez = true;
    $service = app(ActaEnvioService::class);

    expect(fn () => $service->enviar($curso, $this->docenteUser1))
        ->toThrow(RuntimeException::class, 'Timeout Oracle simulado');

    $acta = Acta::where('id_curso', $curso->id_curso)->firstOrFail();
    $envioFallido = ActaEnvio::where('id_acta', $acta->id_acta)->where('version', 1)->firstOrFail();

    expect($acta->version_actual)->toBe(0)
        ->and($acta->cba_id_oracle)->toBeNull()
        ->and($acta->estado_acta)->not->toBe(EstadoActa::ENVIADO->value)
        ->and($envioFallido->estado_envio)->toBe(ActaEnvio::ESTADO_FALLIDO)
        ->and($envioFallido->error_detalle)->toContain('Timeout Oracle simulado')
        ->and(ActaEventoLog::where('id_curso', $curso->id_curso)->where('tipo_evento', 'ACTA_ENVIO_FALLIDO')->exists())->toBeTrue();

    // Reintento exitoso sobre la misma versión 1
    $envioExitoso = $service->enviar($curso, $this->docenteUser1);
    $acta->refresh();

    expect($envioExitoso->version)->toBe(1)
        ->and($envioExitoso->estado_envio)->toBe(ActaEnvio::ESTADO_ENVIADO)
        ->and($envioExitoso->error_detalle)->toBeNull()
        ->and($acta->version_actual)->toBe(1)
        ->and(ActaEnvio::where('id_acta', $acta->id_acta)->count())->toBe(1)
        ->and(ActaEventoLog::where('id_curso', $curso->id_curso)->where('tipo_evento', 'ACTA_ENVIADA')->exists())->toBeTrue();
});

it('7. detecta firma externa en vivo -> RECHAZADO_FIRMADA + cierre atómico + candado 423', function () {
    $curso = cierreCrearCurso($this);
    $compCatedra = $curso->componentes()->where('genera_acta', true)->firstOrFail();
    $unidad = Unidad::create(['id_curso' => $curso->id_curso, 'num_unidad' => 1, 'nombre' => 'U1']);

    $est1 = $this->estudiantes[0];
    cierreInscribir($curso, $est1, '987701');
    $s1 = cierreCrearSumativa($curso, $compCatedra, $unidad, 'Certamen', 100.0, true);
    cierrePonerNota($est1, $s1, 5.0);

    $service = app(ActaEnvioService::class);
    $service->enviar($curso, $this->docenteUser1);

    // Simular que el docente firmó el acta en Intranet
    $this->statusCheckerFake->firmada = true;
    $this->statusCheckerFake->fechaFirma = now()->subMinute();
    $llamadasPreviasWriter = count($this->writerFake->payloadsRecibidos);

    expect(fn () => $service->enviar($curso, $this->adminUser, '10.99.0.1'))
        ->toThrow(CursoCerradoException::class);

    $curso->refresh();
    $acta = Acta::where('id_curso', $curso->id_curso)->firstOrFail();
    $logRechazo = ActaEventoLog::where('id_curso', $curso->id_curso)
        ->where('tipo_evento', 'RECHAZADO_FIRMADA')
        ->firstOrFail();

    expect(count($this->writerFake->payloadsRecibidos))->toBe($llamadasPreviasWriter)
        ->and($curso->estado_interno)->toBe(EstadoCurso::CERRADO->value)
        ->and($curso->estado_acta)->toBe(EstadoActa::FIRMADO_INTRANET->value)
        ->and($acta->estado_acta)->toBe(EstadoActa::FIRMADO_INTRANET->value)
        ->and($acta->fecha_firma_externa)->not->toBeNull()
        ->and(ActaEventoLog::where('id_curso', $curso->id_curso)->where('tipo_evento', 'ACTA_FIRMADA_INTRANET')->exists())->toBeTrue()
        ->and($logRechazo->estado_anterior)->toBe(EstadoActa::ENVIADO->value)
        ->and($logRechazo->estado_nuevo)->toBe(EstadoActa::FIRMADO_INTRANET->value)
        ->and($logRechazo->ejecutado_por_admin)->toBeTrue();

    // Candado 423 activo en dominio y en ruta HTTP mutadora
    expect(fn () => $curso->asegurarAbierto())->toThrow(CursoCerradoException::class)
        ->and(fn () => $curso->rellenarNotasFaltantesConMinima($this->adminUser))->toThrow(CursoCerradoException::class);

    $integrante = IntegranteGrupo::where('id_estudiante', $est1->id_estudiante)
        ->whereHas('actividadAsignadaGrupo', fn ($q) => $q->where('id_actividad', $s1->id_actividad))
        ->firstOrFail();
    expect(fn () => $integrante->update(['nota_individual' => 6.0]))->toThrow(CursoCerradoException::class);

    $this->actingAs($this->adminUser)
        ->putJson(route('admin.cursos.update', ['curso' => $curso->id_curso]), ['nombre' => 'Editado'])
        ->assertStatus(423)
        ->assertJsonPath('code', 'CURSO_CERRADO');
});

it('8. construye snapshot_alumnos completo (examen_anulado, ins_id_oracle) y excluye RETIRADO', function () {
    $curso = cierreCrearCurso($this);
    $compCatedra = $curso->componentes()->where('genera_acta', true)->firstOrFail();
    $unidad = Unidad::create(['id_curso' => $curso->id_curso, 'num_unidad' => 1, 'nombre' => 'U1']);

    $est1 = $this->estudiantes[0];
    $est2 = $this->estudiantes[1];
    $estRetirado = $this->estudiantes[2];

    cierreInscribir($curso, $est1, '987801', 'INSCRITO');
    cierreInscribir($curso, $est2, '987802', 'INSCRITO');
    cierreInscribir($curso, $estRetirado, '987803', 'RETIRADO');

    $s1 = cierreCrearSumativa($curso, $compCatedra, $unidad, 'Certamen 1', 100.0, true);
    // est1: eximido (>= 4.0) pero con examen rendido -> se anula examen automáticamente
    cierrePonerNota($est1, $s1, 5.0);
    cierrePonerNotaExamen($curso, $est1, 3.0);

    // est2: va a examen (3.8) y rinde examen (5.0) -> APROBADO_EXAMEN
    cierrePonerNota($est2, $s1, 3.8);
    cierrePonerNotaExamen($curso, $est2, 5.0);

    $envio = app(ActaEnvioService::class)->enviar($curso, $this->docenteUser1);
    $snapshot = $envio->snapshot_alumnos;

    expect($snapshot)->toHaveCount(2)
        ->and($snapshot[0]['id_estudiante'])->toBe((int) $est1->id_estudiante)
        ->and($snapshot[0]['ins_id_oracle'])->toBe(987801)
        ->and($snapshot[0]['rut'])->toBe('21444001-1')
        ->and($snapshot[0]['examen_anulado'])->toBeTrue()
        ->and($snapshot[0]['situacion_acta'])->toBe(SituacionActa::EXIMIDO->value)
        ->and($snapshot[0]['notas_pendientes_count'])->toBe(0)
        ->and($snapshot[0]['detalle_calculo_acta'])->toBeArray()
        ->and($snapshot[1]['id_estudiante'])->toBe((int) $est2->id_estudiante)
        ->and($snapshot[1]['ins_id_oracle'])->toBe(987802)
        ->and($snapshot[1]['situacion_acta'])->toBe(SituacionActa::APROBADO_EXAMEN->value);
});

it('9. protege contra UnconfiguredActaExternaWriter y contra cambio de cba_id_oracle en v2', function () {
    $curso = cierreCrearCurso($this);
    $compCatedra = $curso->componentes()->where('genera_acta', true)->firstOrFail();
    $unidad = Unidad::create(['id_curso' => $curso->id_curso, 'num_unidad' => 1, 'nombre' => 'U1']);

    cierreInscribir($curso, $this->estudiantes[0], '987901');
    $s1 = cierreCrearSumativa($curso, $compCatedra, $unidad, 'Certamen', 100.0, true);
    cierrePonerNota($this->estudiantes[0], $s1, 5.5);

    // Primero validar UnconfiguredActaExternaWriter directamente
    app()->instance(ActaExternaWriter::class, new UnconfiguredActaExternaWriter());
    $serviceSinConfig = app(ActaEnvioService::class);

    expect(fn () => $serviceSinConfig->enviar($curso, $this->docenteUser1))
        ->toThrow(RuntimeException::class, 'ActaExternaWriter');

    // Restaurar writer operativo para v1
    app()->instance(ActaExternaWriter::class, $this->writerFake);
    $service = app(ActaEnvioService::class);
    $service->enviar($curso, $this->docenteUser1);

    // En v2, forzar que el writer devuelva un cbaIdOracle diferente -> debe abortar sin corromper curso.acta
    $this->writerFake->forzarCbaIdInvalido = 999999;

    expect(fn () => $service->enviar($curso, $this->docenteUser1))
        ->toThrow(RuntimeException::class, 'Inconsistencia crítica');

    $acta = Acta::where('id_curso', $curso->id_curso)->firstOrFail();
    expect($acta->version_actual)->toBe(1)
        ->and($acta->cba_id_oracle)->toBe(900001);
});

it('10. retoma envio v1 sin duplicar CBA_ID cuando Oracle ya creo la cabecera abierta pero PG fallo antes de guardarla', function () {
    $curso = cierreCrearCurso($this);
    $compCatedra = $curso->componentes()->where('genera_acta', true)->firstOrFail();
    $unidad = Unidad::create(['id_curso' => $curso->id_curso, 'num_unidad' => 1, 'nombre' => 'U1']);

    cierreInscribir($curso, $this->estudiantes[0], '988001');
    $s1 = cierreCrearSumativa($curso, $compCatedra, $unidad, 'Certamen', 100.0, true);
    cierrePonerNota($this->estudiantes[0], $s1, 5.7);
    app(CalculoActaCursoService::class)->recalcularParaCurso($curso, $this->docenteUser1);

    // Simular estado posterior a un fallo en PostgreSQL tras escribir en Oracle:
    // en BD local acta.cba_id_oracle sigue NULL y v1 quedó FALLIDO, mientras Oracle sí creó CBA_ID=900777 abierto.
    $actaLocal = Acta::where('id_curso', $curso->id_curso)->firstOrFail();
    ActaEnvio::create([
        'id_acta'                 => $actaLocal->id_acta,
        'id_curso'                => $curso->id_curso,
        'version'                 => 1,
        'cba_id_oracle'           => null,
        'hash_contenido'          => (string) $actaLocal->hash_preacta_actual,
        'estado_envio'            => ActaEnvio::ESTADO_FALLIDO,
        'titulares_firmantes_ids' => [$this->docenteUser1->id_usuario],
        'id_usuario_actor'        => $this->docenteUser1->id_usuario,
        'enviado_por_admin'       => false,
        'fecha_envio'             => now()->subMinute(),
        'snapshot_alumnos'        => [],
        'error_detalle'           => 'Error simulado de commit PG posterior a escritura Oracle',
    ]);

    $this->statusCheckerFake->existeAbierta = true;
    $this->statusCheckerFake->cbaIdOracle = 900777;

    $envioRecuperado = app(ActaEnvioService::class)->enviar($curso, $this->docenteUser1);
    $actaLocal->refresh();

    expect($envioRecuperado->version)->toBe(1)
        ->and($envioRecuperado->estado_envio)->toBe(ActaEnvio::ESTADO_ENVIADO)
        ->and($envioRecuperado->cba_id_oracle)->toBe(900777)
        ->and($envioRecuperado->error_detalle)->toBeNull()
        ->and($actaLocal->cba_id_oracle)->toBe(900777)
        ->and($actaLocal->version_actual)->toBe(1)
        ->and($actaLocal->estado_acta)->toBe(EstadoActa::ENVIADO->value)
        ->and($this->writerFake->payloadsRecibidos)->toHaveCount(1)
        ->and($this->writerFake->payloadsRecibidos[0]->cbaIdOracle)->toBe(900777)
        ->and($this->writerFake->payloadsRecibidos[0]->esPrimerEnvio())->toBeFalse()
        ->and(ActaEnvio::where('id_acta', $actaLocal->id_acta)->count())->toBe(1);
});
