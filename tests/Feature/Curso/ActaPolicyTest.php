<?php

use App\Enums\Curso\EstadoActa;
use App\Models\Administrativo\AsignacionPlan;
use App\Models\Administrativo\Asignatura;
use App\Models\Administrativo\Carrera;
use App\Models\Administrativo\Departamento;
use App\Models\Administrativo\Facultad;
use App\Models\Administrativo\Plan;
use App\Models\Curso\Acta;
use App\Models\Curso\Curso;
use App\Models\Curso\TipoComponente;
use App\Models\Usuario\Docente;
use App\Models\Usuario\Permiso;
use App\Models\Usuario\Rol;
use App\Models\Usuario\Usuario;
use App\Models\Usuario\UsuarioPermisoEspecial;
use App\Models\Usuario\UsuarioRolAsignacion;
use App\Services\Authorization\GlobalContextService;
use App\Services\Authorization\PermissionCache;
use App\Services\CursoService;
use App\Services\IntranetService;
use App\Support\Permissions;
use Illuminate\Foundation\Testing\DatabaseTransactions;

uses(DatabaseTransactions::class);

function actaPolUsuario(string $rut, string $username): Usuario
{
    $usuario = Usuario::firstOrCreate(
        ['rut' => $rut],
        [
            'username'    => $username,
            'passhash'    => bcrypt('password'),
            'nombre1'     => 'ActaPol',
            'apellido1'   => $username,
            'esta_activo' => true,
        ]
    );
    $usuario->forceFill(['fecha_cambio_passhash' => now()])->save();

    return $usuario;
}

function actaPolDarPermiso(Usuario $user, Permissions $permiso, int $idContexto): void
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

