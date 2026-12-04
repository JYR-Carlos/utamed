<?php

namespace App\Services\Docente;

use App\Models\Agenda\Actividad;
use App\Models\Curso\Componente;
use App\Models\Curso\Curso;
use App\Models\Curso\InscripcionCurso;
use App\Models\Usuario\Usuario;
use App\Services\Authorization\PermissionValidator;
use App\Services\Authorization\WildcardMatcher;
use App\Support\Permissions;
use Illuminate\Support\Facades\DB;

/**
 * Quién entra al portal docente y con qué cursos.
 *
 * Hasta la Fase 2 de permisos el portal se abría sólo con la ficha
 * `usuario.docente`, y los cursos salían de `id_docente_titular` y de
 * `docente_componente`. Esa exigencia venía de antes de que existiera la
 * delegación: un permiso otorgado a un ayudante, a un alumno o a un docente
 * sin cursos propios no se podía usar. Ahora un curso es "del portal" por dos
 * vías que se suman:
 *
 * - la ficha: titular del curso o docente de alguno de sus componentes;
 * - el permiso: algún permiso de gestión ({@see self::PERMISOS}) concedido
 *   directamente en el curso o en uno de sus componentes. Uno puesto sólo en
 *   una actividad no abre el curso: la ficha del curso (CursoPolicy::
 *   viewPrograma) mira el curso y sus componentes, y hoy nada otorga a ese
 *   nivel. La guarda al otorgar sí cubre las actividades.
 *
 * Y una regla las corta a las dos: nadie gestiona un curso en el que está
 * inscrito como alumno. Por eso los inscritos se restan siempre, y
 * {@see asegurarQueNoEsAlumnoDelCurso()} impide otorgarle esos permisos.
 *
 * Los resultados se recuerdan por instancia, y el contenedor entrega una
 * instancia por petición HTTP (ver AppServiceProvider): la puerta del portal,
 * el menú lateral y el controlador consultan una sola vez, y una petición nueva
 * vuelve a consultar.
 */
final class AccesoPortalDocente
{
    /**
     * Permisos que abren el portal docente: los de gestión del curso, de sus
     * componentes y de sus actividades.
     *
     * Quedan fuera los del rol Estudiante (`cursos:ver`, `componentes:ver`,
     * `cursos/unidades:ver`, `cursos/programas:ver_ultimo`): los tiene todo
     * alumno en su propio curso y no lo vuelven docente. Tampoco están los que
     * no tienen ninguna pantalla en el portal (unidades, plantillas,
     * `subir_entregas`, `cursos:eliminar`, `componentes:editar`): abrirían un
     * curso en el que no hay nada que hacer.
     *
     * Ver la nómina sí cuenta: abre la sección Estudiantes del curso
     * ({@see SeccionesCurso}) y se delega desde la matriz del titular.
     */
    public const PERMISOS = [
        Permissions::CURSOS_EDITAR,
        Permissions::CURSOS_INSCRIPCIONES_VER,
        Permissions::COMPONENTES_INSCRIPCIONES_VER,
        Permissions::CURSOS_PROGRAMAS_VER_TODOS,
        Permissions::CURSOS_PROGRAMAS_AGREGAR,
        Permissions::CURSOS_PROGRAMAS_ELIMINAR,
        Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_1,
        Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_2,
        Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_3,
        Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_4,
        Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_5,
        Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_6,
        Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_7,
        Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_8,
        Permissions::CURSOS_PROGRAMAS_MODIFICAR_MODULO_9,
        Permissions::COMPONENTES_ASISTENCIA_VER,
        Permissions::COMPONENTES_ASISTENCIA_REGISTRAR,
        Permissions::COMPONENTES_ASISTENCIA_EDITAR,
        Permissions::COMPONENTES_ASISTENCIA_ELIMINAR,
        Permissions::ACTIVIDADES_VER,
        Permissions::ACTIVIDADES_CREAR,
        Permissions::ACTIVIDADES_EDITAR,
        Permissions::ACTIVIDADES_ELIMINAR,
        Permissions::ACTIVIDADES_EVALUAR,
        Permissions::ACTIVIDADES_DAR_FEEDBACK,
        Permissions::ACTIVIDADES_DESCARGAR_ENTREGAS,
        Permissions::ACTIVIDADES_ENVIAR_RECORDATORIOS,
        Permissions::ACTIVIDADES_GRUPOS_VER,
        Permissions::ACTIVIDADES_GRUPOS_CREAR,
        Permissions::ACTIVIDADES_GRUPOS_EDITAR,
        Permissions::ACTIVIDADES_GRUPOS_ELIMINAR,
    ];

