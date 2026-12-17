<?php

use App\Enums\Curso\EstadoActa;
use App\Enums\Curso\SituacionActa;
use App\Enums\DB\TipoActividad;
use App\Models\Administrativo\AsignacionPlan;
use App\Models\Administrativo\Asignatura;
use App\Models\Administrativo\Carrera;
use App\Models\Administrativo\Departamento;
use App\Models\Administrativo\Facultad;
use App\Models\Administrativo\Plan;
use App\Models\Agenda\Actividad;
use App\Models\Agenda\ActividadAsignadaGrupo;
use App\Models\Agenda\IntegranteGrupo;
use App\Models\Curso\Acta;
use App\Models\Curso\ActaEventoLog;
use App\Models\Curso\Asistencia;
use App\Models\Curso\Clase;
use App\Models\Curso\Componente;
use App\Models\Curso\Curso;
use App\Models\Curso\InscripcionComponente;
use App\Models\Curso\InscripcionCurso;
use App\Models\Curso\Programa;
use App\Models\Curso\TipoComponente;
use App\Models\Curso\Unidad;
use App\Models\Usuario\Docente;
use App\Models\Usuario\Estudiante;
use App\Models\Usuario\Permiso;
use App\Models\Usuario\Usuario;
use App\Models\Usuario\UsuarioPermisoEspecial;
use App\Services\Authorization\GlobalContextService;
use App\Services\Authorization\PermissionCache;
use App\Services\Curso\CalculoActaCursoService;
use App\Services\CursoService;
use App\Services\IntranetService;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;

uses(DatabaseTransactions::class);

function preactaUsuario(string $rut, string $username): Usuario
{
    $usuario = Usuario::firstOrCreate(
        ['rut' => $rut],
        [
            'username' => $username,
            'passhash' => bcrypt('password'),
            'nombre1' => 'PreActa',
            'apellido1' => $username,
            'esta_activo' => true,
        ]
    );
    $usuario->forceFill(['fecha_cambio_passhash' => now()])->save();

    return $usuario;
}

function preactaEstudiante(string $rut, string $username, int $idCarrera): Estudiante
{
    $usuario = preactaUsuario($rut, $username);

    return Estudiante::firstOrCreate(
        ['id_usuario' => $usuario->id_usuario],
        ['id_carrera' => $idCarrera, 'agno_ingreso' => 2025]
    );
}

function preactaCrearCurso(object $test, string $nombre): Curso
{
    return app(CursoService::class)->create([
        'id_asignatura' => $test->asignatura->id_asignatura,
        'id_plan' => $test->plan->id_plan,
        'agno_real' => 2026,
        'semestre_real' => 1,
        'fecha_inicio' => '2026-03-02',
        'id_docente_sugerido' => $test->docente->id_docente,
        'id_tipo_componente_principal' => $test->tipoCatedra->id_tipo_componente,
        'nombre' => $nombre,
    ]);
}

function preactaAsignarNota(Actividad $actividad, Estudiante $estudiante, ?float $notaIndividual, ?float $notaGrupal = null, ?float $decimas = null): void
{
    $grupo = ActividadAsignadaGrupo::create([
        'id_actividad' => $actividad->id_actividad,
        'nota' => $notaGrupal ?? $notaIndividual,
        'diferencia_decimas' => 0,
    ]);

    IntegranteGrupo::create([
        'id_actividad_asignada_grupo' => $grupo->id_actividad_asignada_grupo,
        'id_estudiante' => $estudiante->id_estudiante,
        'nota_individual' => $notaIndividual,
        'diferencia_decimas' => $decimas,
    ]);
}

