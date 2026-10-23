<?php

namespace App\Policies;

use App\Models\Curso\Curso;
use App\Models\Curso\Programa;
use App\Models\Usuario\Usuario;
use App\Policies\Base\BaseProgramaPolicy;
use App\Policies\Traits\BloqueaSiCursoCerrado;
use App\Services\Authorization\JefaturaCarreraResolver;
use App\Support\Permissions;

/**
 * Policy para Programa basada en permisos efectivos en el contexto del curso
 * (y Jefatura de Carrera acotada para aprobación/rechazo).
 */
class ProgramaPolicy extends BaseProgramaPolicy
{
    use BloqueaSiCursoCerrado {
        before as protected beforeCursoCerrado;
    }

    private const MODULO_PERMS = [
        Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_1,
        Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_2,
        Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_3,
        Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_4,
        Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_5,
        Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_6,
        Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_7,
        Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_8,
        Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_9,
    ];

    /** Acciones que escriben sobre un programa ya existente. */
    private const ESCRITURAS = ['update', 'delete', 'approve', 'reject'];

    /**
     * El bypass de SuperAdmin de la base no alcanza a un programa sellado: la
     * aprobación es terminal también para él (SEC-01). Para esas acciones
     * decide el método, que la niega.
     *
     * Lo demás pasa por el candado de curso cerrado del trait, que niega las
     * escrituras sobre un curso cerrado y luego cede a la base.
     */
    public function before(Usuario $user, string $ability, mixed ...$arguments): ?bool
    {
        $programa = $arguments[0] ?? null;

        if ($programa instanceof Programa && $programa->estaSellado()
            && in_array($ability, self::ESCRITURAS, true)) {
            return null;
        }

        return $this->beforeCursoCerrado($user, $ability, ...$arguments);
    }

    /**
     * Verifica si el usuario puede abrir la vista/gestión de programas del curso.
     */
    public function viewPrograma(Usuario $user, $curso): bool
    {
        if (!($curso instanceof Curso)) {
            return $this->validator()->isSuperAdmin($user);
        }

        return app(CursoPolicy::class)->viewPrograma($user, $curso);
    }

    public function view(Usuario $user, Programa $model): bool
    {
        if ($this->validator()->isSuperAdmin($user)) {
            return true;
        }

        $curso = $model->curso;
        if (!$curso) {
            return false;
        }

        return $this->validator()->validate($user, Permissions::CURSOS_PROGRAMAS_VER_TODOS, $curso)
            || $this->validator()->validate($user, Permissions::CURSOS_PROGRAMAS_VER_ULTIMO, $curso)
            || app(CursoPolicy::class)->viewPrograma($user, $curso);
    }

    /**
     * Escribir el programa (guardar una versión, completar el básico, enviarlo):
     * `agregar` o cualquier módulo delegado en el curso.
     *
     * Un programa sellado (aprobado) no se edita, ni siquiera el SuperAdmin.
     */
    public function update(Usuario $user, Programa $model): bool
    {
        if ($model->estaSellado()) {
            return false;
        }

        if ($this->validator()->isSuperAdmin($user)) {
            return true;
        }

        $curso = $model->curso;
        if (!$curso) {
            return false;
        }

        if ($this->validator()->validate($user, Permissions::CURSOS_PROGRAMAS_AGREGAR, $curso)) {
            return true;
        }

        foreach (self::MODULO_PERMS as $moduloPerm) {
            if ($this->validator()->validate($user, $moduloPerm, $curso)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Un programa sellado no se elimina: borrarlo y crear uno nuevo sería
     * reabrirlo por otra puerta.
     */
    public function delete(Usuario $user, Programa $model): bool
    {
        if ($model->estaSellado()) {
            return false;
        }

        if ($this->validator()->isSuperAdmin($user)) {
            return true;
        }

        $curso = $model->curso;
        if (!$curso) {
            return false;
        }

        return $this->validator()->validate($user, Permissions::CURSOS_PROGRAMAS_ELIMINAR, $curso);
    }

    public function create(Usuario $user, $parent = null): bool
    {
        if ($this->validator()->isSuperAdmin($user)) {
            return true;
        }

        if ($parent instanceof Curso) {
            return $this->validator()->validate($user, Permissions::CURSOS_PROGRAMAS_AGREGAR, $parent);
        }

        return $this->validator()->validate($user, Permissions::CURSOS_PROGRAMAS_AGREGAR);
    }

    public function approve(Usuario $user, Programa $model): bool
    {
        return $this->puedeResolverPrograma($user, $model);
    }

    public function reject(Usuario $user, Programa $model): bool
    {
        return $this->puedeResolverPrograma($user, $model);
    }

    /**
     * Un programa sellado ya está resuelto: no se vuelve a aprobar ni se revoca,
     * tampoco por SuperAdmin.
     */
    private function puedeResolverPrograma(Usuario $user, Programa $programa): bool
    {
        if ($programa->estaSellado()) {
            return false;
        }

        if ($this->validator()->isSuperAdmin($user)) {
            return true;
        }

        $curso = $programa->curso;
        if ($curso && $this->validator()->validate($user, Permissions::CURSOS_PROGRAMAS_AGREGAR)) {
            return true;
        }

        $carreraId = app(JefaturaCarreraResolver::class)->carreraId($user);
        if ($carreraId === null) {
            return false;
        }

        return Curso::where('id_curso', $programa->id_curso)
            ->whereHas('asignacionPlan.plan', fn ($q) => $q->where('id_carrera', $carreraId))
            ->exists();
    }
}
