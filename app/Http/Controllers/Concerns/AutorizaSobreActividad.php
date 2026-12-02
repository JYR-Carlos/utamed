<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Agenda\Actividad;
use App\Models\Curso\Curso;
use App\Models\Usuario\Usuario;
use App\Policies\CursoPolicy;
use App\Services\Authorization\PermissionValidator;
use App\Support\Permissions;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Autorización de operaciones sobre una actividad, siempre vía RelBAC.
 *
 * En el árbol de contextos la actividad cuelga del curso, no de su componente.
 * Por eso se evalúan las dos cadenas a la vez: la de la propia actividad (un
 * permiso o DENY puesto en ella) y la de su componente (lo que tiene o se le
 * delegó al docente del componente). Ambas llegan al curso y más arriba, y un
 * DENY en cualquiera de ellas gana. Ni el titular ni la tabla
 * docente_componente abren nada por sí solos: lo que cuenta es el permiso.
 */
trait AutorizaSobreActividad
{
    /**
     * Qué puede hacer el usuario en la actividad, para que la vista muestre sólo
     * las acciones que el servidor va a aceptar. Las alternativas son las mismas
     * que exige cada endpoint.
     *
     * @return array<string, bool>
     */
    protected function capacidadesEnActividad(Usuario $user, Curso $curso, Actividad $actividad): array
    {
        $capacidades = [
            'editar' => [Permissions::ACTIVIDADES_EDITAR],
            'evaluar' => [Permissions::ACTIVIDADES_EVALUAR],
            'enviar_recordatorios' => [Permissions::ACTIVIDADES_ENVIAR_RECORDATORIOS],
            'crear_grupos' => [Permissions::ACTIVIDADES_GRUPOS_CREAR, Permissions::ACTIVIDADES_EVALUAR],
            'editar_grupos' => [Permissions::ACTIVIDADES_GRUPOS_EDITAR, Permissions::ACTIVIDADES_EVALUAR],
            'eliminar_grupos' => [Permissions::ACTIVIDADES_GRUPOS_ELIMINAR, Permissions::ACTIVIDADES_EVALUAR],
            'dar_feedback' => [Permissions::ACTIVIDADES_DAR_FEEDBACK, Permissions::ACTIVIDADES_EVALUAR],
            'descargar_entregas' => [Permissions::ACTIVIDADES_DESCARGAR_ENTREGAS, Permissions::ACTIVIDADES_EVALUAR],
        ];

        return array_map(
            fn (array $permisos) => $this->puedeEnActividad($user, $curso, $actividad, $permisos),
            $capacidades
        ) + [
            // La holgura de todo el curso es de quien gestiona el curso
            // (updateHolgura pide manageTeam), no un permiso sobre la actividad.
            'holgura_curso' => app(PermissionValidator::class)
                ->hasAny($user, CursoPolicy::PERMISOS_GESTIONAR_EQUIPO, $curso),
        ];
    }

    /**
     * Lo que abre la hoja de la actividad: cualquier tarea sobre ella (evaluar,
     * gestionar grupos, dar feedback o descargar entregas).
     *
     * @return Permissions[]
     */
    protected function permisosHojaActividad(): array
    {
        return [
            Permissions::ACTIVIDADES_EVALUAR,
            Permissions::ACTIVIDADES_GRUPOS_VER,
            Permissions::ACTIVIDADES_GRUPOS_CREAR,
            Permissions::ACTIVIDADES_GRUPOS_EDITAR,
            Permissions::ACTIVIDADES_GRUPOS_ELIMINAR,
            Permissions::ACTIVIDADES_DAR_FEEDBACK,
            Permissions::ACTIVIDADES_DESCARGAR_ENTREGAS,
        ];
    }

    /**
     * ¿Tiene el usuario al menos uno de `$permisos` sobre la actividad?
     *
     * @param Permissions[] $permisos
     */
    protected function puedeEnActividad(Usuario $user, Curso $curso, Actividad $actividad, array $permisos): bool
    {
        $validator = app(PermissionValidator::class);
        $contextos = $this->contextosDeActividad($actividad);

        return $contextos === []
            ? $validator->hasAny($user, $permisos, $curso)
            : $validator->hasAny($user, $permisos, null, $contextos);
    }

    /**
     * Aborta con 403 (y deja rastro en el canal de seguridad) si el usuario no
     * tiene al menos uno de `$permisos` sobre la actividad.
     *
     * Se exige ficha docente: abrir estas rutas a quien no la tiene es la fase 2.
     *
     * @param Permissions[] $permisos
     */
    protected function assertPermisoEnActividad(
        Curso $curso,
        Actividad $actividad,
        array $permisos,
        string $eventoLog = 'ACCESO_ACTIVIDAD_SIN_PERMISO',
        string $mensaje403 = 'No tienes permiso para realizar esta acción sobre la actividad.'
    ): void {
        /** @var Usuario $user */
        $user = Auth::user();

        if ($user->isSuperAdmin()) {
            return;
        }

        if (!$user->docente) {
            abort(403, 'Solo un docente con permiso puede operar sobre actividades.');
        }

        if ($this->puedeEnActividad($user, $curso, $actividad, $permisos)) {
            return;
        }

        Log::channel('seguridad')->warning(
            'Acceso denegado: operación sobre actividad sin permiso efectivo en contexto',
            [
                'evento'        => $eventoLog,
                'permisos'      => array_map(fn (Permissions $p) => $p->value, $permisos),
                'id_usuario'    => $user->id_usuario,
                'id_docente'    => $user->docente->id_docente,
                'id_curso'      => $curso->id_curso,
                'id_actividad'  => $actividad->id_actividad,
                'id_componente' => $actividad->componente?->id_componente,
                'ip'            => request()->ip(),
            ]
        );

        abort(403, $mensaje403);
    }

    /**
     * Contextos de la actividad y de su componente (los que existan).
     *
     * @return int[]
     */
    private function contextosDeActividad(Actividad $actividad): array
    {
        $actividad->loadMissing('componente');

        return array_values(array_unique(array_map('intval', array_filter([
            $actividad->id_contexto,
            $actividad->componente?->id_contexto,
        ]))));
    }
}