beforeEach(function () {
    $intranetMock = Mockery::mock(IntranetService::class);
    $intranetMock->shouldReceive('resolverComponentesDesdeParametros')->andReturn(collect());
    app()->instance(IntranetService::class, $intranetMock);

    $facultad = Facultad::firstOrCreate(['nombre' => 'PREACTA Test Facultad'], ['id_contexto' => 1]);
    $departamento = Departamento::firstOrCreate(
        ['nombre' => 'PREACTA Test Departamento'],
        ['id_facultad' => $facultad->id_facultad, 'id_contexto' => 1]
    );
    $this->carrera = Carrera::firstOrCreate(
        ['nombre' => 'PREACTA Test Carrera'],
        ['id_departamento' => $departamento->id_departamento, 'id_contexto' => 1]
    );
    $this->plan = Plan::firstOrCreate(
        ['id_carrera' => $this->carrera->id_carrera, 'agno_plan' => 2026, 'version_plan' => 1],
        ['id_contexto' => 1]
    );
    $this->asignatura = Asignatura::firstOrCreate(
        ['cod_asignatura' => 'PRA-101'],
        [
            'nombre' => 'Asignatura PreActa Test',
            'creditos_sct' => 4,
            'horas_catedra' => 3,
            'horas_taller' => 2,
            'horas_laboratorio' => 0,
            'horas_dirigidas' => 0,
            'horas_autonomas' => 0,
        ]
    );
    $this->asignacionPlan = AsignacionPlan::firstOrCreate(
        ['id_plan' => $this->plan->id_plan, 'id_asignatura' => $this->asignatura->id_asignatura],
        ['tipo_ramo' => 1, 'agno_planificado' => 1, 'semestre_planificado' => 1]
    );

    $this->tipoCatedra = TipoComponente::firstOrCreate(['tipo' => 'Cátedra']);
    $this->tipoTaller = TipoComponente::firstOrCreate(['tipo' => 'Taller']);

    $this->adminUser = preactaUsuario('19777111-1', 'preacta_admin');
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

    $docenteUser = preactaUsuario('19777222-2', 'preacta_docente');
    $this->docente = Docente::firstOrCreate(
        ['id_usuario' => $docenteUser->id_usuario],
        ['grado' => 'Mg.', 'titulo' => 'Ing.', 'cargo' => 'Profesor']
    );

    $this->servicio = app(CalculoActaCursoService::class);
});

