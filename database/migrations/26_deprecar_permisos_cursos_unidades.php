<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * PERM-12: saca del catálogo la familia `cursos/unidades:*`.
 *
 * Las unidades del curso se crean y sincronizan desde la Sección VI del
 * syllabus (`cursos/programas/modificar:modulo_6`); estos permisos no tenían
 * rutas ni pantallas. El código ya no los conoce (`App\Support\Permissions`),
 * y el enum se lee desde la BD con `Permissions::from()`: si quedan filas con
 * estos slugs, las pantallas de roles y equipos fallan. Por eso esta migración
 * y el código salen en el mismo despliegue.
 *
 * Las FK hacia `usuario.permiso` son RESTRICT: se borran primero las
 * asignaciones a roles y los permisos especiales, y al final el catálogo.
 *
 * Permisos especiales: en producción no había ninguno con estos slugs
 * (auditoría 2026-12-01). Si aparece alguno, sus filas quedan en el log de
 * Laravel antes de borrarse, porque `down()` no puede reponer lo que se le
 * otorgó a una persona concreta.
 */
return new class extends Migration
{
    private const SLUGS = [
        'cursos/unidades:*',
        'cursos/unidades:ver',
        'cursos/unidades:crear',
        'cursos/unidades:crear_plantilla',
        'cursos/unidades:editar',
        'cursos/unidades:eliminar',
    ];

    /**
     * Lo que otorgaba `scripts/roles_config.php` antes de PERM-12:
     * rol => [slug => puede_delegar_permiso]. Es lo que repone `down()`.
     */
    private const GRANTS_PREVIOS = [
        'Docente Titular' => [
            'cursos/unidades:ver' => true,
            'cursos/unidades:crear' => true,
            'cursos/unidades:crear_plantilla' => true,
            'cursos/unidades:editar' => true,
            'cursos/unidades:eliminar' => true,
        ],
        'Docente Visualizador' => ['cursos/unidades:ver' => false],
        'Ayudante Visualizar Curso' => ['cursos/unidades:ver' => false],
        'Estudiante' => ['cursos/unidades:ver' => false],
    ];

    public function up(): void
    {
        $ids = DB::table('usuario.permiso')->whereIn('slug', self::SLUGS)->pluck('id_permiso');

        if ($ids->isEmpty()) {
            return;
        }

        $especiales = DB::table('usuario.usuario_permiso_especial')->whereIn('id_permiso', $ids)->get();
        if ($especiales->isNotEmpty()) {
            Log::warning('[26_deprecar_permisos_cursos_unidades] Se borran permisos especiales cursos/unidades:*', [
                'filas' => $especiales->map(fn ($fila) => (array) $fila)->all(),
            ]);
        }

        DB::table('usuario.asignacion_rol_permiso')->whereIn('id_permiso', $ids)->delete();
        DB::table('usuario.usuario_permiso_especial')->whereIn('id_permiso', $ids)->delete();
        DB::table('usuario.permiso')->whereIn('id_permiso', $ids)->delete();
    }

    /**
     * Repone el catálogo y los permisos de los roles tal como los dejaba la
     * configuración antes de PERM-12. No repone permisos especiales (ver el
     * log de `up()`). Bajar esta migración exige volver también al código
     * anterior, que todavía conoce estos slugs.
     */
    public function down(): void
    {
        foreach (self::SLUGS as $slug) {
            if (!DB::table('usuario.permiso')->where('slug', $slug)->exists()) {
                DB::table('usuario.permiso')->insert(['slug' => $slug, 'nombre' => $slug]);
            }
        }

        $idPermiso = DB::table('usuario.permiso')->whereIn('slug', self::SLUGS)->pluck('id_permiso', 'slug');

        foreach (self::GRANTS_PREVIOS as $rol => $grants) {
            $idRol = DB::table('usuario.rol')->where('nombre', $rol)->whereNull('fecha_eliminacion')->value('id_rol');
            if ($idRol === null) {
                continue;
            }

            foreach ($grants as $slug => $puedeDelegar) {
                $existe = DB::table('usuario.asignacion_rol_permiso')
                    ->where('id_rol', $idRol)
                    ->where('id_permiso', $idPermiso[$slug])
                    ->exists();

                if (!$existe) {
                    DB::table('usuario.asignacion_rol_permiso')->insert([
                        'id_rol' => $idRol,
                        'id_permiso' => $idPermiso[$slug],
                        'puede_delegar_permiso' => $puedeDelegar,
                    ]);
                }
            }
        }
    }
};
