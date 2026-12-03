<?php

namespace App\Models\Usuario;

use App\Models\Base\Usuario\BaseUsuarioPermisoEspecial;
use App\Services\Authorization\PermissionCache;

/**
 * Modelo UsuarioPermisoEspecial
 *
 * Extiende de BaseUsuarioPermisoEspecial (auto-generado)
 * Agrega aquí tus personalizaciones, relaciones adicionales, etc.
 */
class UsuarioPermisoEspecial extends BaseUsuarioPermisoEspecial
{
    /**
     * Igual que en UsuarioRolAsignacion: toda escritura sobre un permiso especial
     * invalida la caché del usuario afectado. Las actualizaciones masivas no
     * disparan eventos y se invalidan a mano.
     */
    protected static function booted(): void
    {
        // Nadie gestiona un curso en el que es alumno: un permiso de gestión
        // concedido (no un DENY) se rechaza en ese curso, en sus componentes y
        // en sus actividades. Ver UsuarioRolAsignacion::booted().
        static::saving(function (self $permiso) {
            // esta_activo y esta_permitido sin fijar = true (DEFAULT de las columnas).
            $inactivo = $permiso->esta_activo !== null && !$permiso->esta_activo;
            $esDeny = $permiso->esta_permitido !== null && !$permiso->esta_permitido;
            if ($inactivo || $esDeny || $permiso->fue_borrado) {
                return;
            }
            if (!$permiso->isDirty(['id_permiso', 'id_contexto', 'id_usuario', 'esta_activo', 'esta_permitido', 'fue_borrado'])) {
                return;
            }

            $slug = \App\Models\Usuario\Permiso::whereKey($permiso->id_permiso)->value('slug');

            \App\Services\Docente\AccesoPortalDocente::asegurarQueNoEsAlumnoDelCurso(
                (int) $permiso->id_usuario,
                $permiso->id_contexto !== null ? (int) $permiso->id_contexto : null,
                $slug !== null ? [(string) $slug] : [],
            );
        });

        $olvidar = fn(self $permiso) => app(PermissionCache::class)
            ->olvidarUsuario((int) $permiso->id_usuario);

        static::saved($olvidar);
        static::deleted($olvidar);
    }
}