test('I1: ciclo completo multi-componente con Programa Sección IX, ocultas, formativas y transición NO_ENVIADO -> PREACTA_CALCULADA', function (): void {
    $curso = preactaCrearCurso($this, 'Curso I1');

    $catedra = Componente::where('id_curso', $curso->id_curso)->where('id_tipo_componente', $this->tipoCatedra->id_tipo_componente)->firstOrFail();
    $taller = Componente::create([
        'id_curso' => $curso->id_curso,
        'id_tipo_componente' => $this->tipoTaller->id_tipo_componente,
        'genera_acta' => false,
        'porcentaje_aprobacion' => 60,
        'aprobacion_obligatoria' => false,
        'porcentaje_asistencia_obligatoria' => 70,
    ]);

    Programa::create([
        'id_curso' => $curso->id_curso,
        'version_programa' => 1,
        'estado' => 'APROBADO',
        'es_actual' => true,
        'creado_por' => $this->adminUser->id_usuario,
        'data_syllabus' => [
            'secciones' => [
                'IX' => [
                    'contenido' => [
                        'tabla_componentes' => [
                            ['componente' => 'CATEDRA', 'porcentaje' => 60],
                            ['componente' => 'Taller', 'porcentaje' => 40],
                        ],
                    ],
                ],
            ],
        ],
    ]);

    $unidad = Unidad::create(['id_curso' => $curso->id_curso, 'num_unidad' => 1, 'nombre' => 'U1']);

    $sumCat = Actividad::create([
        'nombre' => 'Certamen 1',
        'visible' => true,
        'ponderacion' => 100,
        'tipo_actividad' => TipoActividad::SUMATIVA->value,
        'es_grupal' => false, 'tipo_entrega' => 'presencial',
        'id_componente' => $catedra->id_componente,
        'id_unidad' => $unidad->id_unidad,
    ]);
    $sumOculta = Actividad::create([
        'nombre' => 'Oculta',
        'visible' => false,
        'ponderacion' => 50,
        'tipo_actividad' => TipoActividad::SUMATIVA->value,
        'es_grupal' => false, 'tipo_entrega' => 'presencial',
        'id_componente' => $catedra->id_componente,
        'id_unidad' => $unidad->id_unidad,
    ]);
    $formativa = Actividad::create([
        'nombre' => 'Formativa',
        'visible' => true,
        'ponderacion' => 100,
        'tipo_actividad' => TipoActividad::FORMATIVA->value,
        'es_grupal' => false, 'tipo_entrega' => 'presencial',
        'id_componente' => $catedra->id_componente,
        'id_unidad' => $unidad->id_unidad,
    ]);
    $sumTal = Actividad::create([
        'nombre' => 'Taller 1',
        'visible' => true,
        'ponderacion' => 100,
        'tipo_actividad' => TipoActividad::SUMATIVA->value,
        'es_grupal' => false, 'tipo_entrega' => 'presencial',
        'id_componente' => $taller->id_componente,
        'id_unidad' => $unidad->id_unidad,
    ]);

    $est = preactaEstudiante('20111111-1', 'est_i1', $this->carrera->id_carrera);
    $inscripcion = InscripcionCurso::create([
        'id_curso' => $curso->id_curso,
        'id_estudiante' => $est->id_estudiante,
        'estado_inscripcion' => 'INSCRITO',
        'cod_inscripcion_uta' => 9001,
    ]);
    InscripcionComponente::firstOrCreate([
        'id_componente' => $catedra->id_componente,
        'id_estudiante' => $est->id_estudiante,
    ]);
    $icTal = InscripcionComponente::firstOrCreate([
        'id_componente' => $taller->id_componente,
        'id_estudiante' => $est->id_estudiante,
    ]);

    preactaAsignarNota($sumCat, $est, 5.0);
    preactaAsignarNota($sumOculta, $est, 1.0); // Ignorada
    preactaAsignarNota($formativa, $est, 1.0); // Ignorada
    preactaAsignarNota($sumTal, $est, 6.0);

    $clase1 = Clase::create(['id_componente' => $taller->id_componente, 'dia' => '2026-04-01', 'hora_inicio' => '08:00', 'hora_fin' => '09:30']);
    $clase2 = Clase::create(['id_componente' => $taller->id_componente, 'dia' => '2026-04-08', 'hora_inicio' => '08:00', 'hora_fin' => '09:30']);
    Asistencia::create(['id_clase' => $clase1->id_clase, 'id_inscripcion_componente' => $icTal->id_inscripcion_componente, 'esta_presente' => true]);
    Asistencia::create(['id_clase' => $clase2->id_clase, 'id_inscripcion_componente' => $icTal->id_inscripcion_componente, 'esta_presente' => true]);

    $res = $this->servicio->recalcularParaCurso($curso, $this->adminUser);

    $inscripcion->refresh();
    $curso->refresh();

    expect($res->estadoAnterior)->toBe(EstadoActa::NO_ENVIADO)
        ->and($res->estadoNuevo)->toBe(EstadoActa::PREACTA_CALCULADA)
        ->and($res->cambioEstadoActa)->toBeTrue()
        ->and($res->acta)->not->toBeNull()
        ->and($inscripcion->promedio_parcial)->toBe(5.4) // 0.6*5.0 + 0.4*6.0 = 5.4
        ->and($inscripcion->nota_presentacion)->toBe(5.4)
        ->and($inscripcion->porcentaje_asistencia)->toBe(100.0)
        ->and($inscripcion->promedio_final)->toBe(5.4)
        ->and($inscripcion->situacion_acta)->toBe(SituacionActa::EXIMIDO->value)
        ->and($inscripcion->detalle_calculo_acta['origen_pesos'])->toBe('SECCION_IX')
        ->and($curso->estadoActaEnum())->toBe(EstadoActa::PREACTA_CALCULADA);
});

