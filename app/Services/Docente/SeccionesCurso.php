<?php

namespace App\Services\Docente;

use App\Models\Curso\Acta;
use App\Models\Curso\Componente;
use App\Models\Curso\Curso;
use App\Models\Usuario\Usuario;
use App\Policies\CursoPolicy;
use App\Services\Authorization\PermissionValidator;
use App\Services\Authorization\WildcardMatcher;
use App\Support\CoursePermissionGraph;
use App\Support\Permissions;

/**
 * Qué secciones de un curso ve cada quien en el portal docente.
 *
 * El curso es una casa y sus secciones son habitaciones: tener algún permiso
 * en el curso deja entrar, pero cada sección pide los suyos y las demás ni se
 * muestran ni se abren. Dentro de cada sección rige lo mismo con los datos y
 * los botones ({@see porComponente()}, {@see gestion()}; las actividades lo
 * resuelven por actividad en AutorizaSobreActividad).
 *
 * - Programa y Biblioteca: algún permiso del programa o `cursos:ver` en el
 *   curso, o dictar uno de sus componentes. Lo último es por el catálogo de
 *   roles: el Docente Componente y el Colegiado tienen su rol en el
 *   componente, donde `cursos:ver` no aplica, y todo profesor del curso lee
 *   su syllabus.
 * - Estudiantes (la nómina): `cursos/inscripciones:ver` o
 *   `componentes/inscripciones:ver`, por componente.
 * - Asistencia: `componentes/asistencia:ver` en un componente. Es una vista
 *   de la página de Estudiantes; quien sólo tiene asistencia entra directo al
 *   pase de lista.
 * - Actividades: algún permiso sobre actividades en el curso o un componente.
 * - Mensajes: dictar un componente del curso o ser su titular (la mensajería
 *   cuelga de curso.docente_componente, no de un permiso).
 * - Gestión: alguna de sus tarjetas (equipo, delegación, grupos, syllabus).
 *
 * El curso se abre si al menos una sección está abierta. Los permisos se
 * resuelven una vez por curso y petición (el contenedor entrega una
 * instancia por petición; ver AppServiceProvider).
 */
final class SeccionesCurso
{
    public const PROGRAMA = 'programa';
    public const ESTUDIANTES = 'estudiantes';
    public const ASISTENCIA = 'asistencia';
    public const ACTIVIDADES = 'actividades';
    public const MENSAJES = 'mensajes';
    public const BIBLIOTECA = 'biblioteca';
    public const GESTION = 'gestion';

    /**
     * Orden en que se busca adónde llevar a quien entra al curso: la ficha
     * del curso (la nómina, o el pase de lista) y luego el resto. Las
     * pestañas tienen su propio orden en el frontend (lib/cursoDocente.ts).
     */
    private const ORDEN = [
        self::ESTUDIANTES,
        self::ASISTENCIA,
        self::ACTIVIDADES,
        self::PROGRAMA,
        self::MENSAJES,
        self::BIBLIOTECA,
        self::GESTION,
    ];

    /** Escribir el syllabus: la tarjeta «Syllabus» de Gestión. */
    public const ESCRIBIR_PROGRAMA = [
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
    ];

    /** Leer el syllabus y la bibliografía: escribirlo, verlo o ver el curso. */
    public const LEER_PROGRAMA = [
        Permissions::CURSOS_VER,
        Permissions::CURSOS_PROGRAMAS_VER_TODOS,
        Permissions::CURSOS_PROGRAMAS_VER_ULTIMO,
        ...self::ESCRIBIR_PROGRAMA,
    ];

    /** Notas y pendientes de la nómina de un componente. */
    public const NOTAS = [
        Permissions::ACTIVIDADES_VER,
        Permissions::ACTIVIDADES_EVALUAR,
    ];

    public const ACTIVIDADES_PERMISOS = [
        Permissions::ACTIVIDADES_VER,
        Permissions::ACTIVIDADES_CREAR,
        Permissions::ACTIVIDADES_EDITAR,
        Permissions::ACTIVIDADES_ELIMINAR,
        Permissions::ACTIVIDADES_EVALUAR,
        Permissions::ACTIVIDADES_DAR_FEEDBACK,
        Permissions::ACTIVIDADES_DESCARGAR_ENTREGAS,
        Permissions::ACTIVIDADES_ENVIAR_RECORDATORIOS,
    ];

