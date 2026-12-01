<?php

namespace App\Http\Controllers\Docente;

use App\Http\Controllers\Controller;
use App\Models\Curso\Componente;
use App\Models\Curso\Curso;
use App\Models\Usuario\Permiso;
use App\Models\Usuario\Usuario;
use App\Services\Authorization\PermissionValidator;
use App\Services\Docente\PermisosCursoService;
use App\Support\Permissions;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;

/**
 * Controlador para que el Docente Titular gestione permisos granulares
 * sobre otros docentes de su curso o componente.
 *
 * Casos de uso:
 *   1. DT del curso: configurar quién puede editar el programa/syllabus.
 *   2. DT de un componente colegiado: configurar permisos de notas/asistencia
 *      para los demás docentes del componente.
 *
 * Refactorizado (B-04): la lógica de syncPermiso y mapaPermisos
 * se delega a PermisosCursoService para eliminar la triplicación.
 *
 * B-11: regla exists unificada a 'usuario.usuario,id_usuario' (esquema.tabla)
 * que es la forma correcta en PostgreSQL multi-esquema; la tabla usuario
 * vive en el esquema 'usuario' (ver search_path en config/database.php).
 */
class CursoPermisosController extends Controller
{
    // ─── Permisos relevantes para el syllabus ───────────────────────────────

    private const SYLLABUS_SLUGS = [
        'cursos/programas:agregar',
        'cursos/programas/modificar:modulo_1',
        'cursos/programas/modificar:modulo_2',
        'cursos/programas/modificar:modulo_3',
        'cursos/programas/modificar:modulo_4',
        'cursos/programas/modificar:modulo_5',
        'cursos/programas/modificar:modulo_6',
        'cursos/programas/modificar:modulo_7',
        'cursos/programas/modificar:modulo_8',
        'cursos/programas/modificar:modulo_9',
    ];

    // ─── Permisos relevantes para un componente colegiado ───────────────────

    private const COMPONENTE_SLUGS = [
        'actividades:evaluar',
        'actividades:editar',
        'componentes/asistencia:registrar',
        'componentes/asistencia:editar',
    ];

    public function __construct(
        private readonly PermisosCursoService $permisosService
    ) {}

    // ────────────────────────────────────────────────────────────────────────
    // SYLLABUS — permisos del DT sobre los docentes del curso
    // ────────────────────────────────────────────────────────────────────────

    /**
     * GET /docente/cursos/{curso}/permisos-syllabus
     *
     * Retorna una página Inertia con:
     *  - Lista de docentes del curso (excluyendo al DT)
     *  - Para cada docente: qué permisos de syllabus tiene en el contexto del curso
     *  - Los slugs disponibles para gestionar
     */
    public function syllabusIndex(Curso $curso)
    {
        $this->authorize('manageTeam', $curso);

        $slugsDisponibles = $this->resolvePermisos(self::SYLLABUS_SLUGS);

        // Docentes del curso: titular de componentes + docenteComponentes
        $docentes = $this->getDocentesCurso($curso);

        $idPermisos = $slugsDisponibles->pluck('id_permiso')->toArray();

        $matrix = $docentes->map(function ($docente) use ($curso, $idPermisos) {
            $permisos = $this->permisosService->mapaPermisosPorId(
                $docente['id_usuario'],
                $curso->id_contexto,
                $idPermisos
            );
            return array_merge($docente, ['permisos' => $permisos]);
        });

        return response()->json([
            'curso'              => $curso,
            'docentes'           => $matrix->values(),
            'slugs_disponibles'  => $slugsDisponibles->values(),
            'id_contexto_curso'  => $curso->id_contexto,
        ]);
    }