test('I2: fallback equitativo cuando falta Programa', function (): void {
    $curso = preactaCrearCurso($this, 'Curso I2');
    $catedra = Componente::where('id_curso', $curso->id_curso)->firstOrFail();
    $taller = Componente::create([
        'id_curso' => $curso->id_curso,
        'id_tipo_componente' => $this->tipoTaller->id_tipo_componente,
        'genera_acta' => false,
        'porcentaje_aprobacion' => 60,
        'aprobacion_obligatoria' => false,
        'porcentaje_asistencia_obligatoria' => 0,
    ]);
    $u1 = Unidad::create(['id_curso' => $curso->id_curso, 'num_unidad' => 1, 'nombre' => 'U1']);
    $u2 = $u1;
    $a1 = Actividad::create(['nombre' => 'A1', 'visible' => true, 'ponderacion' => 100, 'tipo_actividad' => TipoActividad::SUMATIVA->value, 'es_grupal' => false, 'tipo_entrega' => 'presencial', 'id_componente' => $catedra->id_componente, 'id_unidad' => $u1->id_unidad]);
    $a2 = Actividad::create(['nombre' => 'A2', 'visible' => true, 'ponderacion' => 100, 'tipo_actividad' => TipoActividad::SUMATIVA->value, 'es_grupal' => false, 'tipo_entrega' => 'presencial', 'id_componente' => $taller->id_componente, 'id_unidad' => $u2->id_unidad]);

    $est = preactaEstudiante('20222222-2', 'est_i2', $this->carrera->id_carrera);
    $insc = InscripcionCurso::create(['id_curso' => $curso->id_curso, 'id_estudiante' => $est->id_estudiante, 'estado_inscripcion' => 'INSCRITO']);
    preactaAsignarNota($a1, $est, 4.0);
    preactaAsignarNota($a2, $est, 6.0);

    $this->servicio->recalcularParaCurso($curso);
    $insc->refresh();

    expect($insc->promedio_parcial)->toBe(5.0)
        ->and($insc->detalle_calculo_acta['origen_pesos'])->toBe('FALLBACK_EQUITATIVO')
        ->and($insc->detalle_calculo_acta['advertencias'])->toContain('SIN_PESOS_SYLLABUS_FALLBACK_EQUITATIVO');
});

test('I3: notas grupales con diferencia_decimas y clases sin fila en asistencia cuentan como ausente', function (): void {
    $curso = preactaCrearCurso($this, 'Curso I3');
    $catedra = Componente::where('id_curso', $curso->id_curso)->firstOrFail();
    $catedra->update(['porcentaje_asistencia_obligatoria' => 70]);
    $u1 = Unidad::create(['id_curso' => $curso->id_curso, 'num_unidad' => 1, 'nombre' => 'U1']);
    $act = Actividad::create(['nombre' => 'Grupal', 'visible' => true, 'ponderacion' => 100, 'tipo_actividad' => TipoActividad::SUMATIVA->value, 'es_grupal' => true, 'tipo_entrega' => 'presencial', 'id_componente' => $catedra->id_componente, 'id_unidad' => $u1->id_unidad]);

    $est = preactaEstudiante('20333333-3', 'est_i3', $this->carrera->id_carrera);
    $insc = InscripcionCurso::create(['id_curso' => $curso->id_curso, 'id_estudiante' => $est->id_estudiante, 'estado_inscripcion' => 'INSCRITO']);
    $ic = InscripcionComponente::where('id_componente', $catedra->id_componente)->where('id_estudiante', $est->id_estudiante)->firstOrFail();

    preactaAsignarNota($act, $est, null, 6.5, 0.8); // 6.5 + 0.8 -> acotado a 7.0

    $c1 = Clase::create(['id_componente' => $catedra->id_componente, 'dia' => '2026-04-01', 'hora_inicio' => '08:00', 'hora_fin' => '09:30']);
    Clase::create(['id_componente' => $catedra->id_componente, 'dia' => '2026-04-08', 'hora_inicio' => '08:00', 'hora_fin' => '09:30']);
    Asistencia::create(['id_clase' => $c1->id_clase, 'id_inscripcion_componente' => $ic->id_inscripcion_componente, 'esta_presente' => true]);

    $this->servicio->recalcularParaCurso($curso);
    $insc->refresh();

    expect($insc->promedio_parcial)->toBe(7.0)
        ->and($insc->porcentaje_asistencia)->toBe(50.0)
        ->and($insc->situacion_acta)->toBe(SituacionActa::REPROBADO_INASISTENCIA->value)
        ->and($insc->promedio_final)->toBe(3.9);
});

