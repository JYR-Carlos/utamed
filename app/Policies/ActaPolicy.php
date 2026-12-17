<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\Curso\Acta;
use App\Models\Curso\Curso;
use App\Models\Usuario\Usuario;
use App\Policies\Base\Traits\HasBasePolicyMethods;
use App\Policies\Traits\BloqueaSiCursoCerrado;
use App\Support\Permissions;

/**
 * Policy para autorización de operaciones sobre Pre-Actas y Actas de Curso (`FEAT-05`).
 *
 * Ejecuta la cadena completa:
 * `BloqueaSiCursoCerrado::before()` (bloqueo de mutaciones si el curso está cerrado)
 * → `HasBasePolicyMethods::before()` (wildcard `*`)
 * → `PermissionValidator::validate()` en el contexto del curso.
 */
class ActaPolicy
{
    use HasBasePolicyMethods, BloqueaSiCursoCerrado {
        BloqueaSiCursoCerrado::before insteadof HasBasePolicyMethods;
    }

    /**
     * Consultar la vista de Pre-Acta, historial de envíos y bitácora del curso.
     * Permitido en cursos cerrados (solo lectura).
     */
    public function view(Usuario $user, Acta|Curso $target): bool
    {
        $curso = $this->resolverCurso($target);
        if (!$curso) {
            return false;
        }

        if ($user->esAdministradorGlobal()) {
            return true;
        }

        if ($curso->permiteLecturaHistorica($user, incluirEstudiantesYAyudantes: false)) {
            return true;
        }

        $validator = $this->validator();

        return $validator->validate($user, Permissions::CURSOS_EDITAR, $curso)
            || $validator->validate($user, Permissions::ACTIVIDADES_EVALUAR, $curso)
            || $validator->validate($user, Permissions::CURSOS_PROGRAMAS_VER_TODOS, $curso)
            || $validator->validate($user, Permissions::CURSOS_INSCRIPCIONES_VER, $curso);
    }

    /**
     * Disparar recálculo manual de la pre-acta del curso.
     * Bloqueado en cursos cerrados vía {@see BloqueaSiCursoCerrado}.
     */
    public function recalcular(Usuario $user, Acta|Curso $target): bool
    {
        return $this->puedeGestionarActa($user, $target);
    }

    /**
     * Ejecutar el relleno explícito de notas faltantes con 1.0 (`rellenarNotasFaltantesConMinima`).
     * Restringido a titulares firmantes del curso (SuperAdmin pasa por `before()` en representación).
     * Bloqueado en cursos cerrados vía {@see BloqueaSiCursoCerrado}.
     */
    public function rellenarMinimas(Usuario $user, Acta|Curso $target): bool
    {
        return $this->puedeFirmarOAlterarActa($user, $target);
    }

    /**
     * Enviar o reenviar el acta a Intranet/Oracle (`ActaEnvioService::enviar`).
     * Restringido a titulares firmantes del curso (SuperAdmin pasa por `before()` en representación).
     * Bloqueado en cursos cerrados vía {@see BloqueaSiCursoCerrado}.
     */
    public function enviar(Usuario $user, Acta|Curso $target): bool
    {
        return $this->puedeFirmarOAlterarActa($user, $target);
    }

    /**
     * Consultar y sincronizar en vivo el estado de firma/Registraduría en Oracle.
     * Permitido incluso en cursos cerrados (operación idempotente de sincronización externa).
     */
    public function verificarEstadoExterno(Usuario $user, Acta|Curso $target): bool
    {
        $curso = $this->resolverCurso($target);
        if (!$curso) {
            return false;
        }

        if ($curso->estaCerrado() && $curso->esTitularDeCurso($user)) {
            return true;
        }

        return $this->puedeGestionarActa($user, $curso);
    }

    private function puedeFirmarOAlterarActa(Usuario $user, Acta|Curso $target): bool
    {
        $curso = $this->resolverCurso($target);
        if (!$curso) {
            return false;
        }

        if ($user->esAdministradorGlobal()) {
            return true;
        }

        if ($curso->permiteLecturaHistorica($user, incluirEstudiantesYAyudantes: false)) {
            return true;
        }

        if (!in_array((int) $user->id_usuario, $curso->titularesFirmantesIds(), true)) {
            return false;
        }

        return $this->validator()->validate($user, Permissions::CURSOS_EDITAR, $curso);
    }

    private function puedeGestionarActa(Usuario $user, Acta|Curso $target): bool
    {
        $curso = $this->resolverCurso($target);
        if (!$curso) {
            return false;
        }

        if ($user->esAdministradorGlobal()) {
            return true;
        }

        if ($curso->permiteLecturaHistorica($user, incluirEstudiantesYAyudantes: false)) {
            return true;
        }

        return $this->validator()->validate($user, Permissions::CURSOS_EDITAR, $curso);
    }

    private function resolverCurso(Acta|Curso $target): ?Curso
    {
        if ($target instanceof Curso) {
            return $target;
        }

        return $target->relationLoaded('curso')
            ? $target->getRelation('curso')
            : $target->curso()->first();
    }
}