    /**
     * Gestión de grupos. `evaluar` cuenta porque quien evalúa también arma
     * los grupos (AutorizaSobreActividad::capacidadesEnActividad).
     */
    public const GRUPOS = [
        Permissions::ACTIVIDADES_GRUPOS_VER,
        Permissions::ACTIVIDADES_GRUPOS_CREAR,
        Permissions::ACTIVIDADES_GRUPOS_EDITAR,
        Permissions::ACTIVIDADES_GRUPOS_ELIMINAR,
        Permissions::ACTIVIDADES_EVALUAR,
    ];

    /** @var array<string, array{curso: string[], componentes: array<int, string[]>}> */
    private array $slugs = [];

    /** @var array<string, string[]> */
    private array $secciones = [];

    /** @var array<string, bool> */
    private array $dicta = [];

    /** @var array<string, array{equipo: bool, delegacion: bool, grupos: bool, syllabus: bool}> */
    private array $gestion = [];

    public function __construct(private readonly PermissionValidator $validator)
    {
    }

    /**
     * Secciones abiertas, en el orden de {@see ORDEN}.
     *
     * @return string[]
     */
    public function de(Usuario $user, Curso $curso): array
    {
        return $this->secciones[$this->clave($user, $curso)] ??= array_values(array_filter(
            self::ORDEN,
            fn (string $seccion) => $this->calcular($user, $curso, $seccion),
        ));
    }

    public function permite(Usuario $user, Curso $curso, string $seccion): bool
    {
        return in_array($seccion, $this->de($user, $curso), true);
    }

    /** Dirección de la primera sección abierta, o null si no hay ninguna. */
    public function primera(Usuario $user, Curso $curso): ?string
    {
        $seccion = $this->de($user, $curso)[0] ?? null;

        return $seccion === null ? null : self::ruta($curso, $seccion);
    }

    public static function ruta(Curso $curso, string $seccion): string
    {
        $base = "/docente/cursos/{$curso->id_curso}";

        return match ($seccion) {
            self::ESTUDIANTES => $base,
            self::ASISTENCIA => "{$base}?vista=asistencia",
            self::MENSAJES => "{$base}/mensajeria",
            default => "{$base}/{$seccion}",
        };
    }

    /**
     * Las tarjetas de Gestión que se abren.
     *
     * La de Ayudantes se abre a quien puede tenerlos en el curso (es docente
     * titular del curso o de alguna de sus componentes) y a quien gestiona el
     * equipo, que los ve aunque no tenga propios. La del acta, a quien
     * ActaPolicy::view deja ver el acta del curso.
     *
     * @return array{equipo: bool, ayudantes: bool, delegacion: bool, grupos: bool, syllabus: bool, acta: bool}
     */
    public function gestion(Usuario $user, Curso $curso): array
    {
        return $this->gestion[$this->clave($user, $curso)] ??= (function () use ($user, $curso) {
            $slugs = $this->slugsDe($user, $curso);
            $equipo = $this->validator->isSuperAdmin($user)
                || $this->validator->hasAny($user, CursoPolicy::PERMISOS_GESTIONAR_EQUIPO, $curso);
            $idDocente = $user->docente?->id_docente;

            return [
                'equipo' => $equipo,
                'ayudantes' => $equipo || ($idDocente !== null
                    && app(AyudantesCurso::class)->alcance($curso, (int) $idDocente)['contextos'] !== []),
                // En un curso cerrado no se delega: `curso.abierto` rechazaría
                // el envío, así que la tarjeta no se ofrece.
                'delegacion' => !$curso->estaCerrado()
                    && $this->validator->hasAnyDelegableInCourse($user, $curso, CoursePermissionGraph::delegableSlugs()),
                'grupos' => self::tiene($this->todos($slugs), self::GRUPOS),
                'syllabus' => self::tiene($slugs['curso'], self::ESCRIBIR_PROGRAMA),
                'acta' => $user->can('view', [Acta::class, $curso]),
            ];
        })();
    }