    /**
     * POST /docente/cursos/{curso}/permisos-syllabus
     *
     * Body: { id_usuario: int, slug: string, otorgar: bool }
     * Otorga o revoca un permiso de syllabus a un docente del curso.
     * Retorna una respuesta JSON.
     */
    public function syllabusSync(Request $request, Curso $curso)
    {
        $this->authorize('manageTeam', $curso);

        // Por el modelo: con 'exists:usuario.usuario' Laravel toma «usuario» como
        // nombre de conexión (no existe) y el endpoint respondía 500 siempre.
        $validated = $request->validate([
            'id_usuario' => ['required', 'integer', Rule::exists(Usuario::class, 'id_usuario')],
            'slug'       => ['required', 'string', 'in:' . implode(',', self::SYLLABUS_SLUGS)],
            'otorgar'    => ['required', 'boolean'],
        ]);

        // Sólo sobre los docentes que lista syllabusIndex(): antes bastaba con
        // que el id_usuario existiera, y se podía dar permisos sobre el syllabus
        // a cualquier cuenta de la plataforma.
        $this->assertEsDestinatario(
            $this->getDocentesCurso($curso),
            (int) $validated['id_usuario'],
            ['id_curso' => $curso->id_curso, 'slug' => $validated['slug']]
        );

        $this->permisosService->syncPermiso(
            idUsuario:  $validated['id_usuario'],
            slugOrId:   $validated['slug'],
            idContexto: $curso->id_contexto,
            otorgar:    $validated['otorgar'],
            origen:     'CursoPermisos:syllabus',
        );

        return response()->json([
            'ok'      => true,
            'message' => 'Permiso actualizado exitosamente.',
        ]);
    }

    // ────────────────────────────────────────────────────────────────────────
    // COMPONENTE COLEGIADO — permisos del DT del componente
    // ────────────────────────────────────────────────────────────────────────

    /**
     * GET /docente/cursos/{curso}/componentes/{componente}/permisos
     *
     * Retorna una página Inertia con:
     *  - Lista de docentes asignados al componente (excluyendo al DT)
     *  - Para cada docente: qué permisos de notas/asistencia tiene en el contexto del componente
     *  - Los slugs disponibles
     */
    public function componenteIndex(Curso $curso, Componente $componente)
    {
        $delegables = $this->authorizeDelegaEnComponente($curso, $componente);

        $slugsDisponibles = $this->resolvePermisos($delegables);

        $docentes = $this->getDocentesComponente($componente);

        $idPermisos = $slugsDisponibles->pluck('id_permiso')->toArray();

        $matrix = $docentes->map(function ($docente) use ($componente, $idPermisos) {
            $permisos = $this->permisosService->mapaPermisosPorId(
                $docente['id_usuario'],
                $componente->id_contexto,
                $idPermisos
            );
            return array_merge($docente, ['permisos' => $permisos]);
        });

        return response()->json([
            'curso'                  => $curso,
            'componente'             => $componente,
            'docentes'               => $matrix->values(),
            'slugs_disponibles'      => $slugsDisponibles->values(),
            'id_contexto_componente' => $componente->id_contexto,
        ]);
    }

    /**
     * POST /docente/cursos/{curso}/componentes/{componente}/permisos
     *
     * Body: { id_usuario: int, slug: string, otorgar: bool }
     * Retorna una respuesta JSON.
     */
    public function componenteSync(Request $request, Curso $curso, Componente $componente)
    {
        $delegables = $this->authorizeDelegaEnComponente($curso, $componente);

        // Por el modelo: con 'exists:usuario.usuario' Laravel toma «usuario» como
        // nombre de conexión (no existe) y el endpoint respondía 500 siempre.
        $validated = $request->validate([
            'id_usuario' => ['required', 'integer', Rule::exists(Usuario::class, 'id_usuario')],
            'slug'       => ['required', 'string', 'in:' . implode(',', self::COMPONENTE_SLUGS)],
            'otorgar'    => ['required', 'boolean'],
        ]);

        if (!\in_array($validated['slug'], $delegables, true)) {
            abort(403, 'No puedes delegar este permiso en el componente.');
        }

        $this->assertEsDestinatario(
            $this->getDocentesComponente($componente),
            (int) $validated['id_usuario'],
            ['id_curso' => $curso->id_curso, 'id_componente' => $componente->id_componente, 'slug' => $validated['slug']]
        );

        $this->permisosService->syncPermiso(
            idUsuario:  $validated['id_usuario'],
            slugOrId:   $validated['slug'],
            idContexto: $componente->id_contexto,
            otorgar:    $validated['otorgar'],
            origen:     'CursoPermisos:componente',
        );

        return response()->json([
            'ok'      => true,
            'message' => 'Permiso actualizado exitosamente.',
        ]);
    }

    // ────────────────────────────────────────────────────────────────────────
    // HELPERS PRIVADOS
    // ────────────────────────────────────────────────────────────────────────