test('I4: anulación y rehabilitación no destructiva del examen con bitácora idempotente', function (): void {
    $curso = preactaCrearCurso($this, 'Curso I4');
    $catedra = Componente::where('id_curso', $curso->id_curso)->firstOrFail();
    $u1 = Unidad::create(['id_curso' => $curso->id_curso, 'num_unidad' => 1, 'nombre' => 'U1']);
    $sum1 = Actividad::create(['nombre' => 'C1', 'visible' => true, 'ponderacion' => 50, 'tipo_actividad' => TipoActividad::SUMATIVA->value, 'es_grupal' => false, 'tipo_entrega' => 'presencial', 'id_componente' => $catedra->id_componente, 'id_unidad' => $u1->id_unidad]);
    $sum2 = Actividad::create(['nombre' => 'C2', 'visible' => true, 'ponderacion' => 50, 'tipo_actividad' => TipoActividad::SUMATIVA->value, 'es_grupal' => false, 'tipo_entrega' => 'presencial', 'id_componente' => $catedra->id_componente, 'id_unidad' => $u1->id_unidad]);
    $examen = Actividad::where('id_componente', $catedra->id_componente)->where('tipo_actividad', TipoActividad::EXAMEN->value)->firstOrFail();

    $est = preactaEstudiante('20444444-4', 'est_i4', $this->carrera->id_carrera);
    $insc = InscripcionCurso::create(['id_curso' => $curso->id_curso, 'id_estudiante' => $est->id_estudiante, 'estado_inscripcion' => 'INSCRITO']);

    preactaAsignarNota($sum1, $est, 6.0);
    preactaAsignarNota($sum2, $est, 3.8);
    preactaAsignarNota($examen, $est, 5.0);

    $res1 = $this->servicio->recalcularParaCurso($curso, $this->adminUser);
    expect($res1->examenesAnulados)->toBe(0);

    // Docente sube sumativa2 a 5.0 -> queda EXIMIDO y anula examen
    IntegranteGrupo::where('id_estudiante', $est->id_estudiante)
        ->whereHas('actividadAsignadaGrupo', fn ($q) => $q->where('id_actividad', $sum2->id_actividad))
        ->update(['nota_individual' => 5.0]);

    $res2 = $this->servicio->recalcularParaCurso($curso, $this->adminUser);
    $insc->refresh();
    expect($res2->examenesAnulados)->toBe(1)
        ->and($insc->nota_examen)->toBe(5.0)
        ->and($insc->examen_anulado)->toBeTrue()
        ->and($insc->situacion_acta)->toBe(SituacionActa::EXIMIDO->value);

    // Segundo recálculo idempotente no duplica evento
    $res3 = $this->servicio->recalcularParaCurso($curso, $this->adminUser);
    expect($res3->examenesAnulados)->toBe(0)
        ->and(ActaEventoLog::where('id_curso', $curso->id_curso)->where('tipo_evento', 'EXAMEN_ANULADO')->count())->toBe(1);

    // Docente baja sumativa2 a 3.8 -> rehabilita examen
    IntegranteGrupo::where('id_estudiante', $est->id_estudiante)
        ->whereHas('actividadAsignadaGrupo', fn ($q) => $q->where('id_actividad', $sum2->id_actividad))
        ->update(['nota_individual' => 3.8]);

    $res4 = $this->servicio->recalcularParaCurso($curso, $this->adminUser);
    $insc->refresh();
    expect($res4->examenesRehabilitados)->toBe(1)
        ->and($insc->examen_anulado)->toBeFalse()
        ->and($insc->situacion_acta)->toBe(SituacionActa::APROBADO_EXAMEN->value)
        ->and(ActaEventoLog::where('id_curso', $curso->id_curso)->where('tipo_evento', 'EXAMEN_REHABILITADO')->count())->toBe(1);
});