    /**
     * Qué se ve de cada componente en la página de Estudiantes: la nómina,
     * las notas y pendientes, y la asistencia.
     *
     * @return array<int, array{nomina: bool, notas: bool, asistencia: bool}>
     */
    public function porComponente(Usuario $user, Curso $curso): array
    {
        $slugs = $this->slugsDe($user, $curso);
        $nominaCurso = self::tiene($slugs['curso'], [Permissions::CURSOS_INSCRIPCIONES_VER]);

        $resultado = [];
        foreach ($slugs['componentes'] as $idComponente => $delComponente) {
            $resultado[$idComponente] = [
                'nomina' => $nominaCurso || self::tiene($delComponente, [Permissions::COMPONENTES_INSCRIPCIONES_VER]),
                'notas' => self::tiene($delComponente, self::NOTAS),
                'asistencia' => self::tiene($delComponente, [Permissions::COMPONENTES_ASISTENCIA_VER]),
            ];
        }

        return $resultado;
    }

    private function calcular(Usuario $user, Curso $curso, string $seccion): bool
    {
        $slugs = $this->slugsDe($user, $curso);

        return match ($seccion) {
            self::PROGRAMA, self::BIBLIOTECA => self::tiene($slugs['curso'], self::LEER_PROGRAMA)
                || $this->dictaOEsTitular($user, $curso),
            self::ESTUDIANTES => in_array(true, array_column($this->porComponente($user, $curso), 'nomina'), true)
                || self::tiene($slugs['curso'], [Permissions::CURSOS_INSCRIPCIONES_VER]),
            self::ASISTENCIA => in_array(true, array_column($this->porComponente($user, $curso), 'asistencia'), true),
            self::ACTIVIDADES => self::tiene($this->todos($slugs), self::ACTIVIDADES_PERMISOS),
            self::MENSAJES => $this->dictaOEsTitular($user, $curso),
            self::GESTION => in_array(true, $this->gestion($user, $curso), true),
        };
    }

    /**
     * Slugs efectivos en el curso y en cada uno de sus componentes (con lo
     * heredado del curso y las revocaciones ya resueltas), en una consulta.
     *
     * @return array{curso: string[], componentes: array<int, string[]>}
     */
    private function slugsDe(Usuario $user, Curso $curso): array
    {
        return $this->slugs[$this->clave($user, $curso)] ??= (function () use ($user, $curso) {
            $componentes = Componente::where('id_curso', $curso->id_curso)
                ->whereNotNull('id_contexto')
                ->get()
                ->keyBy('id_componente');

            if ($this->validator->isSuperAdmin($user)) {
                return [
                    'curso' => [WildcardMatcher::GLOBAL_WILDCARD],
                    'componentes' => $componentes->map(fn () => [WildcardMatcher::GLOBAL_WILDCARD])->all(),
                ];
            }

            $porRecurso = $this->validator->resolveEffectiveSlugsForResources(
                $user,
                ['curso' => $curso] + $componentes->all(),
            );

            $delCurso = $porRecurso['curso'] ?? [];
            unset($porRecurso['curso']);

            return ['curso' => $delCurso, 'componentes' => $porRecurso];
        })();
    }

    /** @param array{curso: string[], componentes: array<int, string[]>} $slugs */
    private function todos(array $slugs): array
    {
        return array_merge($slugs['curso'], ...array_values($slugs['componentes']));
    }

    /**
     * ¿Es profesor del curso (titular, o dicta uno de sus componentes, como
     * docente de componente o colegiado)? Abre la mensajería, que cuelga de
     * curso.docente_componente, y la lectura del programa.
     */
    private function dictaOEsTitular(Usuario $user, Curso $curso): bool
    {
        return $this->dicta[$this->clave($user, $curso)] ??= (function () use ($user, $curso) {
            $idDocente = $user->docente?->id_docente;
            if ($idDocente === null) {
                return false;
            }

            return (int) $curso->id_docente_titular === (int) $idDocente
                || Componente::where('id_curso', $curso->id_curso)
                    ->whereHas('docenteComponentes', fn ($q) => $q->where('id_docente', $idDocente))
                    ->exists();
        })();
    }

    /**
     * @param string[] $slugs
     * @param Permissions[] $buscados
     */
    private static function tiene(array $slugs, array $buscados): bool
    {
        if (in_array(WildcardMatcher::GLOBAL_WILDCARD, $slugs, true)) {
            return true;
        }

        foreach ($buscados as $permiso) {
            if (in_array($permiso->value, $slugs, true)) {
                return true;
            }
        }

        return false;
    }

    private function clave(Usuario $user, Curso $curso): string
    {
        return $user->id_usuario . ':' . $curso->id_curso;
    }
}
