<?php

use App\Enums\Curso\EstadoActa;
use App\Enums\Curso\EstadoCurso;
use App\Enums\Curso\OrigenHistorialNota;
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
use App\Models\Agenda\HistorialNota;
use App\Models\Agenda\IntegranteGrupo;
use App\Models\Agenda\Rubrica;
use App\Models\Curso\ActaEventoLog;
use App\Models\Curso\Curso;
use App\Models\Curso\DocenteComponente;
use App\Models\Curso\InscripcionCurso;
use App\Models\Curso\TipoComponente;
use App\Models\Curso\Unidad;
use App\Models\Usuario\Docente;
use App\Models\Usuario\Estudiante;
use App\Models\Usuario\Permiso;
use App\Models\Usuario\Usuario;
use App\Models\Usuario\UsuarioPermisoEspecial;
use App\Services\Authorization\GlobalContextService;
use App\Services\Authorization\PermissionCache;
use App\Services\Curso\ExamenActividadService;
use App\Services\CursoService;
use App\Services\IntranetService;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\DB;

uses(DatabaseTransactions::class);

function audUsuario(string $rut, string $username): Usuario
{
    $usuario = Usuario::firstOrCreate(
        ['rut' => $rut],
        [
            'username'    => $username,
            'passhash'    => bcrypt('password'),
            'nombre1'     => 'Audit',
            'apellido1'   => $username,
            'esta_activo' => true,
        ]
    );
    $usuario->forceFill(['fecha_cambio_passhash' => now()])->save();

    return $usuario;
}

function audCrearCurso($test): Curso
{
    return app(CursoService::class)->create([
        'id_asignatura'                => $test->asignatura->id_asignatura,
        'id_plan'                      => $test->plan->id_plan,
        'agno_real'                    => 2026,
        'semestre_real'                => 1,
        'fecha_inicio'                 => '2026-03-02',
        'id_docente_sugerido'          => $test->docenteTitular1->id_docente,
        'id_tipo_componente_principal' => $test->tipoCatedra->id_tipo_componente,
        'tipos_componente_ids'         => [$test->tipoTaller->id_tipo_componente],
    ]);
}

