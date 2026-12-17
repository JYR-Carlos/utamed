<?php

namespace App\Policies;

use App\Policies\Base\BaseComponentePolicy;
use App\Policies\Traits\BloqueaSiCursoCerrado;
use App\Models\Usuario\Usuario;
use App\Models\Curso\Componente;
use App\Support\Permissions;

/**
 * Policy personalizada para Componente.
 * Creada automáticamente como stub - NO se sobrescribe al regenerar.
 *
 * Patrones disponibles:
 *   1. Sobrescribir customXXX()       → base corre primero, hook como fallback
 *   2. Sobrescribir método + parent:: → tu lógica primero, base como fallback
 *   3. Sobrescribir sin parent::      → reemplaza la base completamente
 */
class ComponentePolicy extends BaseComponentePolicy
{
    use BloqueaSiCursoCerrado;

    protected function customView(Usuario $user, $model): bool
    {
        if (!$model instanceof Componente) {
            return false;
        }

        $curso = $model->curso;
        return $curso !== null && $curso->permiteLecturaHistorica($user, $model);
    }

    /**
     * Consultar la grilla y sesiones de asistencia del componente.
     * Preserva lectura histórica cuando el curso está cerrado.
     */
    public function verAsistencia(Usuario $user, Componente $componente): bool
    {
        if ($this->validator()->validate($user, Permissions::COMPONENTES_ASISTENCIA_VER, $componente)) {
            return true;
        }

        $curso = $componente->curso;
        return $curso !== null && $curso->permiteLecturaHistorica($user, $componente, incluirEstudiantesYAyudantes: false);
    }

    public function registrarAsistencia(Usuario $user, Componente $componente): bool
    {
        return $this->validator()->validate($user, Permissions::COMPONENTES_ASISTENCIA_REGISTRAR, $componente);
    }

    public function editarAsistencia(Usuario $user, Componente $componente): bool
    {
        return $this->validator()->validate($user, Permissions::COMPONENTES_ASISTENCIA_EDITAR, $componente);
    }

    public function eliminarAsistencia(Usuario $user, Componente $componente): bool
    {
        return $this->validator()->validate($user, Permissions::COMPONENTES_ASISTENCIA_ELIMINAR, $componente);
    }
}