beforeEach(function () {
    $intranetMock = Mockery::mock(IntranetService::class);
    $intranetMock->shouldReceive('resolverComponentesDesdeParametros')->andReturn(collect());
    app()->instance(IntranetService::class, $intranetMock);

    $globalCtx = app(GlobalContextService::class)->getContextId();

    $facultad = Facultad::firstOrCreate(['nombre' => 'ACTPOL Test Facultad'], ['id_contexto' => $globalCtx]);
    $departamento = Departamento::firstOrCreate(
        ['nombre' => 'ACTPOL Test Departamento'],
        ['id_facultad' => $facultad->id_facultad, 'id_contexto' => $globalCtx]
    );
    $carrera = Carrera::firstOrCreate(
        ['nombre' => 'ACTPOL Test Carrera'],
        ['id_departamento' => $departamento->id_departamento, 'id_contexto' => $globalCtx]
    );
    $this->plan = Plan::firstOrCreate(
        ['id_carrera' => $carrera->id_carrera, 'agno_plan' => 2026, 'version_plan' => 1],
        ['id_contexto' => $globalCtx]
    );
    $this->asignatura = Asignatura::firstOrCreate(
        ['cod_asignatura' => 'ACP-501'],
        [
            'nombre'            => 'Asignatura ActaPolicy Test',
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
        ['tipo_ramo' => 1, 'agno_planificado' => 1, 'semestre_planificado' => 1]
    );
    $this->tipoCatedra = TipoComponente::firstOrCreate(['tipo' => 'Cátedra']);

    $this->superAdmin = actaPolUsuario('19777001-1', 'actpol_superadmin');
    actaPolDarPermiso($this->superAdmin, Permissions::GLOBAL_WILDCARD, $globalCtx);

    $this->docenteUser = actaPolUsuario('19777002-2', 'actpol_docente');
    $this->docente = Docente::firstOrCreate(
        ['id_usuario' => $this->docenteUser->id_usuario],
        ['grado' => 'Mg.', 'titulo' => 'Prof.', 'cargo' => 'Titular']
    );

    $this->sinPermisos = actaPolUsuario('19777003-3', 'actpol_sin_permisos');
    actaPolDarPermiso($this->sinPermisos, Permissions::CURSOS_VER, $globalCtx);

    $this->curso = app(CursoService::class)->create([
        'id_asignatura'                => $this->asignatura->id_asignatura,
        'id_plan'                      => $this->plan->id_plan,
        'agno_real'                    => 2026,
        'semestre_real'                => 1,
        'fecha_inicio'                 => '2026-03-02',
        'id_docente_sugerido'          => $this->docente->id_docente,
        'id_tipo_componente_principal' => $this->tipoCatedra->id_tipo_componente,
        'tipos_componente_ids'         => [],
        'nombre'                       => 'Curso ActaPolicy',
    ]);

    $componente = $this->curso->componentes()->firstOrFail();
    $this->acta = Acta::create([
        'id_curso'       => $this->curso->id_curso,
        'id_componente'  => $componente->id_componente,
        'estado_acta'    => EstadoActa::PREACTA_CALCULADA->value,
        'version_actual' => 0,
    ]);
});

it('autoriza en curso abierto segun PermissionValidator y deniega a usuarios sin permisos efectivos', function () {
    actaPolDarPermiso($this->docenteUser, Permissions::CURSOS_EDITAR, (int) $this->curso->id_contexto);

    foreach ([$this->superAdmin, $this->docenteUser] as $autorizado) {
        expect($autorizado->can('view', $this->acta))->toBeTrue()
            ->and($autorizado->can('view', [Acta::class, $this->curso]))->toBeTrue()
            ->and($autorizado->can('recalcular', $this->acta))->toBeTrue()
            ->and($autorizado->can('recalcular', [Acta::class, $this->curso]))->toBeTrue()
            ->and($autorizado->can('rellenarMinimas', $this->acta))->toBeTrue()
            ->and($autorizado->can('enviar', $this->acta))->toBeTrue()
            ->and($autorizado->can('verificarEstadoExterno', $this->acta))->toBeTrue();
    }

    // Usuario que solo posee cursos:ver global (ej. estudiante) no puede acceder a Pre-Actas
    expect($this->sinPermisos->can('view', $this->acta))->toBeFalse()
        ->and($this->sinPermisos->can('recalcular', $this->acta))->toBeFalse()
        ->and($this->sinPermisos->can('rellenarMinimas', $this->acta))->toBeFalse()
        ->and($this->sinPermisos->can('enviar', $this->acta))->toBeFalse()
        ->and($this->sinPermisos->can('verificarEstadoExterno', $this->acta))->toBeFalse();
});

it('bloquea mutaciones de ActaPolicy en cursos cerrados (incluyendo SuperAdmin) y mantiene lecturas y verificacion externa', function () {
    actaPolDarPermiso($this->docenteUser, Permissions::CURSOS_EDITAR, (int) $this->curso->id_contexto);

    $this->curso->cerrarPorFirmaExterna($this->superAdmin);
    $this->curso->refresh();
    $this->acta->refresh();

    foreach ([$this->superAdmin, $this->docenteUser] as $actor) {
        expect($actor->can('recalcular', $this->acta))->toBeFalse()
            ->and($actor->can('recalcular', [Acta::class, $this->curso]))->toBeFalse()
            ->and($actor->can('rellenarMinimas', $this->acta))->toBeFalse()
            ->and($actor->can('rellenarMinimas', [Acta::class, $this->curso]))->toBeFalse()
            ->and($actor->can('enviar', $this->acta))->toBeFalse()
            ->and($actor->can('enviar', [Acta::class, $this->curso]))->toBeFalse()
            ->and($actor->can('view', $this->acta))->toBeTrue()
            ->and($actor->can('view', [Acta::class, $this->curso]))->toBeTrue()
            ->and($actor->can('verificarEstadoExterno', $this->acta))->toBeTrue()
            ->and($actor->can('verificarEstadoExterno', [Acta::class, $this->curso]))->toBeTrue();
    }
});

it('deniega enviar y rellenarMinimas a un ayudante con cursos:editar delegado y los permite al titular firmante', function () {
    $ayudante = actaPolUsuario('19777004-4', 'actpol_ayudante');
    actaPolDarPermiso($ayudante, Permissions::CURSOS_EDITAR, (int) $this->curso->id_contexto);
    actaPolDarPermiso($this->docenteUser, Permissions::CURSOS_EDITAR, (int) $this->curso->id_contexto);

    expect($ayudante->can('enviar', $this->acta))->toBeFalse()
        ->and($ayudante->can('enviar', [Acta::class, $this->curso]))->toBeFalse()
        ->and($ayudante->can('rellenarMinimas', $this->acta))->toBeFalse()
        ->and($ayudante->can('rellenarMinimas', [Acta::class, $this->curso]))->toBeFalse()
        ->and($ayudante->can('view', $this->acta))->toBeTrue()
        ->and($ayudante->can('recalcular', $this->acta))->toBeTrue()
        ->and($ayudante->can('verificarEstadoExterno', $this->acta))->toBeTrue()
        ->and($this->docenteUser->can('enviar', $this->acta))->toBeTrue()
        ->and($this->docenteUser->can('rellenarMinimas', $this->acta))->toBeTrue();
});

it('autoriza a un administrador global sin wildcard (*) en curso abierto y bloquea mutaciones en curso cerrado', function () {
    $globalCtx = app(GlobalContextService::class)->getContextId();
    $adminGlobal = actaPolUsuario('19777005-5', 'actpol_adminglobal');
    $rolAdmin = Rol::firstOrCreate(['nombre' => 'Admin'], ['creado_por' => $this->superAdmin->id_usuario]);

    UsuarioRolAsignacion::create([
        'id_usuario'               => $adminGlobal->id_usuario,
        'id_rol'                   => $rolAdmin->id_rol,
        'id_contexto'              => $globalCtx,
        'asignado_por'             => $this->superAdmin->id_usuario,
        'creado_por'               => $this->superAdmin->id_usuario,
        'fecha_inicio_planificada' => now()->subMinute(),
        'fecha_fin_planificada'    => now()->addYears(10),
        'esta_activo'              => true,
        'fue_borrado'              => false,
    ]);

    app(PermissionCache::class)->olvidarUsuario((int) $adminGlobal->id_usuario);

    expect($adminGlobal->isSuperAdmin())->toBeFalse()
        ->and($adminGlobal->esAdministradorGlobal())->toBeTrue()
        ->and($adminGlobal->can('view', $this->acta))->toBeTrue()
        ->and($adminGlobal->can('recalcular', $this->acta))->toBeTrue()
        ->and($adminGlobal->can('rellenarMinimas', $this->acta))->toBeTrue()
        ->and($adminGlobal->can('enviar', $this->acta))->toBeTrue()
        ->and($adminGlobal->can('verificarEstadoExterno', $this->acta))->toBeTrue();

    $this->curso->cerrarPorFirmaExterna($adminGlobal);
    $this->curso->refresh();
    $this->acta->refresh();

    expect($adminGlobal->can('recalcular', $this->acta))->toBeFalse()
        ->and($adminGlobal->can('rellenarMinimas', $this->acta))->toBeFalse()
        ->and($adminGlobal->can('enviar', $this->acta))->toBeFalse()
        ->and($adminGlobal->can('view', $this->acta))->toBeTrue()
        ->and($adminGlobal->can('verificarEstadoExterno', $this->acta))->toBeTrue();
});