test('I5 & I6: transición ENVIADO -> DESACTUALIZADO -> ENVIADO por SHA-256 y retiro invalida hash', function (): void {
    $curso = preactaCrearCurso($this, 'Curso I5');
    $catedra = Componente::where('id_curso', $curso->id_curso)->firstOrFail();
    $u1 = Unidad::create(['id_curso' => $curso->id_curso, 'num_unidad' => 1, 'nombre' => 'U1']);
    $sum = Actividad::create(['nombre' => 'C1', 'visible' => true, 'ponderacion' => 100, 'tipo_actividad' => TipoActividad::SUMATIVA->value, 'es_grupal' => false, 'tipo_entrega' => 'presencial', 'id_componente' => $catedra->id_componente, 'id_unidad' => $u1->id_unidad]);

    $est = preactaEstudiante('20555555-5', 'est_i5', $this->carrera->id_carrera);
    $insc = InscripcionCurso::create(['id_curso' => $curso->id_curso, 'id_estudiante' => $est->id_estudiante, 'estado_inscripcion' => 'INSCRITO']);
    preactaAsignarNota($sum, $est, 5.5);

    $res1 = $this->servicio->recalcularParaCurso($curso);

    // Simular acta enviada v1
    $res1->acta->update([
        'version_actual' => 1,
        'estado_acta' => EstadoActa::ENVIADO->value,
        'hash_ultimo_envio' => $res1->hashActual,
    ]);
    Curso::whereKey($curso->id_curso)->update(['estado_acta' => EstadoActa::ENVIADO->value]);

    // Modificar nota -> DESACTUALIZADO + 1 evento
    IntegranteGrupo::where('id_estudiante', $est->id_estudiante)->update(['nota_individual' => 4.5]);
    $res2 = $this->servicio->recalcularParaCurso($curso, $this->adminUser);
    expect($res2->estadoNuevo)->toBe(EstadoActa::DESACTUALIZADO)
        ->and(ActaEventoLog::where('id_curso', $curso->id_curso)->where('tipo_evento', 'ACTA_DESACTUALIZADA')->count())->toBe(1);

    // Segundo cambio no duplica evento
    IntegranteGrupo::where('id_estudiante', $est->id_estudiante)->update(['nota_individual' => 4.2]);
    $this->servicio->recalcularParaCurso($curso, $this->adminUser);
    expect(ActaEventoLog::where('id_curso', $curso->id_curso)->where('tipo_evento', 'ACTA_DESACTUALIZADA')->count())->toBe(1);

    // Revertir nota a 5.5 -> restaura ENVIADO
    IntegranteGrupo::where('id_estudiante', $est->id_estudiante)->update(['nota_individual' => 5.5]);
    $res3 = $this->servicio->recalcularParaCurso($curso, $this->adminUser);
    expect($res3->estadoNuevo)->toBe(EstadoActa::ENVIADO);

    // Retiro de estudiante invalida hash -> DESACTUALIZADO
    $insc->update(['estado_inscripcion' => 'RETIRADO']);
    $res4 = $this->servicio->recalcularParaCurso($curso, $this->adminUser);
    expect($res4->estadoNuevo)->toBe(EstadoActa::DESACTUALIZADO)
        ->and($res4->totalInscritos)->toBe(0);
});

test('I7: retorno temprano idempotente en curso cerrado sin modificar tablas ni lanzar excepción', function (): void {
    $curso = preactaCrearCurso($this, 'Curso I7');
    $curso->cerrarPorFirmaExterna($this->adminUser);

    $res = $this->servicio->recalcularParaCurso($curso, $this->adminUser);

    expect($res->omitidoPorCursoCerrado)->toBeTrue()
        ->and($res->cambioEstadoActa)->toBeFalse()
        ->and($res->advertencias)->toContain('CURSO_CERRADO_RECALCULO_OMITIDO');
});

test('I8: saveQuietly evita crear grupos en actividades invisibles y mantiene queries acotadas', function (): void {
    $curso = preactaCrearCurso($this, 'Curso I8');
    $catedra = Componente::where('id_curso', $curso->id_curso)->firstOrFail();
    $examen = Actividad::where('id_componente', $catedra->id_componente)->where('tipo_actividad', TipoActividad::EXAMEN->value)->firstOrFail();

    for ($i = 1; $i <= 3; $i++) {
        $est = preactaEstudiante("2088800{$i}-{$i}", "est_i8_{$i}", $this->carrera->id_carrera);
        InscripcionCurso::create(['id_curso' => $curso->id_curso, 'id_estudiante' => $est->id_estudiante, 'estado_inscripcion' => 'INSCRITO']);
    }

    DB::enableQueryLog();
    DB::flushQueryLog();
    $this->servicio->recalcularParaCurso($curso);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect(ActividadAsignadaGrupo::where('id_actividad', $examen->id_actividad)->count())->toBe(0)
        ->and(count($queries))->toBeLessThan(25);
});

test('I9: fallback a componente principal CTL cuando ningún componente tiene genera_acta = true', function (): void {
    $curso = preactaCrearCurso($this, 'Curso I9');
    Componente::where('id_curso', $curso->id_curso)->update(['genera_acta' => false]);

    $res = $this->servicio->recalcularParaCurso($curso);

    expect($res->acta)->not->toBeNull()
        ->and($res->advertencias)->toContain('COMPONENTE_GENERA_ACTA_NO_MARCADO_FALLBACK_CTL');
});
