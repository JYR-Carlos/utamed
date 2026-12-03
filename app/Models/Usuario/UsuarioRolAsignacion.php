<?php

namespace App\Models\Usuario;

use App\Models\Base\Usuario\BaseUsuarioRolAsignacion;
use App\Services\Authorization\PermissionCache;

/**
 * Modelo UsuarioRolAsignacion
 *
 * Extiende de BaseUsuarioRolAsignacion (auto-generado)
 * Agrega aquí tus personalizaciones, relaciones adicionales, etc.
 */
class UsuarioRolAsignacion extends BaseUsuarioRolAsignacion
{
    /**
     * Toda alta, baja o modificación de una asignación de rol invalida los
     * veredictos cacheados del usuario afectado.
     *
     * Va por eventos de modelo para cubrir cualquier vía de escritura
     * (RoleAssignmentBuilder, invalidateRole, updateOrCreate…) sin tener que
     * acordarse en cada una. **No cubre** las actualizaciones masivas del tipo
     * `Model::where(...)->update(...)`, que no disparan eventos: ésas se
     * invalidan a mano (ver `UsuarioController::syncPermissions`).
     */
    protected static function booted(): void
    {
        // La columna no tiene DEFAULT en la base, asi que toda alta que no la fije
        // la deja en NULL. Una fila asi es un fantasma: concede permisos —la vista
        // usuario.vw_permisos_usuario no la mira— pero desaparece de cualquier
        // consulta que filtre por `fue_eliminado`, incluido el listado y la baja de
        // roles del panel. Se fija aqui, y no en cada punto de escritura, por lo
        // mismo que los demas eventos de este modelo.
        //
        // NO cubre `DB::table(...)->insert/updateOrInsert`, que no pasa por
        // Eloquent: ahi hay que fijarla a mano (ver EquipoDesarrolloSeeder).
        static::creating(function (self $asignacion) {
            if ($asignacion->fue_eliminado === null) {
                $asignacion->fue_eliminado = false;
            }
        });

        // Nadie gestiona un curso en el que es alumno: un rol con permisos de
        // gestión (Ayudante, los docentes) no se asigna en ese curso, ni en sus
        // componentes ni actividades. Los roles de lectura (Estudiante, Ayudante
        // Visualizar Curso) sí. Por evento, para cubrir equipo del curso,
        // asistente del admin y sincronizaciones sin repetirlo en cada una.
        static::saving(function (self $asignacion) {
            // esta_activo sin fijar = true (DEFAULT de la columna).
            $inactiva = $asignacion->esta_activo !== null && !$asignacion->esta_activo;
            if ($inactiva || $asignacion->fue_eliminado) {
                return;
            }
            if (!$asignacion->isDirty(['id_rol', 'id_contexto', 'id_usuario', 'esta_activo', 'fue_eliminado'])) {
                return;
            }

            $slugs = \Illuminate\Support\Facades\DB::connection('pgsql')
                ->table('usuario.asignacion_rol_permiso as arp')
                ->join('usuario.permiso as p', 'p.id_permiso', '=', 'arp.id_permiso')
                ->where('arp.id_rol', $asignacion->id_rol)
                ->pluck('p.slug')
                ->all();

            \App\Services\Docente\AccesoPortalDocente::asegurarQueNoEsAlumnoDelCurso(
                (int) $asignacion->id_usuario,
                $asignacion->id_contexto !== null ? (int) $asignacion->id_contexto : null,
                $slugs,
            );
        });

        $olvidar = fn(self $asignacion) => app(PermissionCache::class)
            ->olvidarUsuario((int) $asignacion->id_usuario);

        static::saved($olvidar);
        static::deleted($olvidar);

        // El wizard de asignación de roles (y sync-permissions, y el equipo
        // de curso) sólo crea esta fila de RBAC; nadie más da de alta el
        // perfil en usuario.docente. Sin él, el usuario tiene el rol pero es
        // invisible para todo lo que lee por Docente (sidebar, selectores de
        // profesor, Jefe de Carrera...). Igual que arriba: va por evento de
        // modelo para cubrir cualquier vía de escritura sin acordarse en cada una.
        static::saved(function (self $asignacion) {
            if (!$asignacion->esta_activo) {
                return;
            }
            $nombreRol = $asignacion->rol?->nombre;
            if ($nombreRol && (str_starts_with($nombreRol, 'Docente') || $nombreRol === 'Jefe de Carrera')) {
                \App\Models\Usuario\Docente::firstOrCreate(['id_usuario' => $asignacion->id_usuario]);
            }
        });
    }
}