<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Agenda\Actividad;
use App\Models\Curso\Componente;
use App\Models\Curso\Curso;
use App\Models\Usuario\Usuario;
use App\Policies\Base\Traits\HasBasePolicyMethods;
use App\Policies\Traits\BloqueaSiCursoCerrado;
use App\Support\Permissions;

/**
 * Policy para autorización de operaciones sobre {@see Actividad} (`FEAT-05.8`).
 *
 * Encapsula la validación RBAC primitiva de {@see PermissionValidator} con las
 * reglas de estado compuesto del curso (`BloqueaSiCursoCerrado` y lectura
 * histórica cuando el curso está cerrado).
 */
class ActividadPolicy
{
    use HasBasePolicyMethods, BloqueaSiCursoCerrado {
        BloqueaSiCursoCerrado::before insteadof HasBasePolicyMethods;
    }

    /**
     * Consultar el detalle/evaluación de una actividad o las actividades de un componente.
     * Preserva lectura histórica en cursos cerrados tras revocarse UPE/URA.
     */
    public function view(Usuario $user, Actividad|Componente $target): bool
    {
        if ($target instanceof Componente) {
            return $this->tienePermisoEnContexto($user, $target, [
                Permissions::ACTIVIDADES_VER,
                Permissions::ACTIVIDADES_EVALUAR,
            ]) || ($target->curso !== null && $target->curso->permiteLecturaHistorica(
                $user,
                $target,
                incluirEstudiantesYAyudantes: false
            ));
        }

        $target->loadMissing('componente.curso');
        $componente = $target->componente;
        $curso = $componente?->curso;

        if ($this->tienePermisoEnContexto($user, $componente ?? $curso, [
            Permissions::ACTIVIDADES_VER,
            Permissions::ACTIVIDADES_EVALUAR,
        ])) {
            return true;
        }

        return $curso !== null && $curso->permiteLecturaHistorica(
            $user,
            $componente,
            incluirEstudiantesYAyudantes: false
        );
    }

    /**
     * Consultar y descargar entregas de estudiantes en una actividad.
     * Preserva lectura histórica en cursos cerrados.
     */
    public function verEntregas(Usuario $user, Actividad $actividad): bool
    {
        $actividad->loadMissing('componente.curso');
        $componente = $actividad->componente;
        $curso = $componente?->curso;

        if ($this->tienePermisoEnContexto($user, $componente ?? $curso, [
            Permissions::ACTIVIDADES_DESCARGAR_ENTREGAS,
            Permissions::ACTIVIDADES_EVALUAR,
        ])) {
            return true;
        }

        return $curso !== null && $curso->permiteLecturaHistorica(
            $user,
            $componente,
            incluirEstudiantesYAyudantes: false
        );
    }

    /**
     * Crear una actividad en el curso o en un componente específico.
     * Bloqueado en cursos cerrados vía {@see BloqueaSiCursoCerrado}.
     */
    public function create(Usuario $user, Curso|Componente $target): bool
    {
        if (!$user->docente && !$user->isSuperAdmin()) {
            return false;
        }

        if ($target instanceof Componente) {
            return $this->tienePermisoEnContexto($user, $target, [Permissions::ACTIVIDADES_CREAR]);
        }

        if ($this->tienePermisoEnContexto($user, $target, [Permissions::ACTIVIDADES_CREAR])) {
            return true;
        }

        return $target->componentes()->get()->contains(
            fn (Componente $c) => $this->tienePermisoEnContexto($user, $c, [Permissions::ACTIVIDADES_CREAR])
        );
    }

    /**
     * Editar una actividad, su visibilidad o su enunciado.
     * Bloqueado en cursos cerrados vía {@see BloqueaSiCursoCerrado}.
     */
    public function update(Usuario $user, Actividad $actividad): bool
    {
        return $this->tienePermisoSobreActividad($user, $actividad, [Permissions::ACTIVIDADES_EDITAR]);
    }

    /**
     * Eliminar una actividad.
     * Bloqueado en cursos cerrados vía {@see BloqueaSiCursoCerrado}.
     */
    public function delete(Usuario $user, Actividad $actividad): bool
    {
        return $this->tienePermisoSobreActividad($user, $actividad, [Permissions::ACTIVIDADES_ELIMINAR]);
    }

    /**
     * Evaluar, calificar, gestionar rúbrica o copiar grupos hacia una actividad.
     * Bloqueado en cursos cerrados vía {@see BloqueaSiCursoCerrado}.
     */
    public function evaluar(Usuario $user, Actividad $actividad): bool
    {
        return $this->tienePermisoSobreActividad($user, $actividad, [Permissions::ACTIVIDADES_EVALUAR]);
    }

    /**
     * Crear, editar, recalcular o eliminar grupos de trabajo de una actividad.
     * Bloqueado en cursos cerrados vía {@see BloqueaSiCursoCerrado}.
     */
    public function gestionarGrupos(Usuario $user, Actividad $actividad, ?Permissions $permisoEspecifico = null): bool
    {
        $permisos = $permisoEspecifico !== null
            ? [$permisoEspecifico, Permissions::ACTIVIDADES_EVALUAR]
            : [Permissions::ACTIVIDADES_EVALUAR];

        return $this->tienePermisoSobreActividad($user, $actividad, $permisos);
    }

    /**
     * Enviar retroalimentación en la agenda de un grupo de la actividad.
     * Bloqueado en cursos cerrados vía {@see BloqueaSiCursoCerrado}.
     */
    public function darFeedback(Usuario $user, Actividad $actividad): bool
    {
        return $this->tienePermisoSobreActividad($user, $actividad, [
            Permissions::ACTIVIDADES_DAR_FEEDBACK,
            Permissions::ACTIVIDADES_EVALUAR,
        ]);
    }

    /**
     * @param Permissions[] $permisos
     */
    private function tienePermisoSobreActividad(Usuario $user, Actividad $actividad, array $permisos): bool
    {
        if (!$user->docente && !$user->isSuperAdmin()) {
            return false;
        }

        $actividad->loadMissing('componente.curso');
        $target = $actividad->componente ?? $actividad->componente?->curso;

        return $this->tienePermisoEnContexto($user, $target, $permisos);
    }

    /**
     * @param Permissions[] $permisos
     */
    private function tienePermisoEnContexto(Usuario $user, mixed $target, array $permisos): bool
    {
        if ($target === null) {
            return false;
        }

        $validator = $this->validator();
        foreach ($permisos as $permiso) {
            if ($validator->validate($user, $permiso, $target)) {
                return true;
            }
        }

        return false;
    }
}
