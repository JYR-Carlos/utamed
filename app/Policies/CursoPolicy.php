<?php

namespace App\Policies;

use App\Models\Curso\Curso;
use App\Models\Curso\Programa;
use App\Models\Usuario\Usuario;
use App\Policies\Base\BaseCursoPolicy;
use App\Policies\Traits\BloqueaSiCursoCerrado;
use App\Services\Docente\AccesoPortalDocente;
use App\Services\Docente\SeccionesCurso;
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

    /**
     * Permisos que abren {@see viewTeam()} y {@see manageTeam()}: basta uno en el curso.
     *
     * Las vistas que sólo preguntan si mostrar un botón (y se recargan solas,
     * como la hoja de la actividad) lo consultan con
     * `PermissionValidator::hasAny()` y no con la policy, que deja un aviso en
     * el canal de seguridad por cada negativa.
     */
    public const PERMISOS_GESTIONAR_EQUIPO = [
        Permissions::CURSOS_EDITAR,
        Permissions::USUARIOS_PERMISOS_INDIVIDUALES_GESTIONAR,
    ];

    /**
     * Determina si el usuario puede consultar el equipo, permisos o usar el curso
     * como origen de copia (permitido incluso cuando el curso está cerrado).
     *
     * Requiere permiso efectivo de edición/gestión en el curso (uno de
     * {@see PERMISOS_GESTIONAR_EQUIPO}), además de la validación de SuperAdmin
     * cubierta por `BaseCursoPolicy::before()`.
     */
    public function viewTeam(Usuario $user, Curso $curso): bool
    {
        $validator = $this->validator();

        if ($validator->isSuperAdmin($user)) {
            return true;
        }

        $autorizado = $validator->hasAny($user, self::PERMISOS_GESTIONAR_EQUIPO, $curso);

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
     * Abrir una sección del curso en el portal docente ({@see SeccionesCurso}).
     * El alumno inscrito no llega aquí: lo corta el middleware
     * `curso_no_inscrito` de las rutas docentes.
     */
    public function verSeccion(Usuario $user, Curso $curso, string $seccion): bool
    {
        return app(SeccionesCurso::class)->permite($user, $curso, $seccion);
    }

    /**
     * Entrar al curso: tener al menos una sección abierta. Lo piden los
     * endpoints que comparten varias secciones y ya revisan su propio
     * permiso sobre la actividad (los de grupos, por ejemplo).
     */
    public function entrar(Usuario $user, Curso $curso): bool
    {
        return app(SeccionesCurso::class)->de($user, $curso) !== [];
    }

    /**
     * Abrir y descargar los archivos subidos a la Biblioteca del curso.
     * Subirlos o cambiarlos sigue siendo editarBibliografia. Hay dos puertas:
     *
     * - El alumno del curso, mientras lo cursa y cuando ya lo terminó: la
     *   misma regla que le abre la ficha (InscripcionCurso::ESTADOS_LECTURA).
     * - Quien tiene abierta la sección Biblioteca del curso
     *   ({@see SeccionesCurso}): el equipo docente, quien recibió permisos en
     *   el curso (con o sin ficha docente, también un alumno de otro curso) y
     *   la administración.
     *
     * Quien es sólo alumno (sin ficha docente) pasa la segunda puerta
     * únicamente en los cursos de su portal docente, es decir, donde le
     * otorgaron permisos de gestión. Un rol «Estudiante» asignado por error en
     * el contexto global trae `cursos:ver` y le abriría la Biblioteca de todos
     * los cursos (OBS-46).
     */
    public function verArchivosBiblioteca(Usuario $user, Curso $curso): bool
    {
        $inscrito = (bool) $user->estudiante?->inscripcionCursos()
            ->where('id_curso', $curso->id_curso)
            ->deLectura()
            ->exists();

        if ($inscrito) {
            return true;
        }

        if (!app(SeccionesCurso::class)->permite($user, $curso, SeccionesCurso::BIBLIOTECA)) {
            return false;
        }

        if ($user->estudiante !== null && $user->docente === null) {
            return \in_array((int) $curso->id_curso, app(AccesoPortalDocente::class)->idsCursos($user), true);
        }

        return true;
    }

    /**
     * Leer el programa (syllabus) del curso y su bibliografía: algún permiso
     * del programa o `cursos:ver` ({@see SeccionesCurso::LEER_PROGRAMA}), o
     * ser profesor del curso.
     *
     * Antes era la llave de todo el curso docente y abría también con
     * `actividades:ver` o `componentes:ver`; ahora cada sección del curso pide
     * la suya ({@see verSeccion()}) y ésta es sólo la del programa.
     */
    public function viewPrograma(Usuario $user, Curso $curso): bool
    {
        if (app(SeccionesCurso::class)->permite($user, $curso, SeccionesCurso::PROGRAMA)) {
            return true;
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
