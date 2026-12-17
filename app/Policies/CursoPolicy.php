<?php

namespace App\Policies;

use App\Models\Curso\Curso;
use App\Models\Curso\Programa;
use App\Models\Usuario\Usuario;
use App\Policies\Base\BaseCursoPolicy;
use App\Policies\Traits\BloqueaSiCursoCerrado;
use App\Services\SyllabusWizardPresenter;
use App\Support\Permissions;
use Illuminate\Support\Facades\Log;

/**
 * Policy para autorización de operaciones sobre el modelo Curso.
 *
 * Evalúa permisos efectivos en el contexto del curso o sus componentes
 * mediante {@see \App\Services\Authorization\PermissionValidator}, sin
 * bypasses por nombre de rol ni pertenencia física aislada.
 */
class CursoPolicy extends BaseCursoPolicy
{
    use BloqueaSiCursoCerrado;

    protected function customView(Usuario $user, $model): bool
    {
        return $model instanceof Curso && $model->permiteLecturaHistorica($user);
    }

    /**
     * Determina si el usuario puede consultar el equipo, permisos o usar el curso
     * como origen de copia (permitido incluso cuando el curso está cerrado).
     *
     * Requiere permiso efectivo de edición/gestión en el curso (`CURSOS_EDITAR`
     * o `USUARIOS_PERMISOS_INDIVIDUALES_GESTIONAR`), además de la validación de
     * SuperAdmin cubierta por `BaseCursoPolicy::before()`.
     */
    public function viewTeam(Usuario $user, Curso $curso): bool
    {
        $validator = $this->validator();

        if ($validator->isSuperAdmin($user)) {
            return true;
        }

        if ($curso->estaCerrado() && $curso->esTitularDeCurso($user)) {
            return true;
        }

        $autorizado = $validator->validate($user, Permissions::CURSOS_EDITAR, $curso)
            || $validator->validate($user, Permissions::USUARIOS_PERMISOS_INDIVIDUALES_GESTIONAR, $curso);

        if (!$autorizado && $user->docente) {
            Log::channel('seguridad')->warning(
                'Acceso denegado: Intento de gestionar equipo sin permiso cursos:editar en el curso',
                [
                    'evento'               => 'ACCESO_DENEGADO_MANAGEAM_TEAM',
                    'id_usuario'           => $user->id_usuario,
                    'email_usuario'        => $user->email,
                    'id_docente'           => $user->docente->id_docente,
                    'id_curso'             => $curso->id_curso,
                    'cod_curso'            => $curso->cod_curso,
                    'profesor_jefe_actual' => $curso->id_docente_titular,
                    'timestamp'            => now()->toIso8601String(),
                    'ip'                   => request()->ip(),
                    'user_agent'           => request()->userAgent(),
                ]
            );
        }

        return $autorizado;
    }

    /**
     * Determina si el usuario puede modificar el equipo, permisos o configuración
     * del curso. Bloqueado en cursos cerrados vía {@see BloqueaSiCursoCerrado}.
     */
    public function manageTeam(Usuario $user, Curso $curso): bool
    {
        return $this->viewTeam($user, $curso);
    }

    /**
     * Determina si el usuario puede delegar permisos en el curso o en alguno de
     * sus componentes. Bloqueado en cursos cerrados vía {@see BloqueaSiCursoCerrado}.
     *
     * @param iterable<int, \App\Models\Curso\Componente>|null $componentes
     */
    public function delegarPermisos(Usuario $user, Curso $curso, ?iterable $componentes = null): bool
    {
        if ($this->manageTeam($user, $curso)) {
            return true;
        }

        $componentesCollection = $componentes !== null
            ? collect($componentes)
            : $curso->componentes()->get();

        $contextos = array_values(array_filter(array_merge(
            [$curso->id_contexto],
            $componentesCollection->pluck('id_contexto')->all()
        )));

        if ($contextos === []) {
            return false;
        }

        return !empty(array_filter($this->validator()->resolveDelegableSlugsByContexts(
            $user,
            $contextos,
            [
                Permissions::ACTIVIDADES_VER,
                Permissions::ACTIVIDADES_EVALUAR,
                Permissions::COMPONENTES_EDITAR,
                Permissions::COMPONENTES_ASISTENCIA_VER,
            ]
        )));
    }

