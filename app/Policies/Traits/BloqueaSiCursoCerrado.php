<?php

namespace App\Policies\Traits;

use App\Models\Curso\Curso;
use App\Models\Usuario\Usuario;

/**
 * Bloquea mutaciones en Policies pertenecientes a cursos cerrados (incluso
 * para SuperAdmin), delegando lecturas y cursos abiertos a `parent::before()`.
 */
trait BloqueaSiCursoCerrado
{
    public function before(Usuario $user, string $ability, mixed ...$arguments): ?bool
    {
        if (in_array($ability, [
            'create',
            'update',
            'delete',
            'approve',
            'reject',
            'editarBibliografia',
            'createForCurso',
            'manageTeam',
            'delegarPermisos',
            'recalcular',
            'rellenarMinimas',
            'enviar',
            'evaluar',
            'gestionarGrupos',
            'darFeedback',
            'registrarAsistencia',
            'editarAsistencia',
            'eliminarAsistencia',
        ], true)) {
            foreach ($arguments as $arg) {
                if ($arg instanceof Curso) {
                    if ($arg->estaCerrado()) {
                        return false;
                    }
                    continue;
                }

                $idCurso = is_object($arg) && method_exists($arg, 'idCursoParaBloqueo')
                    ? $arg->idCursoParaBloqueo()
                    : ($ability === 'createForCurso' && is_numeric($arg) ? (int) $arg : null);

                if ($idCurso !== null && Curso::withTrashed()->select(['id_curso', 'estado_interno', 'estado_acta'])->find($idCurso)?->estaCerrado()) {
                    return false;
                }
            }
        }

        $parent = get_parent_class($this);
        if ($parent !== false && method_exists($parent, 'before')) {
            return parent::before($user, $ability);
        }

        return $user->isSuperAdmin() ? true : null;
    }
}
