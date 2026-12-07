<?php

namespace App\Http\Controllers\Docente;

use App\Http\Controllers\Controller;
use App\Models\Curso\Curso;
use App\Models\Usuario\Usuario;
use App\Services\Docente\AyudantesCurso;
use App\Services\Docente\SeccionesCurso;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * «Ayudantes» en la Gestión del curso (PERM-14).
 *
 * Cada docente registra a sus propios ayudantes, que trabajan donde él: el
 * curso completo o sus componentes ({@see AyudantesCurso::alcance()}). Antes
 * de confirmar ve la lista de permisos que tendrá el ayudante y puede quitarle
 * algunos. El titular del curso ve a todos, pero sólo quita a los suyos.
 */
class AyudantesCursoController extends Controller
{
    public function __construct(private readonly AyudantesCurso $ayudantes)
    {
    }

    public function index(Curso $curso): Response
    {
        $user = $this->usuario();
        $alcance = $this->alcanceDe($user, $curso);
        $veEquipo = $this->veEquipo($user, $curso);
        abort_unless($alcance !== null || $veEquipo, 403);

        $propios = $alcance['contextos'] ?? [];

        return Inertia::render('docente/AyudantesCurso', [
            'curso' => [
                'id_curso' => $curso->id_curso,
                'nombre' => $curso->nombre,
                'cod_curso' => $curso->cod_curso,
                'etiqueta' => $curso->etiqueta(),
            ],
            'alcance' => $alcance,
            'ayudantes' => $this->ayudantes->delCurso($curso)
                ->map(fn (array $a) => $a + ['es_mio' => array_intersect($a['contextos'], $propios) !== []])
                ->map(fn (array $a) => collect($a)->except('contextos')->all())
                ->values(),
            'permisos' => $this->ayudantes->permisosDelRol(),
            'dependencias' => $this->ayudantes->dependencias(),
        ]);
    }

    public function buscar(Request $request, Curso $curso): JsonResponse
    {
        $user = $this->usuario();
        $alcance = $this->alcanceDe($user, $curso);
        abort_if($alcance === null, 403);

        return response()->json($this->ayudantes->candidatos(
            $curso,
            (string) $request->query('search', ''),
            $alcance['contextos'],
            (int) $user->id_usuario,
        ));
    }

    public function store(Request $request, Curso $curso): RedirectResponse
    {
        $user = $this->usuario();
        abort_if($this->alcanceDe($user, $curso) === null, 403);

        $validated = $request->validate([
            'id_usuario' => ['required', 'integer', Rule::exists(Usuario::class, 'id_usuario')],
            'quitados' => ['array'],
            'quitados.*' => ['string'],
        ]);
        abort_if((int) $validated['id_usuario'] === (int) $user->id_usuario, 422, 'No puedes ser tu propio ayudante.');

        $ayudante = Usuario::findOrFail($validated['id_usuario']);
        $this->ayudantes->registrar($user, $curso, $ayudante, (int) $user->docente->id_docente, $validated['quitados'] ?? []);

        return back()->with('success', "{$ayudante->nombre_completo} quedó registrado como tu ayudante.");
    }

    public function destroy(Curso $curso, Usuario $usuario): RedirectResponse
    {
        $user = $this->usuario();
        abort_if($this->alcanceDe($user, $curso) === null, 403);

        $this->ayudantes->quitar($user, $curso, $usuario, (int) $user->docente->id_docente);

        return back()->with('success', "{$usuario->nombre_completo} ya no es tu ayudante en este curso.");
    }

    // ── Piezas ───────────────────────────────────────────────────────────────

    private function usuario(): Usuario
    {
        /** @var Usuario $user */
        $user = Auth::user();

        return $user;
    }

    /**
     * Alcance de los ayudantes de quien entra, o null si no puede tenerlos en
     * este curso: hace falta ser docente (tener ficha) y ser titular del curso
     * o de alguna de sus componentes.
     */
    private function alcanceDe(Usuario $user, Curso $curso): ?array
    {
        $idDocente = $user->docente?->id_docente;
        if ($idDocente === null) {
            return null;
        }

        $alcance = $this->ayudantes->alcance($curso, (int) $idDocente);

        return $alcance['contextos'] === [] ? null : $alcance;
    }

    /** Quien gestiona el equipo del curso ve a los ayudantes aunque no tenga propios. */
    private function veEquipo(Usuario $user, Curso $curso): bool
    {
        return app(SeccionesCurso::class)->gestion($user, $curso)['equipo'];
    }
}