    /**
     * El componente debe ser del curso de la URL, y el actor debe poder delegar
     * al menos uno de los permisos de la matriz en ese componente.
     *
     * Antes bastaba con `es_titular` en docente_componente, sin mirar RelBAC:
     * un DENY no le quitaba la gestión, y un componente de otro curso pasaba
     * con el {curso} de la URL equivocado.
     *
     * @return string[] Slugs de COMPONENTE_SLUGS que el actor puede delegar ahí.
     */
    private function authorizeDelegaEnComponente(Curso $curso, Componente $componente): array
    {
        if ((int) $componente->id_curso !== (int) $curso->id_curso) {
            abort(404);
        }

        /** @var Usuario $user */
        $user = Auth::user();
        $idContexto = $componente->id_contexto;

        $delegables = $idContexto
            ? (app(PermissionValidator::class)->resolveDelegableSlugsByContexts(
                $user,
                [$idContexto],
                array_map(static fn (string $slug) => Permissions::from($slug), self::COMPONENTE_SLUGS)
            )[$idContexto] ?? [])
            : [];

        $delegables = array_values(array_intersect(self::COMPONENTE_SLUGS, $delegables));

        if ($delegables === []) {
            abort(403, 'No tienes permisos delegables en este componente.');
        }

        return $delegables;
    }

    /**
     * El destinatario debe estar entre los docentes que lista el index
     * correspondiente (miembros del curso o del componente, sin el actor).
     */
    private function assertEsDestinatario(\Illuminate\Support\Collection $docentes, int $idUsuario, array $ambito): void
    {
        if ($docentes->contains('id_usuario', $idUsuario)) {
            return;
        }

        Log::channel('seguridad')->warning('IDOR: intento de delegar permiso a usuario fuera del equipo', array_merge([
            'evento'            => 'IDOR_PERMISOS_CURSO_USUARIO_EXTERNO',
            'id_usuario_auth'   => Auth::id(),
            'id_usuario_target' => $idUsuario,
            'ip'                => request()->ip(),
        ], $ambito));

        abort(403, 'El usuario no pertenece al equipo docente de este curso.');
    }

    /** Resuelve Permiso[] a partir de slugs, ignorando los que no existen en DB */
    private function resolvePermisos(array $slugs): \Illuminate\Support\Collection
    {
        return Permiso::whereIn('slug', $slugs)
            ->select(['id_permiso', 'slug', 'nombre'])
            ->get();
    }

    /** Docentes del curso distintos al actor, con id_usuario */
    private function getDocentesCurso(Curso $curso): \Illuminate\Support\Collection
    {
        /** @var Usuario $user */
        $user = Auth::user();

        return $curso->componentes()
            ->with(['docenteComponentes.docente.usuario'])
            ->get()
            ->flatMap(fn($c) => $c->docenteComponentes)
            ->filter(fn($dc) => $dc->docente?->usuario && $dc->docente->usuario->id_usuario !== $user->id_usuario)
            ->map(fn($dc) => [
                'id_usuario'      => $dc->docente->usuario->id_usuario,
                'id_docente'      => $dc->id_docente,
                'nombre'          => trim(
                    ($dc->docente->usuario->nombre1   ?? '') . ' ' .
                    ($dc->docente->usuario->apellido1 ?? '')
                ),
            ])
            ->unique('id_usuario')
            ->values();
    }

    /** Docentes del componente distintos al actor */
    private function getDocentesComponente(Componente $componente): \Illuminate\Support\Collection
    {
        /** @var Usuario $user */
        $user = Auth::user();

        return $componente->docenteComponentes()
            ->with(['docente.usuario'])
            ->get()
            ->filter(fn($dc) => $dc->docente?->usuario && $dc->docente->usuario->id_usuario !== $user->id_usuario)
            ->map(fn($dc) => [
                'id_usuario'  => $dc->docente->usuario->id_usuario,
                'id_docente'  => $dc->id_docente,
                'nombre'      => trim(
                    ($dc->docente->usuario->nombre1   ?? '') . ' ' .
                    ($dc->docente->usuario->apellido1 ?? '')
                ),
                'es_titular'  => $dc->es_titular,
            ])
            ->values();
    }
}