    /** Estados de inscripción que ya no hacen alumno del curso a nadie. */
    private const ESTADOS_SIN_INSCRIPCION = ['RETIRADO', 'ANULADO'];

    /** @var array<string, int[]> */
    private array $memo = [];

    public function __construct(private readonly PermissionValidator $validator)
    {
    }

    /**
     * Cursos con los que la persona trabaja en el portal docente: los de su
     * ficha y los que le abren sus permisos, menos aquellos en los que está
     * inscrita como alumno.
     *
     * @return int[]
     */
    public function idsCursos(Usuario $user): array
    {
        return $this->recordar('cursos', $user, fn () => $this->restar(
            array_merge($this->idsCursosFicha($user), $this->idsCursosPorPermiso($user)),
            $this->idsCursosInscrito($user),
        ));
    }

    /**
     * Cursos que la persona tiene sólo por permiso: ni es su titular ni dicta
     * alguno de sus componentes. Es lo que el dashboard muestra como
     * «cursos delegados».
     *
     * @return int[]
     */
    public function idsCursosDelegados(Usuario $user): array
    {
        return $this->recordar('delegados', $user, fn () => $this->restar(
            $this->idsCursosPorPermiso($user),
            array_merge($this->idsCursosFicha($user), $this->idsCursosInscrito($user)),
        ));
    }

    /**
     * ¿Hay algo que hacer para esta persona en el portal docente?
     */
    public function tieneCursos(Usuario $user): bool
    {
        return $this->idsCursos($user) !== [];
    }

    /**
     * Componentes del curso que la persona trata como suyos (la perspectiva
     * «mi grupo» de la ficha del curso y el filtro de Actividades).
     *
     * Con ficha, los que dicta; así se conserva lo que veían los docentes. Si
     * no dicta ninguno y no es el titular, los que le abren sus permisos
     * (incluido lo heredado del curso): es el caso del ayudante o del
     * delegado. El titular sigue viendo el curso entero por su lado.
     *
     * @return int[]
     */
    public function idsComponentesPropios(Usuario $user, Curso $curso): array
    {
        $idDocente = $user->docente?->id_docente;

        $propios = $idDocente === null ? [] : Componente::where('id_curso', $curso->id_curso)
            ->whereHas('docenteComponentes', fn ($q) => $q->where('id_docente', $idDocente))
            ->pluck('id_componente')
            ->map(fn ($id) => (int) $id)
            ->all();

        $esTitular = $idDocente !== null && (int) $curso->id_docente_titular === (int) $idDocente;

        if ($propios !== [] || $esTitular) {
            return $propios;
        }

        if ($this->estaInscrito($user, (int) $curso->id_curso)) {
            return [];
        }

        return $this->validator->resolveAccessibleComponentIds($user, $curso, self::PERMISOS);
    }

    /**
     * ¿Está la persona inscrita como alumno en el curso? Cuenta cualquier
     * inscripción que no esté retirada ni anulada: quien aprobó o reprobó
     * sigue siendo alumno de ese curso.
     */
    public function estaInscrito(Usuario $user, int $idCurso): bool
    {
        return \in_array($idCurso, $this->idsCursosInscrito($user), true);
    }

    /**
     * @return int[]
     */
    public function idsCursosInscrito(Usuario $user): array
    {
        return $this->recordar('inscrito', $user, fn () => self::cursosInscritoDe((int) $user->id_usuario));
    }

    /**
     * Rechaza que se otorgue un permiso de gestión en un curso donde la persona
     * es alumna. Lo llaman los modelos de asignación de rol y de permiso
     * especial al guardarse, para cubrir todas las vías (equipo del curso,
     * delegación, asistente de roles del admin, sincronizaciones).
     *
     * @param  string[]  $slugs  Lo que se otorga: los slugs del rol o el del permiso.
     *
     * @throws \Illuminate\Validation\ValidationException
     */
    public static function asegurarQueNoEsAlumnoDelCurso(int $idUsuario, ?int $idContexto, array $slugs): void
    {
        if ($idContexto === null || !self::otorgaGestion($slugs)) {
            return;
        }

        $idCurso = self::cursoDeContexto($idContexto);
        if ($idCurso === null || !\in_array($idCurso, self::cursosInscritoDe($idUsuario), true)) {
            return;
        }

        throw \Illuminate\Validation\ValidationException::withMessages([
            'id_usuario' => 'No se pueden otorgar permisos de gestión en un curso donde la persona está inscrita como alumno.',
        ]);
    }