    /**
     * Agregar recursos a la Biblioteca del curso y subir sus archivos.
     *
     * Lo puede hacer el SuperAdmin, el titular con permiso `cursos/programas:agregar`,
     * o cualquier integrante del equipo al que se le delegó la sección VIII
     * (`cursos/programas/modificar:modulo_8` o `cursos/programas/modificar:*`).
     * Ver el curso no alcanza: un alumno inscrito lo ve y no sube nada.
     */
    public function editarBibliografia(Usuario $user, Curso $curso): bool
    {
        $validator = $this->validator();

        if ($validator->isSuperAdmin($user)) {
            return true;
        }

        if (!SyllabusWizardPresenter::puedeEscribirSeccion($user, $curso, 'VIII')) {
            return false;
        }

        return $user->can('create', [Programa::class, $curso])
            || $validator->validate($user, Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_8, $curso)
            || $validator->validate($user, Permissions::CURSOS_PROGRAMAS_MODIFICAR_ALL, $curso);
    }

    /**
     * Abrir y descargar los archivos subidos a la Biblioteca del curso.
     *
     * Los abre el alumno inscrito en el curso, con la misma regla que le abre
     * la ficha del curso (Student\CourseController::show), y quien ve el
     * programa: el equipo docente y la administración. Subirlos o cambiarlos
     * sigue siendo editarBibliografia.
     *
     * A quien es sólo alumno lo decide su inscripción, sin pasar por
     * viewPrograma: su rol «Estudiante» puede estar en el contexto global con
     * `cursos:ver`, y eso le abriría los archivos de todos los cursos.
     */
    public function verArchivosBiblioteca(Usuario $user, Curso $curso): bool
    {
        if ($curso->tieneInscripcionHistorica($user)) {
            return true;
        }

        if ($user->estudiante !== null && $user->docente === null && !$curso->esAyudanteEnCurso($user, soloActivos: !$curso->estaCerrado())) {
            return false;
        }

        return $this->viewPrograma($user, $curso);
    }

    /**
     * Determina si el usuario puede acceder a la vista y recursos de lectura del curso.
     *
     * Valida permisos efectivos sobre el curso (`CURSOS_VER`, `CURSOS_PROGRAMAS_VER_TODOS`,
     * `CURSOS_PROGRAMAS_VER_ULTIMO`, `ACTIVIDADES_VER`) o sobre al menos un componente
     * del curso (`COMPONENTES_VER`, `ACTIVIDADES_VER`), y preserva lectura histórica
     * en cursos cerrados tras la revocación de UPE/URA.
     */
    public function viewPrograma(Usuario $user, Curso $curso): bool
    {
        $validator = $this->validator();

        if ($validator->isSuperAdmin($user)) {
            return true;
        }

        if ($curso->estaCerrado() && (
            $curso->esTitularDeCurso($user)
            || $curso->dictaComponenteEnCurso($user)
            || $curso->esAyudanteEnCurso($user, soloActivos: false)
        )) {
            return true;
        }

        foreach ([
            Permissions::CURSOS_VER,
            Permissions::CURSOS_PROGRAMAS_VER_TODOS,
            Permissions::CURSOS_PROGRAMAS_VER_ULTIMO,
            Permissions::ACTIVIDADES_VER,
        ] as $permisoCurso) {
            if ($validator->validate($user, $permisoCurso, $curso)) {
                return true;
            }
        }

        $curso->loadMissing('componentes');
        foreach ($curso->componentes as $componente) {
            if ($validator->validate($user, Permissions::COMPONENTES_VER, $componente)
                || $validator->validate($user, Permissions::ACTIVIDADES_VER, $componente)) {
                return true;
            }
        }

        if ($user->docente) {
            Log::channel('seguridad')->warning(
                'Acceso denegado: Docente sin permisos efectivos en curso',
                [
                    'evento'        => 'ACCESO_DENEGADO_VIEWPROGRAMA',
                    'id_usuario'    => $user->id_usuario,
                    'email_usuario' => $user->email,
                    'id_docente'    => $user->docente->id_docente,
                    'id_curso'      => $curso->id_curso,
                    'cod_curso'     => $curso->cod_curso,
                    'timestamp'     => now()->toIso8601String(),
                    'ip'            => request()->ip(),
                    'user_agent'    => request()->userAgent(),
                ]
            );
        }

        return false;
    }
}
