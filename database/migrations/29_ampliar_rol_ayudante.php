<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * PERM-14: el ayudante califica, pasa asistencia y arma los grupos de trabajo,
 * como el profesor (decisión del 2026-12-06 que cierra DEF-01).
 *
 * El rol ya traía calificar (evaluar, dar feedback, descargar entregas) y ver
 * los grupos. Se le suman la asistencia (ver, pasar y corregir; eliminar no) y
 * crear, editar y eliminar grupos. Es lo mismo que agrega
 * `scripts/roles_config.php`; los slugs van escritos aquí para que la
 * migración no cambie si el catálogo cambia después.
 *
 * Alcanza a todos los ayudantes vigentes: el rol es uno solo. Quien registra
 * a un ayudante puede quitarle cualquiera de estos permisos al confirmarlo.
 */
return new class extends Migration
{
    private const ROL = 'Ayudante';

    private const SLUGS = [
        'componentes/asistencia:ver',
        'componentes/asistencia:registrar',
        'componentes/asistencia:editar',
        'actividades/grupos:crear',
        'actividades/grupos:editar',
        'actividades/grupos:eliminar',
    ];

    public function up(): void
    {
        $idRol = DB::table('usuario.rol')->where('nombre', self::ROL)->value('id_rol');
        if ($idRol === null) {
            return;
        }

        $permisos = DB::table('usuario.permiso')->whereIn('slug', self::SLUGS)->pluck('id_permiso', 'slug');
        $faltantes = array_diff(self::SLUGS, $permisos->keys()->all());
        if ($faltantes !== []) {
            throw new RuntimeException('Faltan permisos en el catálogo: ' . implode(', ', $faltantes));
        }

        // La tabla no tiene UNIQUE (id_rol, id_permiso): se mira antes de insertar.
        $yaTiene = DB::table('usuario.asignacion_rol_permiso')
            ->where('id_rol', $idRol)
            ->whereIn('id_permiso', $permisos->values())
            ->pluck('id_permiso')
            ->all();

        foreach ($permisos as $idPermiso) {
            if (in_array($idPermiso, $yaTiene)) {
                continue;
            }
            DB::table('usuario.asignacion_rol_permiso')->insert([
                'id_rol' => $idRol,
                'id_permiso' => $idPermiso,
                'puede_delegar_permiso' => false,
            ]);
        }
    }

    public function down(): void
    {
        $idRol = DB::table('usuario.rol')->where('nombre', self::ROL)->value('id_rol');
        if ($idRol === null) {
            return;
        }

        DB::table('usuario.asignacion_rol_permiso')
            ->where('id_rol', $idRol)
            ->whereIn('id_permiso', DB::table('usuario.permiso')->whereIn('slug', self::SLUGS)->select('id_permiso'))
            ->delete();
    }
};