    /**
     * ¿Alguno de los slugs (exactos o comodines) concede un permiso de gestión?
     *
     * @param  string[]  $slugs
     */
    public static function otorgaGestion(array $slugs): bool
    {
        foreach ($slugs as $slug) {
            // El comodín global no es un caso del enum.
            if ((string) $slug === WildcardMatcher::GLOBAL_WILDCARD) {
                return true;
            }
            $patron = Permissions::tryFrom((string) $slug);
            if ($patron === null) {
                continue;
            }
            foreach (self::PERMISOS as $permiso) {
                if (WildcardMatcher::matches($permiso, $patron)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Curso al que pertenece un contexto (el del curso, el de uno de sus
     * componentes o el de una actividad). Null para contextos de más arriba.
     */
    public static function cursoDeContexto(int $idContexto): ?int
    {
        $idCurso = Curso::where('id_contexto', $idContexto)->value('id_curso')
            ?? Componente::where('id_contexto', $idContexto)->value('id_curso')
            ?? Actividad::where('actividad.id_contexto', $idContexto)
                ->join('componente', 'componente.id_componente', '=', 'actividad.id_componente')
                ->value('componente.id_curso');

        return $idCurso === null ? null : (int) $idCurso;
    }

    // ── Piezas ───────────────────────────────────────────────────────────────

    /**
     * Titular del curso o docente de alguno de sus componentes.
     *
     * @return int[]
     */
    private function idsCursosFicha(Usuario $user): array
    {
        $idDocente = $user->docente?->id_docente;
        if ($idDocente === null) {
            return [];
        }

        return $this->recordar('ficha', $user, fn () => Curso::where(function ($q) use ($idDocente) {
            $q->where('id_docente_titular', $idDocente)
                ->orWhereHas('componentes.docenteComponentes', fn ($dq) => $dq->where('id_docente', $idDocente));
        })
            ->pluck('id_curso')
            ->map(fn ($id) => (int) $id)
            ->all());
    }

    /**
     * Cursos donde tiene concedido, directamente, algún permiso de gestión.
     *
     * Una sola consulta a la vista de permisos (exactos y comodines que los
     * cubran). Si entre esas filas hay algún DENY, la cadena de contextos
     * decide y se resuelve permiso por permiso con el validador: es raro, y
     * así un revocado en el curso no aparece en la lista.
     *
     * @return int[]
     */
    private function idsCursosPorPermiso(Usuario $user): array
    {
        return $this->recordar('permiso', $user, function () use ($user) {
            $patrones = [];
            foreach (self::PERMISOS as $permiso) {
                foreach (WildcardMatcher::generatePermissionPatterns($permiso) as $patron) {
                    $patrones[$patron] = true;
                }
            }

            $filas = DB::connection('pgsql')
                ->table('usuario.vw_permisos_usuario')
                ->where('id_usuario', $user->id_usuario)
                ->whereIn('slug', array_keys($patrones))
                ->get(['id_contexto', 'esta_permitido']);

            if ($filas->isEmpty()) {
                return [];
            }

            if ($filas->contains(fn ($f) => !$f->esta_permitido)) {
                return $this->validator->resolveAccessibleCourseIds($user, self::PERMISOS);
            }

            return self::cursosDeContextos($filas->pluck('id_contexto')->map(fn ($id) => (int) $id)->unique()->values()->all());
        });
    }

    /**
     * @param  int[]  $contextos
     * @return int[]
     */
    private static function cursosDeContextos(array $contextos): array
    {
        if ($contextos === []) {
            return [];
        }

        return Curso::whereIn('id_contexto', $contextos)->pluck('id_curso')
            ->merge(Componente::whereIn('id_contexto', $contextos)->pluck('id_curso'))
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * @return int[]
     */
    private static function cursosInscritoDe(int $idUsuario): array
    {
        return InscripcionCurso::query()
            ->whereNotIn('estado_inscripcion', self::ESTADOS_SIN_INSCRIPCION)
            ->whereHas('estudiante', fn ($q) => $q->where('id_usuario', $idUsuario))
            ->pluck('id_curso')
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @param  int[]  $ids
     * @param  int[]  $menos
     * @return int[]
     */
    private function restar(array $ids, array $menos): array
    {
        $resultado = array_values(array_diff(array_unique($ids), $menos));
        sort($resultado);

        return $resultado;
    }

    /**
     * @param  callable(): int[]  $calcular
     * @return int[]
     */
    private function recordar(string $clave, Usuario $user, callable $calcular): array
    {
        return $this->memo[$clave . ':' . $user->id_usuario] ??= $calcular();
    }
}