beforeEach(function () {
    $intranetMock = Mockery::mock(IntranetService::class);
    $intranetMock->shouldReceive('resolverComponentesDesdeParametros')->andReturn(collect());
    app()->instance(IntranetService::class, $intranetMock);

    $facultad = Facultad::firstOrCreate(['nombre' => 'AUD Test Facultad'], ['id_contexto' => 1]);
    $departamento = Departamento::firstOrCreate(
        ['nombre' => 'AUD Test Departamento'],
        ['id_facultad' => $facultad->id_facultad, 'id_contexto' => 1]
    );
    $this->carrera = Carrera::firstOrCreate(
        ['nombre' => 'AUD Test Carrera'],
        ['id_departamento' => $departamento->id_departamento, 'id_contexto' => 1]
    );
    $this->plan = Plan::firstOrCreate(
        ['id_carrera' => $this->carrera->id_carrera, 'agno_plan' => 2026, 'version_plan' => 1],
        ['id_contexto' => 1]
    );
    $this->asignatura = Asignatura::firstOrCreate(
        ['cod_asignatura' => 'AUD-201'],
        [
            'nombre'            => 'Asignatura Auditoria Test',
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

    // SuperAdmin (actúa en representación del titular, vía wildcard '*')
    $this->adminUser = audUsuario('19111001-1', 'aud_superadmin');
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
    Docente::firstOrCreate(
        ['id_usuario' => $this->adminUser->id_usuario],
        ['grado' => 'Doctor', 'titulo' => 'Admin', 'cargo' => 'Admin']
    );

    // Docente titular principal
    $this->docenteUser1 = audUsuario('18111002-2', 'aud_titular_1');
    $this->docenteTitular1 = Docente::firstOrCreate(
        ['id_usuario' => $this->docenteUser1->id_usuario],
        ['grado' => 'Magister', 'titulo' => 'Profesor', 'cargo' => 'Titular']
    );

    // Segundo docente titular (curso colegiado / titular de componente)
    $this->docenteUser2 = audUsuario('18111003-3', 'aud_titular_2');
    $this->docenteTitular2 = Docente::firstOrCreate(
        ['id_usuario' => $this->docenteUser2->id_usuario],
        ['grado' => 'Magister', 'titulo' => 'Profesora', 'cargo' => 'Titular']
    );

    // Docente colaborador (no titular)
    $this->colabUser = audUsuario('18111004-4', 'aud_colaborador');
    $this->docenteColab = Docente::firstOrCreate(
        ['id_usuario' => $this->colabUser->id_usuario],
        ['grado' => 'Licenciado', 'titulo' => 'Docente', 'cargo' => 'Colaborador']
    );

    // 4 estudiantes
    $this->estudiantes = collect([1, 2, 3, 4])->map(function (int $i) {
        $u = audUsuario("2111100{$i}-{$i}", "aud_est_{$i}");

        return Estudiante::firstOrCreate(
            ['id_usuario' => $u->id_usuario],
            ['id_carrera' => $this->carrera->id_carrera, 'agno_ingreso' => 2025]
        );
    })->all();
});

it('resuelve múltiples titulares firmantes y detecta representación administrativa en Curso', function () {
    $curso = audCrearCurso($this);
    $compTaller = $curso->componentes()->where('genera_acta', false)->firstOrFail();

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

    $esperados = collect([
        (int) $this->docenteUser1->id_usuario,
        (int) $this->docenteUser2->id_usuario,
    ])->sort()->values()->all();

    expect($curso->titularesFirmantesIds())->toBe($esperados)
        ->and($curso->esEjecutadoPorAdmin($this->docenteUser1))->toBeFalse()
        ->and($curso->esEjecutadoPorAdmin($this->docenteUser2))->toBeFalse()
        ->and($curso->esEjecutadoPorAdmin($this->colabUser))->toBeFalse()
        ->and($curso->esEjecutadoPorAdmin($this->adminUser))->toBeTrue()
        ->and($curso->estadoInternoEnum())->toBe(EstadoCurso::ABIERTO)
        ->and($curso->estadoActaEnum())->toBe(EstadoActa::NO_ENVIADO)
        ->and($curso->estaCerrado())->toBeFalse();
});

it('audita evaluaciones de sumativa y examen en historial_nota y limpia nota_cierre_automatica al editar', function () {
    $curso = audCrearCurso($this);
    $compPrincipal = $curso->componentes()->where('genera_acta', true)->firstOrFail();
    $unidad = Unidad::create([
        'id_curso' => $curso->id_curso,
        'num_unidad' => 1,
        'nombre' => 'Unidad 1',
    ]);

    $est1 = $this->estudiantes[0];
    InscripcionCurso::create([
        'id_curso'           => $curso->id_curso,
        'id_estudiante'      => $est1->id_estudiante,
        'cod_inscripcion_uta' => 'AUD-INS-1',
        'num_intento'        => 1,
        'fecha_inscripcion'  => now()->toDateString(),
        'estado_inscripcion' => 'INSCRITO',
    ]);

    // 1. Sumativa visible con rúbrica
    $sumativa = Actividad::create([
        'nombre'        => 'Certamen 1',
        'visible'       => true,
        'ponderacion'   => 100,
        'exigencia'     => 60,
        'tipo_actividad' => TipoActividad::SUMATIVA->value,
        'tipo_entrega'  => 'presencial',
        'es_grupal'     => false,
        'id_componente' => $compPrincipal->id_componente,
        'id_unidad'     => $unidad->id_unidad,
    ]);
    app(\App\Services\Agenda\GrupoIndividualService::class)->asegurarGruposDelCurso($curso, $sumativa);

    $rubrica = Rubrica::create([
        'id_actividad'   => $sumativa->id_actividad,
        'rubrica'        => ['criterios' => []],
        'estado_rubrica' => 'POSTULADA',
    ]);

    $integranteSum = IntegranteGrupo::where('id_estudiante', $est1->id_estudiante)
        ->whereHas('actividadAsignadaGrupo', fn ($q) => $q->where('id_actividad', $sumativa->id_actividad))
        ->firstOrFail();

    // SuperAdmin evalúa con 4.5 (en representación del titular)
    $this->actingAs($this->adminUser)
        ->post(route('docente.cursos.actividades.grupos.evaluacion', [
            'curso'     => $curso->id_curso,
            'actividad' => $sumativa->id_actividad,
            'grupo'     => $integranteSum->id_actividad_asignada_grupo,
        ]), [
            'id_rubrica'       => $rubrica->id_rubrica,
            'puntaje_obtenido' => 10,
            'resultado'        => ['criterio_1' => 10],
            'nota'             => 4.5,
            'mensaje'          => 'Primera evaluación',
        ])
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    // Re-evaluación con misma nota 4.5 -> no debe duplicar historial_nota
    $this->actingAs($this->adminUser)
        ->post(route('docente.cursos.actividades.grupos.evaluacion', [
            'curso'     => $curso->id_curso,
            'actividad' => $sumativa->id_actividad,
            'grupo'     => $integranteSum->id_actividad_asignada_grupo,
        ]), [
            'id_rubrica'       => $rubrica->id_rubrica,
            'puntaje_obtenido' => 10,
            'resultado'        => ['criterio_1' => 10],
            'nota'             => 4.5,
            'mensaje'          => 'Sin cambio de nota',
        ])
        ->assertRedirect();

    // Cambio efectivo 4.5 -> 5.3
    $this->actingAs($this->adminUser)
        ->post(route('docente.cursos.actividades.grupos.evaluacion', [
            'curso'     => $curso->id_curso,
            'actividad' => $sumativa->id_actividad,
            'grupo'     => $integranteSum->id_actividad_asignada_grupo,
        ]), [
            'id_rubrica'       => $rubrica->id_rubrica,
            'puntaje_obtenido' => 12,
            'resultado'        => ['criterio_1' => 12],
            'nota'             => 5.3,
            'mensaje'          => 'Recorrección',
        ])
        ->assertRedirect();

    $historialSum = HistorialNota::where('id_curso', $curso->id_curso)
        ->where('id_actividad', $sumativa->id_actividad)
        ->orderBy('id_historial_nota')
        ->get();

    expect($historialSum)->toHaveCount(2)
        ->and($historialSum[0]->nota_anterior)->toBeNull()
        ->and($historialSum[0]->nota_nueva)->toBe(4.5)
        ->and($historialSum[0]->origen)->toBe(OrigenHistorialNota::EVALUACION_DOCENTE->value)
        ->and($historialSum[0]->tipo_actividad)->toBe(TipoActividad::SUMATIVA->value)
        ->and($historialSum[0]->id_usuario_actor)->toBe($this->adminUser->id_usuario)
        ->and($historialSum[0]->ejecutado_por_admin)->toBeTrue()
        ->and($historialSum[0]->titulares_firmantes_ids)->toBe([(int) $this->docenteUser1->id_usuario])
        ->and($historialSum[1]->nota_anterior)->toBe(4.5)
        ->and($historialSum[1]->nota_nueva)->toBe(5.3);

    // 2. Ajuste de décimas (+0.3 -> 5.6) vía updateIntegrante
    $this->actingAs($this->adminUser)
        ->put(route('docente.cursos.actividades.integrantes.update', [
            'curso'     => $curso->id_curso,
            'actividad' => $sumativa->id_actividad,
            'grupo'     => $integranteSum->id_actividad_asignada_grupo,
            'asignado'  => $integranteSum->id_asignado_actividad,
        ]), [
            'diferencia_decimas' => 0.3,
        ])
        ->assertRedirect();

    $registroDecimas = HistorialNota::where('id_actividad', $sumativa->id_actividad)
        ->where('origen', OrigenHistorialNota::AJUSTE_DECIMAS->value)
        ->first();

    expect($registroDecimas)->not->toBeNull()
        ->and($registroDecimas->nota_anterior)->toBe(5.3)
        ->and($registroDecimas->nota_nueva)->toBe(5.6)
        ->and($registroDecimas->decimas_nuevas)->toBe(0.3);

    // 3. Recálculo individual tras cambiar nota de grupo
    ActividadAsignadaGrupo::where('id_actividad_asignada_grupo', $integranteSum->id_actividad_asignada_grupo)
        ->update(['nota' => 6.0]);

    $this->actingAs($this->adminUser)
        ->post(route('docente.cursos.actividades.grupos.recalcular', [
            'curso'     => $curso->id_curso,
            'actividad' => $sumativa->id_actividad,
            'grupo'     => $integranteSum->id_actividad_asignada_grupo,
        ]))
        ->assertRedirect();

    $registroRecalculo = HistorialNota::where('id_actividad', $sumativa->id_actividad)
        ->where('origen', OrigenHistorialNota::RECALCULO_INDIVIDUAL->value)
        ->first();

    expect($registroRecalculo)->not->toBeNull()
        ->and($registroRecalculo->nota_anterior)->toBe(5.6)
        ->and($registroRecalculo->nota_nueva)->toBe(6.3);
});

it('rellena notas faltantes con 1.0 en sumativas visibles y examen de A_EXAMEN de forma idempotente y auditable', function () {
    Queue::fake();

    $curso = audCrearCurso($this);
    $compPrincipal = $curso->componentes()->where('genera_acta', true)->firstOrFail();
    $unidad = Unidad::create([
        'id_curso'   => $curso->id_curso,
        'num_unidad' => 1,
        'nombre'     => 'Unidad 1',
    ]);

    [$est1, $est2, $est3, $est4] = $this->estudiantes;

    // Inscribir 4 estudiantes con distintas situaciones de acta
    $situaciones = [
        [$est1, SituacionActa::EXIMIDO->value, 'AUD-R-1'],
        [$est2, SituacionActa::A_EXAMEN->value, 'AUD-R-2'],
        [$est3, SituacionActa::A_EXAMEN->value, 'AUD-R-3'],
        [$est4, SituacionActa::REPROBADO_NOTA->value, 'AUD-R-4'],
    ];
    foreach ($situaciones as [$est, $situacion, $cod]) {
        InscripcionCurso::create([
            'id_curso'           => $curso->id_curso,
            'id_estudiante'      => $est->id_estudiante,
            'cod_inscripcion_uta' => $cod,
            'num_intento'        => 1,
            'fecha_inscripcion'  => now()->toDateString(),
            'estado_inscripcion' => 'INSCRITO',
            'situacion_acta'     => $situacion,
        ]);
    }

    // A) Sumativa visible individual: est1 tiene 5.8, est2 y est3 tienen 5.5, est4 sin nota
    $sumVisible = Actividad::create([
        'nombre'        => 'Prueba 1',
        'visible'       => true,
        'ponderacion'   => 60,
        'exigencia'     => 60,
        'tipo_actividad' => TipoActividad::SUMATIVA->value,
        'tipo_entrega'  => 'presencial',
        'es_grupal'     => false,
        'id_componente' => $compPrincipal->id_componente,
        'id_unidad'     => $unidad->id_unidad,
    ]);
    app(\App\Services\Agenda\GrupoIndividualService::class)->asegurarGruposDelCurso($curso, $sumVisible);

    foreach ([[$est1, 5.8], [$est2, 5.5], [$est3, 5.5]] as [$estNota, $valorNota]) {
        $intSum = IntegranteGrupo::where('id_estudiante', $estNota->id_estudiante)
            ->whereHas('actividadAsignadaGrupo', fn ($q) => $q->where('id_actividad', $sumVisible->id_actividad))
            ->firstOrFail();
        $intSum->update(['nota_individual' => $valorNota]);
        $intSum->actividadAsignadaGrupo->update(['nota' => $valorNota]);
    }
    $intEst1Sum = IntegranteGrupo::where('id_estudiante', $est1->id_estudiante)
        ->whereHas('actividadAsignadaGrupo', fn ($q) => $q->where('id_actividad', $sumVisible->id_actividad))
        ->firstOrFail();

    // B) Sumativa oculta (NO debe rellenarse)
    $sumOculta = Actividad::create([
        'nombre'        => 'Prueba Borrador Oculta',
        'visible'       => false,
        'ponderacion'   => 20,
        'exigencia'     => 60,
        'tipo_actividad' => TipoActividad::SUMATIVA->value,
        'tipo_entrega'  => 'presencial',
        'es_grupal'     => false,
        'id_componente' => $compPrincipal->id_componente,
        'id_unidad'     => $unidad->id_unidad,
    ]);

    // C) Formativa visible (NO debe rellenarse)
    $formativa = Actividad::create([
        'nombre'        => 'Guía Formativa',
        'visible'       => true,
        'ponderacion'   => 0,
        'exigencia'     => 60,
        'tipo_actividad' => TipoActividad::FORMATIVA->value,
        'tipo_entrega'  => 'presencial',
        'es_grupal'     => false,
        'id_componente' => $compPrincipal->id_componente,
        'id_unidad'     => $unidad->id_unidad,
    ]);
    app(\App\Services\Agenda\GrupoIndividualService::class)->asegurarGruposDelCurso($curso, $formativa);

    // D) Sumativa grupal visible: est1 ya tiene 5.8 (EXIMIDO), est2 y est3 en grupoD sin nota (pasan a A_EXAMEN), est4 sin grupo (Opción A -> REPROBADO_NOTA)
    $sumGrupal = Actividad::create([
        'nombre'        => 'Proyecto Grupal',
        'visible'       => true,
        'ponderacion'   => 40,
        'exigencia'     => 60,
        'tipo_actividad' => TipoActividad::SUMATIVA->value,
        'tipo_entrega'  => 'presencial',
        'es_grupal'     => true,
        'max_integrantes' => 2,
        'id_componente' => $compPrincipal->id_componente,
        'id_unidad'     => $unidad->id_unidad,
    ]);
    $grupoEst1 = ActividadAsignadaGrupo::create([
        'id_actividad'              => $sumGrupal->id_actividad,
        'estado_actividad_asignada' => 'PLANIFICADA',
        'nota'                      => 5.8,
    ]);
    IntegranteGrupo::create([
        'id_actividad_asignada_grupo' => $grupoEst1->id_actividad_asignada_grupo,
        'id_estudiante'               => $est1->id_estudiante,
        'nota_individual'             => 5.8,
    ]);
    $grupoD = ActividadAsignadaGrupo::create([
        'id_actividad'              => $sumGrupal->id_actividad,
        'estado_actividad_asignada' => 'PLANIFICADA',
    ]);
    IntegranteGrupo::create(['id_actividad_asignada_grupo' => $grupoD->id_actividad_asignada_grupo, 'id_estudiante' => $est2->id_estudiante]);
    IntegranteGrupo::create(['id_actividad_asignada_grupo' => $grupoD->id_actividad_asignada_grupo, 'id_estudiante' => $est3->id_estudiante]);

    // E) EXAMEN del curso: est3 (A_EXAMEN) ya tiene nota 4.7; est2 (A_EXAMEN) sin nota
    $examen = app(ExamenActividadService::class)->obtenerExamenDeCurso($curso);
    expect($examen)->not->toBeNull();
    $grupoExEst3 = app(\App\Services\Agenda\GrupoIndividualService::class)->asegurarGrupo($examen, $est3->id_estudiante);
    $grupoExEst3->update(['nota' => 4.7]);
    IntegranteGrupo::where('id_actividad_asignada_grupo', $grupoExEst3->id_actividad_asignada_grupo)
        ->where('id_estudiante', $est3->id_estudiante)
        ->update(['nota_individual' => 4.7]);

    // Ejecutar acción explícita de relleno con 1.0 como SuperAdmin
    $res = $curso->rellenarNotasFaltantesConMinima($this->adminUser, 'Relleno previo a cierre');

    // Esperado (con recálculo intermedio + Opción A para sumativas grupales sin grupo asignado):
    // - sumVisible: est4 = 1
    // - sumGrupal: est2, est3 (en grupoD) + est4 (grupo individual de respaldo) = 3
    // => sumativas_rellenadas = 4
    // - EXAMEN: solo est2 (A_EXAMEN sin nota) = 1 (est1 EXIMIDO, est3 ya 4.7, est4 REPROBADO_NOTA)
    expect($res['sumativas_rellenadas'])->toBe(4)
        ->and($res['examenes_rellenados'])->toBe(1)
        ->and($res['total_rellenadas'])->toBe(5)
        ->and($res['ejecutado_por_admin'])->toBeTrue()
        ->and($res['titulares_firmantes_ids'])->toBe([(int) $this->docenteUser1->id_usuario]);

    // Verificar que est1 mantuvo su 5.8 intacto en sumVisible
    $intEst1Sum->refresh();
    expect((float) $intEst1Sum->nota_individual)->toBe(5.8)
        ->and($intEst1Sum->nota_cierre_automatica)->toBeFalse();

    // Verificar que sumOculta y formativa NO recibieron notas
    expect(HistorialNota::where('id_actividad', $sumOculta->id_actividad)->count())->toBe(0)
        ->and(HistorialNota::where('id_actividad', $formativa->id_actividad)->count())->toBe(0);

    // Verificar que ambos integrantes de sumGrupal recibieron 1.0 con flag automático
    $intsGrupal = IntegranteGrupo::where('id_actividad_asignada_grupo', $grupoD->id_actividad_asignada_grupo)->get();
    expect($intsGrupal)->toHaveCount(2);
    foreach ($intsGrupal as $ig) {
        expect((float) $ig->nota_individual)->toBe(1.0)
            ->and($ig->nota_cierre_automatica)->toBeTrue();
    }

    // Opción A: est4 recibió grupo individual de respaldo en sumGrupal con 1.0 y traza
    foreach ([$est4] as $estSinGrupo) {
        $intRespaldo = IntegranteGrupo::where('id_estudiante', $estSinGrupo->id_estudiante)
            ->whereHas('actividadAsignadaGrupo', fn ($q) => $q->where('id_actividad', $sumGrupal->id_actividad))
            ->with('actividadAsignadaGrupo')
            ->first();

        expect($intRespaldo)->not->toBeNull()
            ->and((int) $intRespaldo->id_actividad_asignada_grupo)->not->toBe((int) $grupoD->id_actividad_asignada_grupo)
            ->and((float) $intRespaldo->nota_individual)->toBe(1.0)
            ->and((float) $intRespaldo->actividadAsignadaGrupo->nota)->toBe(1.0)
            ->and($intRespaldo->nota_cierre_automatica)->toBeTrue();
    }

    // Verificar EXAMEN: est2 tiene 1.0 automático, est3 conserva 4.7, est1 y est4 sin registro
    $intExEst2 = IntegranteGrupo::where('id_estudiante', $est2->id_estudiante)
        ->whereHas('actividadAsignadaGrupo', fn ($q) => $q->where('id_actividad', $examen->id_actividad))
        ->first();
    $intExEst3 = IntegranteGrupo::where('id_estudiante', $est3->id_estudiante)
        ->whereHas('actividadAsignadaGrupo', fn ($q) => $q->where('id_actividad', $examen->id_actividad))
        ->first();
    $intExEst1 = IntegranteGrupo::where('id_estudiante', $est1->id_estudiante)
        ->whereHas('actividadAsignadaGrupo', fn ($q) => $q->where('id_actividad', $examen->id_actividad))
        ->first();
    $intExEst4 = IntegranteGrupo::where('id_estudiante', $est4->id_estudiante)
        ->whereHas('actividadAsignadaGrupo', fn ($q) => $q->where('id_actividad', $examen->id_actividad))
        ->first();

    expect($intExEst2)->not->toBeNull()
        ->and((float) $intExEst2->nota_individual)->toBe(1.0)
        ->and($intExEst2->nota_cierre_automatica)->toBeTrue()
        ->and((float) $intExEst3->nota_individual)->toBe(4.7)
        ->and($intExEst3->nota_cierre_automatica)->toBeFalse()
        ->and($intExEst1)->toBeNull()
        ->and($intExEst4)->toBeNull();

    // Auditoría: 5 filas en historial_nota (origen RELLENO_MINIMA) + 1 evento hito en acta_evento_log
    $historial = HistorialNota::where('id_curso', $curso->id_curso)
        ->where('origen', OrigenHistorialNota::RELLENO_MINIMA->value)
        ->get();
    expect($historial)->toHaveCount(5);
    expect($historial->every(fn ($h) => $h->nota_anterior === null && $h->nota_nueva === 1.0 && $h->ejecutado_por_admin === true))->toBeTrue();

    $eventos = ActaEventoLog::where('id_curso', $curso->id_curso)
        ->where('tipo_evento', 'RELLENO_NOTAS_MINIMAS')
        ->get();
    expect($eventos)->toHaveCount(1)
        ->and($eventos[0]->ejecutado_por_admin)->toBeTrue()
        ->and($eventos[0]->payload['sumativas_rellenadas'])->toBe(4)
        ->and($eventos[0]->payload['examenes_rellenados'])->toBe(1);

    // Idempotencia: segunda ejecución no agrega nada ni duplica eventos
    $res2 = $curso->rellenarNotasFaltantesConMinima($this->adminUser);
    expect($res2['total_rellenadas'])->toBe(0)
        ->and(HistorialNota::where('id_curso', $curso->id_curso)->count())->toBe(5)
        ->and(ActaEventoLog::where('id_curso', $curso->id_curso)->count())->toBe(1);

    // Reemplazo posterior del 1.0 automático en EXAMEN con nota real (5.2) vía storeEvaluacion
    $this->actingAs($this->adminUser)
        ->post(route('docente.cursos.actividades.grupos.evaluacion', [
            'curso'     => $curso->id_curso,
            'actividad' => $examen->id_actividad,
            'grupo'     => $intExEst2->id_actividad_asignada_grupo,
        ]), [
            'nota'    => 5.2,
            'mensaje' => 'Rindió examen recuperativo',
        ])
        ->assertRedirect();

    $intExEst2->refresh();
    expect((float) $intExEst2->nota_individual)->toBe(5.2)
        ->and($intExEst2->nota_cierre_automatica)->toBeFalse();

    $historialEst2Examen = HistorialNota::where('id_actividad', $examen->id_actividad)
        ->where('id_estudiante', $est2->id_estudiante)
        ->orderBy('id_historial_nota')
        ->get();

    expect($historialEst2Examen)->toHaveCount(2)
        ->and($historialEst2Examen[0]->origen)->toBe(OrigenHistorialNota::RELLENO_MINIMA->value)
        ->and($historialEst2Examen[0]->nota_anterior)->toBeNull()
        ->and($historialEst2Examen[0]->nota_nueva)->toBe(1.0)
        ->and($historialEst2Examen[1]->origen)->toBe(OrigenHistorialNota::EVALUACION_DOCENTE->value)
        ->and($historialEst2Examen[1]->nota_anterior)->toBe(1.0)
        ->and($historialEst2Examen[1]->nota_nueva)->toBe(5.2);
});

it('recalcula entre sumativas y EXAMEN para rellenar en una sola pasada a alumnos INCOMPLETO que pasan a A_EXAMEN', function () {
    Queue::fake();

    $curso = audCrearCurso($this);
    $compPrincipal = $curso->componentes()->where('genera_acta', true)->firstOrFail();
    $unidad = Unidad::create([
        'id_curso'   => $curso->id_curso,
        'num_unidad' => 1,
        'nombre'     => 'Unidad Recalculo',
    ]);

    $est = $this->estudiantes[0];
    $inscripcion = InscripcionCurso::create([
        'id_curso'            => $curso->id_curso,
        'id_estudiante'       => $est->id_estudiante,
        'cod_inscripcion_uta' => 'AUD-INTERMEDIO-1',
        'num_intento'         => 1,
        'fecha_inscripcion'   => now()->toDateString(),
        'estado_inscripcion'  => 'INSCRITO',
        'situacion_acta'      => SituacionActa::INCOMPLETO->value,
    ]);

    $s1 = Actividad::create([
        'nombre'         => 'Sumativa 1',
        'visible'        => true,
        'ponderacion'    => 70,
        'exigencia'      => 60,
        'tipo_actividad' => TipoActividad::SUMATIVA->value,
        'tipo_entrega'   => 'presencial',
        'es_grupal'      => false,
        'id_componente'  => $compPrincipal->id_componente,
        'id_unidad'      => $unidad->id_unidad,
    ]);
    $s2 = Actividad::create([
        'nombre'         => 'Sumativa 2',
        'visible'        => true,
        'ponderacion'    => 30,
        'exigencia'      => 60,
        'tipo_actividad' => TipoActividad::SUMATIVA->value,
        'tipo_entrega'   => 'presencial',
        'es_grupal'      => false,
        'id_componente'  => $compPrincipal->id_componente,
        'id_unidad'      => $unidad->id_unidad,
    ]);

    app(\App\Services\Agenda\GrupoIndividualService::class)->asegurarGruposDelCurso($curso, $s1);
    app(\App\Services\Agenda\GrupoIndividualService::class)->asegurarGruposDelCurso($curso, $s2);

    $intS1 = IntegranteGrupo::where('id_estudiante', $est->id_estudiante)
        ->whereHas('actividadAsignadaGrupo', fn ($q) => $q->where('id_actividad', $s1->id_actividad))
        ->firstOrFail();
    $intS1->update(['nota_individual' => 5.5]);
    $intS1->actividadAsignadaGrupo->update(['nota' => 5.5]);

    $examen = app(ExamenActividadService::class)->obtenerExamenDeCurso($curso);
    expect($examen)->not->toBeNull();

    // Sin recalcular manualmente antes: está INCOMPLETO; al rellenar s2 (1.0), PP = 5.5*0.7 + 1.0*0.3 = 4.2 -> NP = 3.9 (rojo) -> A_EXAMEN -> rellena EXAMEN con 1.0 en la misma corrida
    $res = $curso->rellenarNotasFaltantesConMinima($this->docenteUser1, 'Cierre directo sin recálculo previo');

    $inscripcion->refresh();
    $intEx = IntegranteGrupo::where('id_estudiante', $est->id_estudiante)
        ->whereHas('actividadAsignadaGrupo', fn ($q) => $q->where('id_actividad', $examen->id_actividad))
        ->first();

    expect($res['sumativas_rellenadas'])->toBe(1)
        ->and($res['examenes_rellenados'])->toBe(1)
        ->and($res['total_rellenadas'])->toBe(2)
        ->and($inscripcion->situacion_acta)->toBe(SituacionActa::A_EXAMEN->value)
        ->and($intEx)->not->toBeNull()
        ->and((float) $intEx->nota_individual)->toBe(1.0);
});
