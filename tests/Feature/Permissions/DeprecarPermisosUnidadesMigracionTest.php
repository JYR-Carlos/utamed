<?php

/**
 * PERM-12: la migración 26 saca `cursos/unidades:*` del catálogo y de los
 * roles. Corre dentro de la transacción del test: la BD queda como estaba.
 */

use App\Models\Usuario\Rol;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;

uses(DatabaseTransactions::class);

function migracion26(): object
{
    return require base_path('database/migrations/26_deprecar_permisos_cursos_unidades.php');
}

function filasUnidades(string $tabla): int
{
    return DB::table("usuario.{$tabla} as t")
        ->join('usuario.permiso as p', 'p.id_permiso', '=', 't.id_permiso')
        ->where('p.slug', 'like', 'cursos/unidades%')
        ->count();
}

test('up() borra los grants de rol, los permisos especiales y el catálogo de cursos/unidades:*', function () {
    $estudiante = Rol::where('nombre', 'Estudiante')->whereNull('fecha_eliminacion')->firstOrFail();
    $ver = DB::table('usuario.permiso')->where('slug', 'cursos/unidades:ver')->value('id_permiso')
        ?? $this->markTestSkipped('La BD no tiene cursos/unidades:ver: ya está migrada.');

    // Un permiso especial suelto, para ver que el orden de borrado respeta las FK.
    $idUsuario = DB::table('usuario.usuario')->value('id_usuario');
    DB::table('usuario.usuario_permiso_especial')->insert([
        'id_usuario' => $idUsuario,
        'creado_por' => $idUsuario,
        'id_permiso' => $ver,
        'id_contexto' => DB::table('usuario.contexto')->value('id_contexto'),
        'esta_permitido' => true,
        'puede_delegar' => false,
        'esta_activo' => true,
        'fecha_inicio_planificada' => now()->subMinute(),
        'fecha_fin_planificada' => now()->addYear(),
    ]);

    // Con las filas todavía en la BD, el código (que ya no conoce esos slugs) falla al leer el rol.
    expect(fn () => $estudiante->getCompatibleContexts())->toThrow(Exception::class, 'cursos/unidades');

    migracion26()->up();

    expect(DB::table('usuario.permiso')->where('slug', 'like', 'cursos/unidades%')->count())->toBe(0)
        ->and(filasUnidades('asignacion_rol_permiso'))->toBe(0)
        ->and(filasUnidades('usuario_permiso_especial'))->toBe(0)
        ->and($estudiante->getCompatibleContexts())->not->toBeEmpty();

    // Repetirla no rompe nada.
    migracion26()->up();
});

test('down() repone el catálogo y los permisos de los roles como los dejaba la configuración', function () {
    migracion26()->up();
    migracion26()->down();

    expect(DB::table('usuario.permiso')->where('slug', 'like', 'cursos/unidades%')->pluck('slug')->sort()->values()->all())
        ->toBe([
            'cursos/unidades:*',
            'cursos/unidades:crear',
            'cursos/unidades:crear_plantilla',
            'cursos/unidades:editar',
            'cursos/unidades:eliminar',
            'cursos/unidades:ver',
        ]);

    $grants = DB::table('usuario.asignacion_rol_permiso as arp')
        ->join('usuario.rol as r', 'r.id_rol', '=', 'arp.id_rol')
        ->join('usuario.permiso as p', 'p.id_permiso', '=', 'arp.id_permiso')
        ->where('p.slug', 'like', 'cursos/unidades%')
        ->whereNull('r.fecha_eliminacion')
        ->get(['r.nombre', 'p.slug', 'arp.puede_delegar_permiso']);

    expect($grants->where('nombre', 'Docente Titular')->count())->toBe(5)
        ->and($grants->where('nombre', 'Docente Titular')->every(fn ($g) => $g->puede_delegar_permiso))->toBeTrue()
        ->and($grants->where('slug', 'cursos/unidades:ver')->pluck('nombre')->sort()->values()->all())
        ->toContain('Docente Visualizador', 'Ayudante Visualizar Curso', 'Estudiante');
});
